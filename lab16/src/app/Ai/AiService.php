<?php
// app/Ai/AiService.php — работа с AI-сервисом: всё, что нужно между «хочу спросить модель» и «получил ответ».
//
// Метод ask() делает пять вещей по порядку:
//   1. ищет готовый ответ на такой же запрос в кеше Redis (TODO 2.3): повторный запрос не стоит ни времени, ни денег;
//   2. если готового ответа нет, проверяет, не слишком ли часто участник обращается к модели (лимит запросов, TODO 2.4);
//   3. спрашивает модель; если сервис ответил ошибкой, которую имеет смысл повторить, ждёт и пробует снова (TODO 2.2);
//   4. сохраняет ответ в кеш;
//   5. записывает в журнал событий факт запроса (ГОТОВО): сколько занял, чем кончился. Текст запроса и ответа, ключ в журнал не попадают.
// Сам сервис выбирается в client() по настройке AI_MODE (mock, anthropic или openai).

declare(strict_types=1);

namespace App\Ai;

use App\Core\Cache;
use App\Core\Events;
use App\Core\Queue;

final class AiService
{
    // Начало сообщения об ошибке локального лимита (по нему журнал отличает «нас ограничили» от «сервис ответил 429»)
    public const LIMIT_MESSAGE = 'Слишком много запросов к AI';

    private static ?AiClient $client = null;
    public static string $lastCache = 'BYPASS';             // чем закончилась проверка кеша в последнем ask(): HIT, MISS или BYPASS (кеша нет)

    // Подменяет клиента (ГОТОВО): нужно автотестам и bin/ai-check.php, чтобы подключить заглушку вместо настоящего сервиса.
    public static function useClient(?AiClient $client): void
    {
        self::$client = $client;
    }

    // Создаёт клиента по настройке AI_MODE (ГОТОВО)
    public static function client(): AiClient
    {
        if (self::$client !== null) {
            return self::$client;
        }
        $c = config('ai');
        return match ($c['mode']) {
            'mock'      => new MockClient(),
            'anthropic' => new AnthropicClient($c['anthropic']['url'], $c['anthropic']['key'], $c['anthropic']['model'], $c['anthropic']['version'], $c['timeout'], $c['connect_timeout']),
            'openai'    => new OpenAiClient($c['openai']['url'], $c['openai']['key'], $c['openai']['model'], $c['timeout'], $c['connect_timeout']),
            default     => throw new \RuntimeException('Неизвестный режим AI_MODE: «' . $c['mode'] . '» (допустимо: mock, anthropic, openai)'),
        };
    }

    // Главный метод (ГОТОВО). $feature — название функции ('summary', 'describe', ...), $prompt — [инструкция, запрос] от AiFeatures.
    // $options: 'user_id' (кто спрашивает; по умолчанию вошедший участник), 'entity_type' и 'entity_id' (для журнала), 'max_tokens', 'temperature'.
    // Возвращает ['text' => ответ, 'cached' => true/false, 'model' => ..., 'adapter' => ..., 'input_tokens' => ..., 'output_tokens' => ...]
    // или бросает AiException (код 429 — лимит, 502 и другие — сбой сервиса).
    public static function ask(string $feature, array $prompt, array $options = []): array
    {
        [$system, $user] = $prompt;
        $client = self::client();
        $started = microtime(true);
        $meta = ['feature' => $feature, 'adapter' => $client->name(), 'model' => $client->model(), 'prompt_chars' => mb_strlen($system) + mb_strlen($user)];
        $options += ['feature' => $feature, 'max_tokens' => config('ai')['max_tokens'], 'temperature' => 0.2];
        $userId = array_key_exists('user_id', $options) ? $options['user_id'] : (current_user()['id'] ?? null);

        try {
            $key = self::cacheKey($client, $system, $user);
            $cached = self::cacheGet($key);
            if ($cached !== null) {                                      // готовый ответ ничего не стоит: лимит на такие запросы не считается
                self::log($meta + ['cache' => 'HIT'], 'cached', $started, $options);
                return $cached + ['cached' => true, 'adapter' => $client->name()];
            }
            if ($userId !== null) {
                self::checkLimit((int) $userId);                         // а вот поход к модели стоит денег: его считаем
            }

            $result = self::callWithRetry($client, $system, $user, $options);
            self::cacheSet($key, ['text' => $result['text'], 'model' => $client->model(), 'input_tokens' => $result['input_tokens'] ?? null, 'output_tokens' => $result['output_tokens'] ?? null]);
            self::log($meta + ['cache' => self::$lastCache, 'attempts' => $result['attempts'] ?? 1,
                'input_tokens' => $result['input_tokens'] ?? null, 'output_tokens' => $result['output_tokens'] ?? null], 'ok', $started, $options);
            return ['text' => $result['text'], 'cached' => false, 'model' => $client->model(), 'adapter' => $client->name(),
                    'input_tokens' => $result['input_tokens'] ?? null, 'output_tokens' => $result['output_tokens'] ?? null];
        } catch (AiException $e) {
            $limited = str_starts_with($e->getMessage(), self::LIMIT_MESSAGE);
            self::log($meta + ['attempts' => $e->attempts, 'http_status' => $e->getCode(), 'error' => AiGuard::redact(mb_substr($e->getMessage(), 0, 200))],
                $limited ? 'rate_limited' : 'error', $started, $options);
            throw $e;
        }
    }

    // Спрашивает модель с повторами (TODO 2.2). Возвращает ответ адаптера и число попыток: ['text' => ..., 'attempts' => 2].
    public static function callWithRetry(AiClient $client, string $system, string $user, array $options): array
    {
        $max = max(1, (int) config('ai')['max_attempts']);
        for ($attempt = 1; ; $attempt++) {
            try {
                return $client->complete($system, $user, $options) + ['attempts' => $attempt];
            } catch (AiException $e) {
                $e->attempts = $attempt;
                if (!$e->retryable || $attempt >= $max) {
                    throw $e;                                            // повторять не нужно (неверный ключ, плохой запрос) или попытки кончились
                }
                $pauseMs = (int) config('ai')['backoff_ms'] * (2 ** ($attempt - 1));         // пауза растёт вдвое: 500, 1000, 2000 мс...
                if ($e->retryAfter !== null) {                           // сервис сам просит подождать: слушаемся, но не дольше 5 секунд
                    $pauseMs = max($pauseMs, min($e->retryAfter, 5) * 1000);
                }
                usleep($pauseMs * 1000);
            }
        }
    }

    // Ключ в Redis для готового ответа (ГОТОВО): зависит от сервиса, модели и всего текста запроса.
    // Другая модель или другой текст дают другой ключ, одинаковые запросы — один и тот же.
    public static function cacheKey(AiClient $client, string $system, string $user): string
    {
        return 'ai:cache:' . hash('sha256', $client->name() . "\n" . $client->model() . "\n" . $system . "\n" . $user);
    }

    // Готовый ответ из кеша или null (TODO 2.3, часть 1). Кеш — Redis из лабораторной работы №10: класс Cache.
    public static function cacheGet(string $key): ?array
    {
        $cached = Cache::get($key);                                      // массив или null, если ключа нет (или Redis недоступен)
        self::$lastCache = Cache::redis() === null ? 'BYPASS' : ($cached === null ? 'MISS' : 'HIT');
        return is_array($cached) ? $cached : null;
    }

    // Сохраняет ответ в кеш (TODO 2.3, часть 2).
    public static function cacheSet(string $key, array $value): void
    {
        Cache::set($key, $value, (int) config('ai')['cache_ttl']);       // Redis удалит ответ сам через cache_ttl секунд
    }

    // Лимит запросов к AI на участника (TODO 2.4). За минуту разрешено config('ai')['rate_limit'] обращений к модели; лишние получают ответ 429.
    // Ответы из кеша в лимит не входят: они бесплатны.
    public static function checkLimit(int $userId): void
    {
        $limit = (int) config('ai')['rate_limit'];
        if (config('debug') && ctype_digit($_SERVER['HTTP_X_AI_LIMIT'] ?? '')) {
            $limit = (int) $_SERVER['HTTP_X_AI_LIMIT'];                  // только при debug: заголовок «X-AI-Limit: 2» меняет лимит одного запроса (для проверок)
        }
        $window = (int) config('ai')['rate_window'];
        try {
            $redis = Queue::redis();
            $key = 'ai:rate:' . $userId . ':' . intdiv(time(), $window);   // свой счётчик на каждую минуту: ключ меняется сам
            $count = (int) $redis->incr($key);                              // INCR создаёт ключ со значением 1 и увеличивает его
            if ($count === 1) {
                $redis->expire($key, $window);                             // ключ исчезнет сам: счётчик сбросится
            }
        } catch (\RuntimeException $e) {
            error_log('AI: лимит не проверен, Redis недоступен: ' . $e->getMessage());
            return;                                                        // Redis недоступен: лучше пропустить запрос, чем отказать всем
        }
        if ($count > $limit) {
            throw new AiException(self::LIMIT_MESSAGE . ': не больше ' . $limit . ' в минуту', 429, false, $window - time() % $window);
        }
    }

    // Записывает в журнал событий факт AI-запроса (ГОТОВО). В журнал попадают только числа и статусы: длина запроса (в символах),
    // модель, время, чем кончилось. Текст запроса, текст ответа и ключ не записываются никогда.
    private static function log(array $details, string $status, float $started, array $options): void
    {
        $ms = (int) round((microtime(true) - $started) * 1000);
        $details += ['status' => $status, 'ms' => $ms, 'est_tokens' => intdiv((int) $details['prompt_chars'], 4)];
        $logOptions = ['details' => $details, 'entity_type' => $options['entity_type'] ?? null, 'entity_id' => $options['entity_id'] ?? null];
        if (array_key_exists('user_id', $options)) {
            $logOptions['user_id'] = $options['user_id'];
        }
        Events::log('ai_request', 'AI-запрос «' . $details['feature'] . '»: ' . $status . ' (' . $ms . ' мс)', $logOptions);
    }
}
