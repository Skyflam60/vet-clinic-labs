<?php
// bin/ai-check.php — проверка подключения к AI-сервису.
//
// Запуск:
//     php bin/ai-check.php           # отправить тестовый запрос выбранному сервису (AI_MODE: mock, anthropic или openai) и показать ответ
//     php bin/ai-check.php --stub    # проверить адаптеры и повторы на учебной заглушке (bin/ai-stub.php): без ключа и без сети
// Код завершения: 0 — всё хорошо, 1 — есть ошибки.
// Режим --stub проверяет задания 1.1, 1.2 (разбор ответов) и 2.2 (повторы).

declare(strict_types=1);

define('BASE_PATH', dirname(__DIR__));
define('APP_PATH', BASE_PATH . '/app');
require APP_PATH . '/autoload.php';
require APP_PATH . '/helpers.php';

use App\Ai\AiException;
use App\Ai\AiService;
use App\Ai\AnthropicClient;
use App\Ai\OpenAiClient;

// ---------- Обычная проверка: один тестовый запрос выбранному сервису ----------
if (!in_array('--stub', $argv, true)) {
    $c = config('ai');
    $client = AiService::client();
    echo 'режим: ' . $c['mode'] . ', адаптер: ' . $client->name() . ', модель: ' . $client->model() . "\n";
    if ($c['mode'] !== 'mock') {
        $key = $c['mode'] === 'anthropic' ? $c['anthropic']['key'] : $c['openai']['key'];
        echo 'ключ: ' . ($key === '' ? 'НЕ ЗАДАН (переменная окружения ' . ($c['mode'] === 'anthropic' ? 'ANTHROPIC_API_KEY' : 'OPENAI_API_KEY') . ')' : 'задан (' . strlen($key) . ' символов, сам ключ не показывается)') . "\n";
    }
    $started = microtime(true);
    try {
        $result = $client->complete('Отвечай одним коротким словом.', 'Скажи слово: привет', ['max_tokens' => 20]);
    } catch (AiException $e) {
        echo 'ОШИБКА (код ' . $e->getCode() . ($e->retryable ? ', повтор имеет смысл' : ', повтор не поможет') . '): ' . App\Ai\AiGuard::redact($e->getMessage()) . "\n";
        exit(1);
    }
    printf("ответ за %.2f с: %s (токены: вход %s, выход %s)\n", microtime(true) - $started, trim($result['text']), $result['input_tokens'] ?? '?', $result['output_tokens'] ?? '?');
    echo "AI-сервис отвечает.\n";
    exit(0);
}

// ---------- Проверка на заглушке ----------
$socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);             // свободный порт: открыть и сразу закрыть
$port = (int) explode(':', stream_socket_get_name($socket, false))[1];
fclose($socket);
$process = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", BASE_PATH . '/bin/ai-stub.php'], [1 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w'], 2 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w']], $pipes, BASE_PATH);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port, $e1, $e2, 0.2); $i++) {
    usleep(100_000);
}
register_shutdown_function(function () use ($process): void {
    proc_terminate($process);
});

putenv('AI_BACKOFF_MS=0');                                                      // повторы без пауз: проверка должна идти быстро
$ok = true;
function check(string $name, bool $good, string $details = ''): void
{
    global $ok;
    $ok = $ok && $good;
    echo '  ' . ($good ? "\033[32mPASS\033[0m" : "\033[31mFAIL\033[0m") . "  $name" . (!$good && $details !== '' ? "  ($details)" : '') . "\n";
}
function attempt(callable $f): array                                           // выполняет $f, возвращает [результат или null, исключение или null]
{
    try {
        return [$f(), null];
    } catch (AiException $e) {
        return [null, $e];
    }
}
$url = "http://127.0.0.1:$port";
$adapters = [
    'Claude API'              => fn(string $key = 'test-key', int $timeout = 5) => new AnthropicClient($url, $key, 'stub-model', '2023-06-01', $timeout, 2),
    'OpenAI-совместимый API'  => fn(string $key = 'test-key', int $timeout = 5) => new OpenAiClient($url . '/v1', $key, 'stub-model', $timeout, 2),
];
foreach ($adapters as $title => $make) {
    $todo = $title === 'Claude API' ? '1.1' : '1.2';
    echo "\n$title (разбор ответа: TODO $todo)\n";

    [$r, $e] = attempt(fn() => $make()->complete('правила', 'привет, мир'));
    check('успешный ответ: текст и токены разобраны', $r !== null && str_starts_with($r['text'], 'Ответ заглушки: привет') && ($r['input_tokens'] ?? 0) > 0, $e ? $e->getMessage() : json_encode($r, JSON_UNESCAPED_UNICODE));

    [, $e] = attempt(fn() => $make('неверный-ключ')->complete('правила', 'привет'));
    check('неверный ключ: ошибка 401, повторять не нужно', $e !== null && $e->getCode() === 401 && !$e->retryable, $e ? 'код ' . $e->getCode() . ', retryable=' . var_export($e->retryable, true) : 'ошибки нет');

    [, $e] = attempt(fn() => $make()->complete('правила', 'плохой запрос [[stub:400]]'));
    check('плохой запрос: ошибка 400, повторять не нужно', $e !== null && $e->getCode() === 400 && !$e->retryable && str_contains($e->getMessage(), 'плохой запрос'), $e ? $e->getMessage() : 'ошибки нет');

    [, $e] = attempt(fn() => $make()->complete('правила', 'сбой [[stub:500]]'));
    check('сбой сервиса: ошибка 500, повторить имеет смысл', $e !== null && $e->getCode() === 500 && $e->retryable, $e ? 'код ' . $e->getCode() . ', retryable=' . var_export($e->retryable, true) : 'ошибки нет');

    [, $e] = attempt(fn() => $make()->complete('правила', 'много запросов [[stub:429=1000]]'));
    check('слишком много запросов: ошибка 429, повторить имеет смысл, прочитан Retry-After', $e !== null && $e->getCode() === 429 && $e->retryable && $e->retryAfter === 0, $e ? 'код ' . $e->getCode() . ', retryAfter=' . var_export($e->retryAfter, true) : 'ошибки нет');

    [, $e] = attempt(fn() => $make()->complete('правила', 'мусор [[stub:garbage]]'));
    check('ответ 200, но не JSON: ошибка 502 «неожиданный формат»', $e !== null && $e->getCode() === 502, $e ? 'код ' . $e->getCode() : 'ошибки нет');

    [, $e] = attempt(fn() => $make('test-key', 1)->complete('правила', 'медленно [[stub:slow]]'));
    check('таймаут: ошибка без кода ответа (0), повторить имеет смысл', $e !== null && $e->getCode() === 0 && $e->retryable, $e ? 'код ' . $e->getCode() : 'ошибки нет');

    echo "повторы (TODO 2.2)\n";
    $marker = '[[stub:fail=2:' . bin2hex(random_bytes(3)) . ']]';              // имя в метке: у каждой проверки свой счётчик сбоев
    [$r, $e] = attempt(fn() => AiService::callWithRetry($make(), 'правила', "нестабильный $marker", []));
    check('«нестабильный» запрос (два сбоя подряд) получился с третьей попытки', $r !== null && ($r['attempts'] ?? 0) === 3, $e ? 'ошибка: ' . $e->getMessage() : 'попыток: ' . ($r['attempts'] ?? '?'));

    [, $e] = attempt(fn() => AiService::callWithRetry($make(), 'правила', 'сбой [[stub:500]]', []));
    check('постоянный сбой: три попытки и отказ', $e !== null && $e->attempts === 3, $e ? 'попыток: ' . $e->attempts : 'ошибки нет');

    [, $e] = attempt(fn() => AiService::callWithRetry($make('неверный-ключ'), 'правила', 'привет', []));
    check('неверный ключ: одна попытка (повторять бессмысленно)', $e !== null && $e->attempts === 1, $e ? 'попыток: ' . $e->attempts : 'ошибки нет');
}

echo $ok ? "\nАдаптеры работают.\n" : "\nЕсть ошибки: проверьте задания 1.1, 1.2 и 2.2.\n";
exit($ok ? 0 : 1);
