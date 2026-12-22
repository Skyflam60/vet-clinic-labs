<?php
// bin/smoke.php — «дымовая» проверка всей системы: работает ли каждый компонент и дружат ли они между собой (лабораторная работа №16).
//
// Название «smoke test» пришло из электроники: включили устройство, и если не пошёл дым, можно проверять дальше.
// Скрипт за несколько секунд проверяет все программы системы и для каждой печатает результат:
//   ✔  всё хорошо        ✘  сломано (с подсказкой, что делать)        !  работает, но есть замечание        —  пропущено (необязательный компонент не запущен)
//
// Запуск (сервер приложения должен работать: php -S localhost:8000 -t public):
//     php bin/smoke.php
//     php bin/smoke.php --url=http://localhost:8080      # другой адрес сервера
//     php bin/smoke.php --strict                          # необязательные компоненты тоже обязательны (для полного стенда перед демонстрацией)
//     php bin/smoke.php --no-worker                       # не запускать воркер самому (проверить работающий)
// Код завершения: 0 — все обязательные компоненты в порядке, 1 — есть ✘.
//
// Какие компоненты обязательны: PostgreSQL, Redis, кеш, очередь с воркером, REST API с входом, журнал событий и AI-сервис (в режиме mock).
// Необязательны (на слабом компьютере их можно не запускать): OpenSearch (поиск работает через PostgreSQL), ClickHouse и Grafana (аналитика).

declare(strict_types=1);

define('BASE_PATH', dirname(__DIR__));
define('APP_PATH', BASE_PATH . '/app');
require APP_PATH . '/autoload.php';
require APP_PATH . '/helpers.php';

use App\Core\Cache;
use App\Core\ClickHouse;
use App\Core\Database;
use App\Core\Queue;
use App\Core\Search;

$options = getopt('', ['url::', 'strict', 'no-worker']);
$base = rtrim((string) ($options['url'] ?? 'http://localhost:8000'), '/');
$strict = isset($options['strict']);
$noWorker = isset($options['no-worker']);

// ---------------------------------------------------------------------
// Инструменты (ГОТОВО)
// ---------------------------------------------------------------------

// Результаты проверок: ['ok'|'fail'|'warn'|'skip', сообщение, подсказка]
function ok(string $message): array { return ['ok', $message, '']; }
function fail(string $message, string $hint): array { return ['fail', $message, $hint]; }
function warn(string $message, string $hint = ''): array { return ['warn', $message, $hint]; }
function skip(string $message): array { return ['skip', $message, '']; }

// HTTP-запрос к приложению. Возвращает ['status' => код (0, если сервер не ответил), 'headers' => [...], 'json' => массив|null].
function http(string $method, string $url, ?string $token = null, ?array $body = null, ?string $basicAuth = null): array
{
    $headers = ['Accept: application/json'];
    if ($token !== null) {
        $headers[] = 'Authorization: Bearer ' . $token;
    }
    if ($body !== null) {
        $headers[] = 'Content-Type: application/json';
    }
    $context = stream_context_create(['http' => [
        'method' => $method, 'header' => implode("\r\n", $headers) . ($basicAuth !== null ? "\r\nAuthorization: Basic " . base64_encode($basicAuth) : ''),
        'content' => $body !== null ? json_encode($body, JSON_UNESCAPED_UNICODE) : '', 'ignore_errors' => true, 'timeout' => 10,
    ]]);
    $text = @file_get_contents($url, false, $context);
    if ($text === false) {
        return ['status' => 0, 'headers' => [], 'json' => null];
    }
    $status = 0;
    $responseHeaders = [];
    foreach ($http_response_header as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d+)#', $line, $m)) {
            $status = (int) $m[1];
        } elseif (str_contains($line, ':')) {
            [$name, $value] = explode(':', $line, 2);
            $responseHeaders[strtolower(trim($name))] = trim($value);
        }
    }
    return ['status' => $status, 'headers' => $responseHeaders, 'json' => json_decode($text, true)];
}

// Токен руководителя (Анны) для проверок API: [токен|null, текст ошибки]
function managerToken(): array
{
    global $base;
    static $result = null;
    if ($result === null) {
        $r = http('POST', $base . '/api/auth/login', null, ['email' => 'anna@example.com', 'password' => '123456']);
        if ($r['status'] === 0) {
            $result = [null, "сервер не отвечает на $base (запустите: php -S localhost:8000 -t public)"];
        } elseif ($r['status'] !== 200) {
            $result = [null, 'вход под anna@example.com вернул код ' . $r['status'] . ' (база создана? php bin/init-db.php)'];
        } else {
            $result = [$r['json']['token'] ?? null, ''];
        }
    }
    return $result;
}

// Запускает воркер, который выполняет всё, что есть в очереди, и выходит. Возвращает вывод воркера.
function runWorker(): string
{
    $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(BASE_PATH . '/bin/worker.php') . ' --until-empty';
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, BASE_PATH, array_merge(getenv(), ['NOTIFY_SECONDS' => '0', 'REPORT_SECONDS' => '0']));
    $log = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);
    return $log;
}

// ---------------------------------------------------------------------
// Проверки компонентов
// ---------------------------------------------------------------------

// PostgreSQL: есть ли подключение и все ли таблицы на месте (миграции выполнены).
function checkDatabase(): array
{
    try {
        $pdo = Database::connection();
    } catch (Throwable $e) {
        return fail('нет подключения к PostgreSQL: ' . $e->getMessage(), 'docker compose up -d; проверьте переменные DB_HOST и DB_PORT (или конфигурацию config/app.php)');
    }
    $expected = ['users', 'projects', 'tasks', 'auth_tokens', 'notifications', 'report_requests', 'events', 'ai_jobs'];   // таблицы из sql/schema.sql
    $have = $pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema = 'public'")->fetchAll(PDO::FETCH_COLUMN);
    $missing = array_values(array_diff($expected, $have));
    if ($missing) {
        return fail('нет таблиц: ' . implode(', ', $missing), 'php bin/init-db.php (создаёт таблицы, если их нет) или php bin/reset-db.php (создаёт заново)');
    }
    $users = (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
    return ok('подключение есть, таблиц ' . count($expected) . ' из ' . count($expected) . ', участников: ' . $users);
}

// Redis: отвечает ли сервер.
function checkRedis(): array
{
    try {
        $redis = Queue::redis();                          // бросает исключение, если Redis не отвечает
        $info = $redis->info('server');
        $redis->ping();
    } catch (Throwable $e) {
        return fail($e->getMessage(), 'docker compose up -d; проверьте переменные REDIS_HOST и REDIS_PORT');   // сообщение исключения уже говорит: «Очередь недоступна: Redis не отвечает (адрес)»
    }
    return ok('отвечает, версия ' . ($info['redis_version'] ?? '?'));
}

// Очередь и воркер: поставленная задача должна быть выполнена.
function checkQueue(): array
{
    global $noWorker;
    try {
        $id = Queue::push('demo', ['seconds' => 0]);                   // учебная задача, ничего не делает
    } catch (Throwable $e) {
        return fail('не удалось поставить задачу в очередь: ' . $e->getMessage(), 'проверьте Redis (см. выше)');
    }
    if ($id === '') {
        return fail('Queue::push вернул пустой номер задачи', 'лабораторная работа №11, задание 1.1 (app/Core/Queue.php)');
    }
    $deadline = time() + 5;                                            // вдруг воркер уже работает в другом окне: подождём, пока он возьмёт задачу
    while (time() < $deadline) {
        $s = Queue::stats();
        if ($s['waiting'] + $s['processing'] === 0) {
            return ok('задача №' . $id . ' выполнена воркером, который уже работает');
        }
        usleep(300_000);
    }
    if ($noWorker) {
        return fail('воркер не работает: задача №' . $id . ' осталась в очереди', 'запустите в отдельном окне: php bin/worker.php');
    }
    runWorker();                                                       // воркера нет: запускаем свой на время проверки
    $s = Queue::stats();
    if ($s['waiting'] + $s['processing'] > 0 || $s['dead'] > 0) {
        return fail('задача не выполнена (ожидают ' . $s['waiting'] . ', в работе ' . $s['processing'] . ', мёртвых ' . $s['dead'] . ')', 'php bin/queue-stats.php --dead; лабораторная работа №11, часть 3 (bin/worker.php)');
    }
    return warn('очередь работает, но воркер сейчас не запущен (для проверки запускался временный)', 'запустите в отдельном окне: php bin/worker.php');
}

// REST API и вход: сервер отвечает, без токена 401, с токеном данные.
function checkApi(): array
{
    global $base;
    $r = http('GET', $base . '/api/tasks');
    if ($r['status'] === 0) {
        return fail("сервер не отвечает на $base", 'запустите приложение: php -S localhost:8000 -t public (или --url=адрес)');
    }
    if ($r['status'] !== 401) {
        return fail('GET /api/tasks без токена вернул ' . $r['status'] . ', а должен 401', 'защита API: public/index.php, require_auth');
    }
    $bad = http('POST', $base . '/api/auth/login', null, ['email' => 'anna@example.com', 'password' => 'неверный']);
    if ($bad['status'] !== 401) {
        return fail('вход с неверным паролем вернул ' . $bad['status'] . ', а должен 401', 'AuthController::login');
    }
    [$token, $error] = managerToken();
    if ($token === null) {
        return fail($error, 'php bin/init-db.php; проверьте, что сервер запущен из папки этой лабораторной работы');
    }
    $list = http('GET', $base . '/api/tasks', $token);
    if ($list['status'] !== 200 || !is_array($list['json'])) {
        return fail('GET /api/tasks с токеном вернул ' . $list['status'], 'журнал сервера и php bin/reset-db.php');
    }
    return ok('401 без токена и при неверном пароле, вход работает, задач в списке: ' . count($list['json']) . ' (всего ' . ($list['headers']['x-total-count'] ?? '?') . ')');
}

// Кеш: второй одинаковый запрос должен прийти из Redis (заголовок X-Cache: HIT).
function checkCache(): array
{
    global $base;
    [$token, $error] = managerToken();
    if ($token === null) {
        return fail($error, 'см. проверку REST API');
    }
    http('GET', $base . '/api/projects', $token);                      // первый запрос кладёт список в кеш (MISS), если его там не было
    $second = http('GET', $base . '/api/projects', $token);
    $state = $second['headers']['x-cache'] ?? '(заголовка нет)';
    if ($state === 'BYPASS') {
        return fail('кеш не работает: X-Cache: BYPASS (Redis недоступен для приложения или кеш выключен)', 'проверьте REDIS_PORT у сервера и CACHE_ENABLED');
    }
    if ($state !== 'HIT') {
        return fail("второй запрос не из кеша: X-Cache: $state", 'лабораторная работа №10, часть 2–3 (Cache::remember, CachedProjectRepository)');
    }
    return ok('второй запрос списка проектов взят из Redis (X-Cache: HIT)');
}

// Журнал событий: API отдаёт события (только руководителю), в таблице есть записи.
function checkEvents(): array
{
    global $base;
    [$token, $error] = managerToken();
    if ($token === null) {
        return fail($error, 'см. проверку REST API');
    }
    $r = http('GET', $base . '/api/events?limit=1', $token);
    if ($r['status'] !== 200) {
        return fail('GET /api/events вернул ' . $r['status'], 'лабораторная работа №12, часть 3 (EventApiController)');
    }
    $total = (int) ($r['headers']['x-total-count'] ?? 0);
    if ($total === 0) {
        return fail('журнал пуст (хотя вход Анны уже должен быть записан)', 'лабораторная работа №12, часть 2 (Events::log, AuthController)');
    }
    return ok("в журнале событий записей: $total");
}

// OpenSearch (необязательно): отвечает ли сервер и ищет ли приложение через него.
function checkSearch(): array
{
    global $base;
    if (!config('search')['enabled']) {
        return skip('выключен (SEARCH_ENABLED=0): поиск работает через PostgreSQL');
    }
    try {
        $ping = Search::ping();
    } catch (Throwable $e) {
        $ping = false;
    }
    if (!$ping) {
        return skip('не запущен (' . config('search')['url'] . '): поиск работает через PostgreSQL. Запуск: docker compose --profile search up -d');
    }
    [$token] = managerToken();
    $r = http('GET', $base . '/api/search?q=' . rawurlencode('форма'), $token);   // «форму» из названия задачи находит только настоящий поиск: с учётом словоформ
    $engine = $r['headers']['x-search-engine'] ?? '?';
    if ($engine !== 'opensearch') {
        return fail("OpenSearch запущен, но приложение ищет через «{$engine}»", 'php bin/reindex.php; проверьте OPENSEARCH_PORT у сервера приложения');
    }
    return ok('версия ' . Search::version() . ', приложение ищет через него (X-Search-Engine: opensearch), найдено по слову «форма»: ' . ($r['headers']['x-total-count'] ?? '?'));
}

// ClickHouse (необязательно): отвечает ли сервер, есть ли таблица и выгружаются ли события.
function checkClickHouse(): array
{
    if (!config('clickhouse')['enabled']) {
        return skip('выключен (CLICKHOUSE_ENABLED=0): журнал остаётся только в PostgreSQL');
    }
    if (!ClickHouse::ping()) {
        return skip('не запущен (' . config('clickhouse')['url'] . '): аналитика недоступна. Запуск: docker compose --profile analytics up -d');
    }
    try {
        $inCh = (int) (ClickHouse::query('SELECT count() AS n FROM events')[0]['n'] ?? 0);
    } catch (Throwable $e) {
        return fail('ClickHouse работает, но таблицы events нет: ' . $e->getMessage(), 'php bin/clickhouse-init.php');
    }
    $inPg = (int) Database::connection()->query('SELECT COUNT(*) FROM events')->fetchColumn();
    if ($inCh === 0 && $inPg > 0) {
        return warn("события в ClickHouse не выгружены (в PostgreSQL их $inPg, в ClickHouse 0)", 'php bin/export-events.php --all или запустите воркер: php bin/worker.php');
    }
    return ok("таблица events есть, событий в ClickHouse: $inCh (в PostgreSQL: $inPg)");
}

// Grafana (необязательно): отвечает ли сервер и подключён ли источник данных ClickHouse.
function checkGrafana(): array
{
    $url = rtrim(getenv('GRAFANA_URL') ?: 'http://127.0.0.1:' . (getenv('GRAFANA_PORT') ?: '3000'), '/');
    $health = http('GET', $url . '/api/health');
    if ($health['status'] !== 200) {
        return skip("не запущена ($url): панели недоступны. Запуск: docker compose --profile analytics up -d");
    }
    $sources = http('GET', $url . '/api/datasources', null, null, 'admin:admin');
    $names = $sources['status'] === 200 && is_array($sources['json']) ? array_column($sources['json'], 'name') : [];
    if ($names === []) {
        return warn('Grafana работает (версия ' . ($health['json']['version'] ?? '?') . '), но источников данных не видно (вход admin / admin изменён?)', 'откройте ' . $url . ' → Connections → Data sources');
    }
    return ok('версия ' . ($health['json']['version'] ?? '?') . ', источники данных: ' . implode(', ', $names));
}

// AI-сервис: какой адаптер подключён и отвечает ли он.
function checkAi(): array
{
    global $base;
    [$token, $error] = managerToken();
    if ($token === null) {
        return fail($error, 'см. проверку REST API');
    }
    $status = http('GET', $base . '/api/ai/status', $token);
    if ($status['status'] !== 200) {
        return fail('GET /api/ai/status вернул ' . $status['status'], 'лабораторная работа №15 (AiApiController)');
    }
    $r = http('POST', $base . '/api/ai/describe', $token, ['title' => 'Подключить оплату картой']);
    if ($r['status'] !== 200) {
        return fail('POST /api/ai/describe вернул ' . $r['status'] . ': ' . ($r['json']['error'] ?? ''), 'AI_MODE=mock работает без ключа и сети; для настоящего AI проверьте ключ и AI_TIMEOUT');
    }
    $mode = $status['json']['mode'] ?? '?';
    return ok("режим $mode, модель " . ($status['json']['model'] ?? '?') . ', описание получено' . ($mode === 'mock' ? ' (mock: ответы «ненастоящие», без сети)' : ''));
}

// ---------------------------------------------------------------------
// Запуск проверок и итог (ГОТОВО)
// ---------------------------------------------------------------------

$checks = [
    ['PostgreSQL и таблицы', true, 'checkDatabase'],
    ['Redis', true, 'checkRedis'],
    ['Кеш', true, 'checkCache'],
    ['Очередь и воркер', true, 'checkQueue'],
    ['REST API и вход', true, 'checkApi'],
    ['Журнал событий', true, 'checkEvents'],
    ['OpenSearch (поиск)', false, 'checkSearch'],
    ['ClickHouse (аналитика)', false, 'checkClickHouse'],
    ['Grafana (панели)', false, 'checkGrafana'],
    ['AI-сервис', true, 'checkAi'],
];

$colors = ['ok' => ["\033[32m", '✔'], 'fail' => ["\033[31m", '✘'], 'warn' => ["\033[33m", '!'], 'skip' => ["\033[90m", '—']];
$counts = ['ok' => 0, 'fail' => 0, 'warn' => 0, 'skip' => 0];
echo "Проверка системы ($base)\n\n";
foreach ($checks as [$title, $required, $function]) {
    try {
        [$state, $message, $hint] = $function();
    } catch (Throwable $e) {
        [$state, $message, $hint] = fail('проверка упала с ошибкой: ' . $e->getMessage(), 'смотрите журнал сервера и сообщение выше');
    }
    if ($strict && !$required && $state === 'skip') {
        [$state, $message, $hint] = fail('в режиме --strict компонент обязателен, а он ' . $message, 'запустите все программы: docker compose --profile full up -d');
    }
    $counts[$state]++;
    [$color, $mark] = $colors[$state];
    echo $color . $mark . "\033[0m  " . $title . str_repeat(' ', max(0, 24 - (int) preg_match_all('/./u', $title))) . ' ' . $message . "\n";   // ширина считается в символах: русские буквы занимают по два байта
    if ($hint !== '' && $state !== 'ok') {
        printf("   \033[90m→ %s\033[0m\n", $hint);
    }
}
echo "\nИтого: {$counts['ok']} в порядке, {$counts['fail']} сломано, {$counts['warn']} с замечанием, {$counts['skip']} пропущено\n";
exit($counts['fail'] === 0 ? 0 : 1);
