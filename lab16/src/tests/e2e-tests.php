<?php
// tests/e2e-tests.php — сквозные (end-to-end) тесты всей системы (лабораторная работа №16).
//
// Что это такое. Тесты в api-tests.php проверяют компоненты по одному: вход, кеш, очередь, поиск... Сквозной тест проходит весь путь пользователя
// через ВСЕ компоненты подряд: вошёл → создал задачу → сменил статус → воркер отправил уведомление → событие попало в журнал → задачу нашёл поиск →
// событие дошло до ClickHouse → AI сделал резюме → отчёт построился. Если хотя бы одно звено сломано, сломается весь сценарий:
// именно так проверяют, что компоненты не просто работают, а работают ВМЕСТЕ.
//
// Запуск (сервер должен работать: php -S localhost:8000 -t public):
//     php tests/e2e-tests.php
//     php tests/e2e-tests.php http://localhost:8000     # другой адрес сервера
//     php tests/e2e-tests.php --skip-search             # OpenSearch не запущен: поиск проверяется через запасной вариант (PostgreSQL)
//     php tests/e2e-tests.php --skip-analytics          # ClickHouse и Grafana не запущены: шаги аналитики пропускаются
// Разделы: 33 — запуск и интеграция (smoke, init-db), 34 — сквозной сценарий, 35 — ошибки и устойчивость, 36 — оптимизация, 37 — свои сценарии.
// Как и api-tests.php, тесты сами запускают воркер (bin/worker.php --until-empty) и очищают очередь: отдельный воркер на время тестов остановите.
// В начале база возвращается к исходному состоянию (bin/reset-db.php). Код завершения 0 — все проверки прошли, 1 — есть ошибки.

declare(strict_types=1);

$args = array_values(array_filter(array_slice($argv, 1), fn(string $a): bool => !str_starts_with($a, '--')));
$skipSearch = in_array('--skip-search', $argv, true);
$skipAnalytics = in_array('--skip-analytics', $argv, true);
$base = rtrim($args[0] ?? 'http://localhost:8000', '/');
$root = dirname(__DIR__);

define('BASE_PATH', $root);
define('APP_PATH', $root . '/app');
require APP_PATH . '/autoload.php';
require APP_PATH . '/helpers.php';

use App\Core\ClickHouse;
use App\Core\Database;
use App\Core\Queue;

// ---------------------------------------------------------------------
// Инструменты теста (ГОТОВО)
// ---------------------------------------------------------------------

// Отправляет запрос. Возвращает ['status' => 200, 'headers' => [...], 'json' => [...], 'body' => '...'].
// Последний параметр — адрес другого сервера (для проверок «система без Redis»): по умолчанию запрос идёт на основной сервер.
function call(string $method, string $path, ?array $body = null, ?string $token = null, ?string $rawBody = null, array $extraHeaders = [], ?string $baseUrl = null): array
{
    global $base;
    $headers = ['Accept: application/json', ...$extraHeaders];
    if ($token !== null) {
        $headers[] = 'Authorization: Bearer ' . $token;
    }
    $content = $rawBody ?? ($body !== null ? json_encode($body, JSON_UNESCAPED_UNICODE) : null);
    if ($content !== null) {
        $headers[] = 'Content-Type: application/json';
    }
    $context = stream_context_create(['http' => [
        'method' => $method, 'header' => implode("\r\n", $headers), 'content' => $content ?? '', 'ignore_errors' => true, 'timeout' => 20,
    ]]);
    $url = ($baseUrl ?? $base) . $path;
    $text = @file_get_contents($url, false, $context);
    for ($attempt = 1; $text === false && $attempt <= 2; $attempt++) {      // встроенный сервер PHP изредка обрывает соединение: пробуем ещё раз
        usleep(300_000);
        $text = @file_get_contents($url, false, $context);
    }
    if ($text === false) {
        fwrite(STDERR, "Не удалось подключиться к $url. Запущен ли сервер (php -S localhost:8000 -t public)?\n");
        exit(2);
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
    return ['status' => $status, 'headers' => $responseHeaders, 'json' => json_decode($text, true), 'body' => $text];
}

function login(string $email, string $password = '123456', ?string $baseUrl = null): string
{
    $r = call('POST', '/api/auth/login', ['email' => $email, 'password' => $password], null, null, [], $baseUrl);
    return $r['json']['token'] ?? '';
}

$passed = 0;
$failed = 0;

function check(string $name, bool $ok, string $details = ''): void
{
    global $passed, $failed;
    if ($ok) {
        $passed++;
        echo "  \033[32mPASS\033[0m  $name\n";
    } else {
        $failed++;
        echo "  \033[31mFAIL\033[0m  $name" . ($details !== '' ? "  ($details)" : '') . "\n";
    }
}

function expectStatus(string $name, int $expected, array $r): void
{
    check($name . ' → ' . $expected, $r['status'] === $expected, 'получен код ' . $r['status']);
}

function section(string $title): void
{
    echo "\n$title\n";
}

function rows(array $r): array
{
    return is_array($r['json']) && array_is_list($r['json']) ? $r['json'] : [];
}

// Запускает воркер, который выполняет всё, что есть в очереди, и выходит. Паузы «отправки» и повторов сокращены до нуля.
// $extraEnv — свои переменные окружения воркера (например, CLICKHOUSE_PORT=1: «воркеру недоступен ClickHouse»). Возвращает журнал воркера.
function runWorker(array $extraEnv = []): string
{
    global $root;
    $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/worker.php') . ' --until-empty';
    $env = array_merge(getenv(), ['NOTIFY_SECONDS' => '0', 'REPORT_SECONDS' => '0', 'QUEUE_BACKOFF' => '0'], $extraEnv);
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
    $log = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);
    return $log;
}

// Запускает второй экземпляр приложения на свободном порту с особыми переменными окружения (ГОТОВО).
// Так проверяют, как система живёт, когда часть её компонентов недоступна: например, REDIS_PORT=1 — «Redis не отвечает» (на порту 1 никого нет).
// База данных остаётся той же, что у основного сервера. Возвращает ['process' => ..., 'base' => адрес] или null, если сервер не запустился.
function startServer(array $env): ?array
{
    global $root;
    $socket = stream_socket_server('tcp://127.0.0.1:0');                // просим систему выдать свободный порт
    $port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
    fclose($socket);
    $devNull = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $process = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', $root . '/public'], [0 => ['pipe', 'r'], 1 => ['file', $devNull, 'w'], 2 => ['file', $devNull, 'w']], $pipes, $root, array_merge(getenv(), $env));
    for ($i = 0; $i < 50; $i++) {                                       // ждём до 5 секунд, пока сервер начнёт отвечать
        $connection = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
        if ($connection !== false) {
            fclose($connection);
            return ['process' => $process, 'base' => "http://127.0.0.1:$port"];
        }
        usleep(100_000);
    }
    proc_terminate($process);
    return null;
}

function stopServer(?array $server): void
{
    if ($server !== null) {
        proc_terminate($server['process']);
        proc_close($server['process']);
    }
}

// Запускает PHP-скрипт приложения и возвращает [код завершения, вывод без цветовых кодов] (ГОТОВО).
function runScript(string $script, array $arguments = [], array $env = []): array
{
    global $root;
    $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/' . $script) . ' ' . implode(' ', array_map('escapeshellarg', $arguments));
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, array_merge(getenv(), $env));
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($process), (string) preg_replace('/\x1b\[[0-9;]*m/', '', $output)];
}

// Сколько задач данного типа ждёт в очереди.
function queued(string $type): int
{
    $count = 0;
    foreach (Queue::redis()->lRange('queue:default', 0, -1) as $raw) {
        if ((json_decode($raw, true)['type'] ?? '') === $type) {
            $count++;
        }
    }
    return $count;
}

// В режиме «без OpenSearch» и «без ClickHouse» запускаемые скрипты получают соответствующие переменные окружения (ГОТОВО)
$scriptEnv = ($skipSearch ? ['SEARCH_ENABLED' => '0'] : []) + ($skipAnalytics ? ['CLICKHOUSE_ENABLED' => '0'] : []);
if ($skipSearch) {
    putenv('SEARCH_ENABLED=0');
}
if ($skipAnalytics) {
    putenv('CLICKHOUSE_ENABLED=0');
}

$devNull = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/reset-db.php') . ' > ' . $devNull);
Queue::flush();

$manager = login('anna@example.com');                      // руководитель
$developer = login('igor@example.com');                    // разработчик
$tester = login('maria@example.com');                      // тестировщик

// ---------------------------------------------------------------------
section('33. Запуск системы: smoke-проверка и первый запуск (шаг 1)');
// ---------------------------------------------------------------------
[$code, $smoke] = runScript('bin/smoke.php', ['--url=' . $base], $scriptEnv);   // если воркер не запущен, смоук запускает свой на время проверки
$broken = array_values(array_filter(explode("\n", $smoke), fn(string $l): bool => str_starts_with($l, '✘')));
// «Очередь и воркер» может быть с замечанием (!: воркер не работал постоянно), но не ✘
foreach (['PostgreSQL и таблицы', 'Redis', 'Кеш', 'REST API и вход', 'Журнал событий', 'AI-сервис'] as $component) {
    $line = array_values(array_filter(explode("\n", $smoke), fn(string $l): bool => str_contains($l, $component)))[0] ?? '(строки нет)';
    check("smoke: «{$component}» — ✔", str_starts_with($line, '✔'), trim($line));
}
$queueLine = array_values(array_filter(explode("\n", $smoke), fn(string $l): bool => str_contains($l, 'Очередь и воркер')))[0] ?? '(строки нет)';
check('smoke: «Очередь и воркер» не сломана (✔ или ! с подсказкой)', !str_starts_with($queueLine, '✘') && !str_contains($queueLine, 'не написана'), trim($queueLine));
Queue::flush();                                            // смоук мог оставить свою учебную задачу

// init-db.php: безопасный запуск. Данные не трогает, а пустую базу создаёт
$marker = 'init-db-' . substr(md5((string) microtime(true)), 0, 6);
Database::connection()->prepare("INSERT INTO tasks (project_id, title) VALUES (1, :title)")->execute(['title' => 'Метка ' . $marker]);
[$code, $out] = runScript('bin/init-db.php');
check('init-db на готовой базе: «база уже создана»', str_contains($out, 'уже создана'), trim($out));
$survived = (int) Database::connection()->query("SELECT COUNT(*) FROM tasks WHERE title = 'Метка $marker'")->fetchColumn();
check('init-db не стёр данные: задача-метка на месте', $survived === 1, "найдено: $survived");
Database::connection()->exec('DROP TABLE users CASCADE');   // «чистый компьютер»: главной таблицы нет
[$code, $out] = runScript('bin/init-db.php');
try {
    $users = (int) Database::connection()->query('SELECT COUNT(*) FROM users')->fetchColumn();
} catch (Throwable $e) {
    $users = -1;                                           // таблицы users нет: init-db.php не создал базу (задание 1.4)
}
check('init-db на пустой базе создаёт таблицы и данные (в users 3 участника)', str_contains($out, 'база создана') && $users === 3, "участников: $users; " . trim($out));
// Таблицы пересозданы, а копии данных в ClickHouse и OpenSearch остались от прошлой базы (номера событий начались заново, и выгрузка
// решила бы, что всё уже перенесено). Поэтому после такого эксперимента возвращаем ВСЮ систему к исходному состоянию одной командой:
passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/reset-db.php') . ' > ' . $devNull);
$manager = login('anna@example.com');                      // токены пересозданы вместе с таблицами: входим заново
$developer = login('igor@example.com');
$tester = login('maria@example.com');
Queue::flush();

// ---------------------------------------------------------------------
section('34. Сквозной сценарий: от входа до отчёта (шаг 2)');
// ---------------------------------------------------------------------
$mark = 'e2e' . substr(md5((string) microtime(true)), 0, 8);   // уникальное слово: по нему задача находится среди всех
$created = call('POST', '/api/tasks', ['title' => "Подтвердить запись на вакцинацию $mark", 'project_id' => 1, 'priority' => 'high'], $developer);
$taskId = $created['json']['id'] ?? 0;
expectStatus('1. Игорь создаёт задачу', 201, $created);
$card = call('GET', "/api/tasks/$taskId", null, $developer);
check('2. карточка задачи открывается (и попадает в кеш)', $card['status'] === 200 && ($card['json']['status'] ?? '') === 'new');

$started = microtime(true);
$patch = call('PATCH', "/api/tasks/$taskId", ['status' => 'in_progress'], $developer);
$ms = (microtime(true) - $started) * 1000;
check('3. смена статуса: ответ быстрый (меньше 1,5 с) и есть номер фоновой задачи X-Job-Id', $patch['status'] === 200 && $ms < 1500 && ($patch['headers']['x-job-id'] ?? '') !== '', round($ms) . ' мс, X-Job-Id: ' . ($patch['headers']['x-job-id'] ?? '—'));
$after = call('GET', "/api/tasks/$taskId", null, $developer);
check('4. карточка показывает новый статус (кеш сброшен при изменении)', ($after['json']['status'] ?? '') === 'in_progress');

$log = runWorker();
check('5. воркер выполнил фоновые задачи без ошибок', !str_contains($log, 'ОШИБКА') && Queue::stats()['dead'] === 0, trim(implode(' | ', array_slice(array_filter(explode("\n", $log), fn($l) => str_contains($l, 'ОШИБКА')), 0, 2))));
$notes = rows(call('GET', '/api/notifications', null, $manager));
check('6. руководитель получил уведомление об этой задаче', count(array_filter($notes, fn($n) => str_contains($n['message'] ?? '', $mark))) === 1);

// 7–8. Журнал событий: смена статуса записана, и по номеру запроса событие связывается с ответом сервера
$events = rows(call('GET', '/api/events?type=task_updated&limit=100', null, $manager));
$mine = array_values(array_filter($events, fn(array $e): bool => ($e['entity_id'] ?? 0) === $taskId));
check('7. в журнале есть событие task_updated об этой задаче', count($mine) >= 1, 'найдено событий: ' . count($mine));
check('8. в событии записан Игорь, а номер запроса совпадает с заголовком X-Request-Id ответа',
    ($mine[0]['user_name'] ?? '') === 'Игорь Смирнов' && ($mine[0]['request_id'] ?? 'a') === ($patch['headers']['x-request-id'] ?? 'b'));

// 9–10. Поиск: задачу находят по уникальному слову (через OpenSearch или, если его нет, через запасной вариант на PostgreSQL)
if (!$skipSearch && config('search')['enabled']) {
    try {
        App\Core\Search::request('POST', '/' . App\Core\Search::alias() . '/_refresh');   // OpenSearch показывает новые документы не мгновенно (раз в секунду): просим обновить сразу
    } catch (Throwable $e) {
    }
}
$found = call('GET', '/api/search?q=' . rawurlencode($mark), null, $developer);
$ids = array_column($found['json']['results'] ?? [], 'id');
check('9. поиск находит задачу по уникальному слову', in_array($taskId, $ids, true), 'найдено: ' . json_encode($ids) . ', движок: ' . ($found['headers']['x-search-engine'] ?? '?'));
check('10. в ответе поиска указан движок (opensearch или postgres) и время', in_array($found['headers']['x-search-engine'] ?? '', ['opensearch', 'postgres'], true) && isset($found['json']['took_ms']));

// 11–12. Аналитика: событие доехало до ClickHouse и видно в аналитическом запросе
if (!$skipAnalytics && config('clickhouse')['enabled'] && ClickHouse::ping()) {
    Queue::push('events_export', []);                      // просим выгрузить всё, что накопилось (обычно задачу ставит сам журнал, но не чаще раза в несколько секунд)
    runWorker();
    $inCh = (int) (ClickHouse::query("SELECT count() AS n FROM events WHERE entity_type = 'task' AND entity_id = {id:UInt32}", ['id' => $taskId])[0]['n'] ?? 0);
    check('11. события этой задачи есть в ClickHouse (создание и смена статуса)', $inCh >= 2, "найдено: $inCh");
    $types = array_column(ClickHouse::query('SELECT type, count() AS n FROM events GROUP BY type ORDER BY n DESC'), 'n', 'type');
    check('12. аналитический запрос «события по типам» видит task_updated', isset($types['task_updated']), 'типы: ' . implode(', ', array_keys($types)));
} else {
    echo "  --    11–12. ClickHouse не запущен или проверка выключена (--skip-analytics): шаги аналитики пропущены\n";
}

// 13. AI: резюме задачи (режим mock: без сети и без ключа)
$summary = call('POST', "/api/tasks/$taskId/ai/summary", null, $developer);
check('13. AI делает резюме задачи (в ответе есть её название)', $summary['status'] === 200 && str_contains($summary['json']['summary'] ?? '', $mark), 'код ' . $summary['status']);

// 14–16. Отчёт в фоне: заказ → воркер → файл со всеми задачами, в том числе новой
$report = call('POST', '/api/reports', [], $manager);
$reportId = $report['json']['id'] ?? 0;
check('14. заказ отчёта принят (202), статус queued', $report['status'] === 202 && ($report['json']['status'] ?? '') === 'queued');
runWorker();
$state = call('GET', "/api/reports/$reportId", null, $manager);
check('15. после воркера отчёт готов (done)', ($state['json']['status'] ?? '') === 'done', json_encode($state['json']['status'] ?? null));
$file = call('GET', "/api/reports/$reportId/download", null, $manager);
check('16. в CSV-файле есть созданная задача', $file['status'] === 200 && str_contains($file['body'], $mark));

// ---------------------------------------------------------------------
section('35. Ошибки и устойчивость: система при отказах (шаг 2)');
// ---------------------------------------------------------------------
expectStatus('неверный токен', 401, call('GET', '/api/tasks', null, str_repeat('a', 64)));
expectStatus('разработчик не видит журнал событий', 403, call('GET', '/api/events', null, $developer));
expectStatus('тестировщик не видит чужой отчёт', 403, call('GET', "/api/reports/$reportId", null, $tester));
expectStatus('проект с задачами не удаляется', 409, call('DELETE', '/api/projects/2', null, $manager));

// Без OpenSearch и без ClickHouse: второй экземпляр приложения, которому они «недоступны» (порт 1)
$noSearch = startServer(['OPENSEARCH_PORT' => '1', 'CLICKHOUSE_PORT' => '1', 'SEARCH_ENABLED' => '1', 'CLICKHOUSE_ENABLED' => '1']);
check('второй экземпляр приложения (без OpenSearch и ClickHouse) запустился', $noSearch !== null);
if ($noSearch !== null) {
    $b = $noSearch['base'];
    $token = login('igor@example.com', '123456', $b);
    $s = call('GET', '/api/search?q=' . rawurlencode($mark), null, $token, null, [], $b);
    check('поиск без OpenSearch работает через PostgreSQL (X-Search-Engine: postgres), а не падает', $s['status'] === 200 && ($s['headers']['x-search-engine'] ?? '') === 'postgres', 'код ' . $s['status'] . ', движок ' . ($s['headers']['x-search-engine'] ?? '?'));
    check('изменение задачи без ClickHouse работает как обычно (200)', call('PATCH', "/api/tasks/$taskId", ['status' => 'done'], $token, null, [], $b)['status'] === 200);
    runWorker(['CLICKHOUSE_PORT' => '1', 'OPENSEARCH_PORT' => '1']);
    check('воркер без ClickHouse и OpenSearch не падает, «мёртвых» задач нет', Queue::stats()['dead'] === 0 && Queue::stats()['waiting'] === 0, json_encode(Queue::stats()));
    stopServer($noSearch);
}

// Без Redis: второй экземпляр приложения, которому Redis «недоступен» (порт 1). Кеша и очереди нет, но система должна жить
$noRedis = startServer(['REDIS_PORT' => '1']);
check('экземпляр приложения без Redis запустился', $noRedis !== null);
if ($noRedis !== null) {
    $b = $noRedis['base'];
    $token = login('igor@example.com', '123456', $b);
    check('вход работает без Redis (токены хранятся в PostgreSQL)', strlen($token) === 64);
    $p = call('GET', '/api/projects', null, $token, null, [], $b);
    check('список проектов отдаётся без кеша (X-Cache: BYPASS)', $p['status'] === 200 && ($p['headers']['x-cache'] ?? '') === 'BYPASS', 'код ' . $p['status'] . ', X-Cache: ' . ($p['headers']['x-cache'] ?? '—'));
    $u = call('PATCH', "/api/tasks/$taskId", ['status' => 'new'], $token, null, [], $b);
    check('смена статуса работает без Redis (200), уведомление не поставлено (нет X-Job-Id)', $u['status'] === 200 && !isset($u['headers']['x-job-id']), 'код ' . $u['status']);
    expectStatus('заказ отчёта без очереди честно отвечает 503', 503, call('POST', '/api/reports', [], $token, null, [], $b));
    stopServer($noRedis);
}

// ---------------------------------------------------------------------
section('36. Оптимизация: найденные слабые места исправлены (шаг 3)');
// ---------------------------------------------------------------------
$h = call('GET', '/api/projects', null, $manager);
check('3.1  в ответах есть заголовок X-Response-Time (например, «12.3 ms»)', (bool) preg_match('/^\d+(\.\d+)? ms$/', $h['headers']['x-response-time'] ?? ''), 'получено «' . ($h['headers']['x-response-time'] ?? '') . '»');
check('3.1  в ответах есть заголовок X-DB-Queries (число запросов к базе)', ctype_digit($h['headers']['x-db-queries'] ?? 'x'), 'получено «' . ($h['headers']['x-db-queries'] ?? '') . '»');

[$code, $profile] = runScript('bin/profile.php', ['--url=' . $base, '--n=3'], $scriptEnv);
$line = array_values(array_filter(explode("\n", $profile), fn(string $l): bool => str_contains($l, 'Список проектов')))[0] ?? '';
preg_match('/Список проектов\s+([\d,]+)\s+([\d,]+)\s+([\d,]+)/u', $line, $m);
check('3.2  profile.php печатает таблицу: у сценария «Список проектов» среднее время больше нуля', $code === 0 && isset($m[2]) && (float) str_replace(',', '.', $m[2]) > 0, 'строка: «' . trim($line) . '»');

$me = call('GET', '/api/auth/me', null, $developer);
check('3.3  проверка входа делает ОДИН запрос к базе (X-DB-Queries: 1)', ($me['headers']['x-db-queries'] ?? '') === '1', 'запросов: ' . ($me['headers']['x-db-queries'] ?? '?'));

$page = call('GET', '/api/projects/2/tasks?limit=1', null, $manager);
check('3.4  задачи проекта выдаются страницами: limit=1 даёт одну задачу', count(rows($page)) === 1, 'получено задач: ' . count(rows($page)));
check('3.4  общее число задач проекта — в заголовке X-Total-Count (3)', ($page['headers']['x-total-count'] ?? '') === '3', 'получено «' . ($page['headers']['x-total-count'] ?? '') . '»');

$indexes = Database::connection()->query("SELECT indexname, indexdef FROM pg_indexes WHERE schemaname = 'public'")->fetchAll(PDO::FETCH_KEY_PAIR);
$has = fn(string $table, string $pattern): bool => count(array_filter($indexes, fn(string $def): bool => str_contains($def, ' ON public.' . $table . ' ') && preg_match($pattern, $def))) > 0;
check('3.5  индекс для поиска по части названия (GIN по триграммам, gin_trgm_ops)', $has('tasks', '/gin_trgm_ops/'));
check('3.5  индекс для сортировки по сроку (tasks: due_date)', $has('tasks', '/\(due_date/'));
check('3.5  индекс для удаления просроченных токенов (auth_tokens: expires_at)', $has('auth_tokens', '/\(expires_at/'));
check('3.5  индекс по внешнему ключу report_requests.user_id', $has('report_requests', '/\(user_id/'));
check('3.5  индекс по внешнему ключу ai_jobs.user_id', $has('ai_jobs', '/\(user_id/'));

// ---------------------------------------------------------------------
section('37. Свои сценарии');
$visit = "/api/tasks/$taskId/ai/checklist";
$firstVisit = call('POST', $visit, null, $developer);
$again = call('POST', $visit, null, $developer);
check('Врач получает список подготовки к визиту', $firstVisit['status'] === 200
    && in_array('Подтвердить визит у владельца', $firstVisit['json']['steps'] ?? [], true));
check('Повторный запрос по визиту использует кеш', ($again['headers']['x-ai-cache'] ?? '') === 'HIT'
    && $again['json']['steps'] === $firstVisit['json']['steps']);
$edited = call('PATCH', "/api/tasks/$taskId", ['description' => 'Проверить время визита у регистратуры'], $developer);
$fresh = call('POST', $visit, null, $developer);
check('После правки описания визита запрашивается новый список', $edited['status'] === 200
    && ($fresh['headers']['x-ai-cache'] ?? '') === 'MISS');
expectStatus('Чек-лист приёма недоступен без входа', 401, call('POST', $visit));

// ---------------------------------------------------------------------
// Тестировщик (Мария) не удаляет задачи: проверка прав в сквозном сценарии
expectStatus('тестировщик не может удалить задачу', 403, call('DELETE', "/api/tasks/$taskId", null, $tester));
// Уведомление получил руководитель, а не разработчик: чужие уведомления не видны
$ownNotes = rows(call('GET', '/api/notifications', null, $developer));
check('у Игоря нет уведомления о его собственном изменении', count(array_filter($ownNotes, fn($n) => str_contains($n['message'] ?? '', $mark))) === 0);
// Поиск без совпадений: не ошибка, а понятный пустой ответ
$none = call('GET', '/api/search?q=' . rawurlencode('нетакогослова' . $mark), null, $developer);
check('поиск без совпадений: код 200, пустой список и сообщение', $none['status'] === 200 && ($none['json']['results'] ?? null) === [] && isset($none['json']['message']));

// ---------------------------------------------------------------------
echo "\nИтого: $passed прошло, $failed не прошло\n";
passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/reset-db.php') . ' > ' . $devNull);   // убираем за собой
exit($failed === 0 ? 0 : 1);
