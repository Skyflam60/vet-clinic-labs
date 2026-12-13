<?php
// tests/api-tests.php — автоматические тесты API ветеринарной клиники: вход, права, кеш в Redis, очереди и воркер, журнал событий,
// полнотекстовый поиск в OpenSearch (разделы 16–19, ЛР №13), выгрузка журнала в ClickHouse и Grafana (разделы 20–24, ЛР №14).
//
// Запуск (сервер должен быть запущен: php -S localhost:8000 -t public):
//     php tests/api-tests.php
//     php tests/api-tests.php http://localhost:8000     # другой адрес сервера
//     php tests/api-tests.php --skip-search             # без OpenSearch (разделы 16–19 пропускаются)
//     php tests/api-tests.php --skip-analytics          # без ClickHouse и Grafana (разделы 20–24 пропускаются)
// Тесты сами запускают воркеры и очищают очереди. Свои воркеры на время тестов остановите: они заберут задачи раньше теста.
//
// Тест — это запрос и проверка ответа. Каждая проверка печатает PASS (прошла) или FAIL (не прошла) и пояснение.
// В начале база данных возвращается к исходному состоянию (bin/reset-db.php: заодно очищается кеш в Redis),
// поэтому тесты можно запускать сколько угодно раз. Тесты рассчитаны на небольшую базу (8 приёмов): после
// php bin/load-bigdata.php сначала выполните php bin/reset-db.php (тесты делают это сами в начале).
// Код завершения 0 — все проверки прошли, 1 — есть ошибки (удобно для автоматического запуска).

declare(strict_types=1);

$args = array_values(array_filter(array_slice($argv, 1), fn($a) => !str_starts_with($a, '--')));
$base = rtrim($args[0] ?? 'http://localhost:8000', '/');
$skipSearch = in_array('--skip-search', $argv, true);         // без OpenSearch: пропустить разделы 16–19
$skipAnalytics = in_array('--skip-analytics', $argv, true);   // без ClickHouse: пропустить разделы 20–24
$root = dirname(__DIR__);

// Подключаем код приложения: тесту нужны база данных и Redis (чтобы «состарить» токены и заглянуть в кеш)
define('BASE_PATH', $root);
define('APP_PATH', $root . '/app');
require APP_PATH . '/autoload.php';
require APP_PATH . '/helpers.php';

// ---------------------------------------------------------------------
// Инструменты теста (ГОТОВО)
// ---------------------------------------------------------------------

// Отправляет запрос. Возвращает ['status' => 200, 'headers' => [...], 'json' => [...], 'body' => '...'].
function call(string $method, string $path, ?array $body = null, ?string $token = null, ?string $rawBody = null, array $extraHeaders = []): array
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
        'method' => $method, 'header' => implode("\r\n", $headers), 'content' => $content ?? '',
        'ignore_errors' => true,                           // коды 4xx и 5xx — это тоже ответ, а не сбой
        'timeout' => 10,
    ]]);
    $text = @file_get_contents($base . $path, false, $context);
    if ($text === false) {
        fwrite(STDERR, "Не удалось подключиться к $base. Запущен ли сервер (php -S localhost:8000 -t public)?\n");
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

// Входит в систему и возвращает токен.
function login(string $email, string $password = '123456'): string
{
    $r = call('POST', '/api/auth/login', ['email' => $email, 'password' => $password]);
    return $r['json']['token'] ?? '';
}

$passed = 0;
$failed = 0;

// Одна проверка: $ok — условие, $name — что проверяем, $details — что получили (печатается при ошибке).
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

// Проверка кода ответа: expectStatus('POST /api/appointments без токена', 401, $response)
function expectStatus(string $name, int $expected, array $r): void
{
    check($name . ' → ' . $expected, $r['status'] === $expected, 'получен код ' . $r['status']);
}

function section(string $title): void
{
    echo "\n$title\n";
}

// Список записей из ответа. Если сервер ответил ошибкой (объект {"error": ...}), вернёт пустой массив,
// чтобы тест просто не прошёл, а не завершился аварийно.
function rows(array $r): array
{
    return is_array($r['json']) && array_is_list($r['json']) ? $r['json'] : [];
}

// Запускает воркер очереди $queue, который выполняет всё, что есть, и выходит. Паузы «отправки письма», «построения отчёта»
// и повторов сокращены до нуля, чтобы тесты шли быстро. Возвращает журнал воркера.
function runWorker(string $queue = 'default', array $env = []): string
{
    $process = startWorker($queue, ['--until-empty'], $env);
    return finishWorker($process);
}

// Запускает воркер в отдельном процессе и не ждёт его (для проверок остановки и падения)
function startWorker(string $queue, array $flags = [], array $env = []): array
{
    global $root;
    $command = [PHP_BINARY, $root . '/bin/worker.php', '--queue=' . $queue, ...$flags];
    $env = array_merge(getenv(), ['NOTIFY_SECONDS' => '0', 'REPORT_SECONDS' => '0', 'QUEUE_BACKOFF' => '0'], $env);
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
    return [$process, $pipes];
}

function finishWorker(array $worker): string
{
    [$process, $pipes] = $worker;
    $log = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);
    return $log;
}

// Ждёт, пока в журнале воркера (stdout) появится строка с $text, но не дольше $seconds секунд. Возвращает прочитанное.
function waitFor(array $worker, string $text, float $seconds = 5): string
{
    $out = '';
    stream_set_blocking($worker[1][1], false);
    $end = microtime(true) + $seconds;
    while (!str_contains($out, $text) && microtime(true) < $end) {
        $out .= (string) fread($worker[1][1], 8192);
        usleep(50_000);
    }
    stream_set_blocking($worker[1][1], true);
    return $out;
}

// Возвращаем исходные данные в базе (вывод скрипта не нужен: в Windows он уходит в NUL, в Linux и macOS — в /dev/null)
$devNull = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/reset-db.php') . ' > ' . $devNull);

$admin = login('admin@vet.example');                       // администратор
$registrar = login('registrar@vet.example');               // регистратор
$doctor = login('doctor@vet.example');                     // врач

// ---------------------------------------------------------------------
section('1. Вход в систему');
// ---------------------------------------------------------------------
$r = call('POST', '/api/auth/login', ['email' => 'admin@vet.example', 'password' => '123456']);
expectStatus('вход с верными данными', 200, $r);
check('в ответе есть токен из 64 символов', strlen($r['json']['token'] ?? '') === 64);
check('в ответе есть срок действия токена', isset($r['json']['expires_at']));
check('в ответе есть пользователь с ролью admin', ($r['json']['user']['role'] ?? '') === 'admin');
check('в ответе НЕТ хеша пароля', !str_contains($r['body'], 'password_hash') && !str_contains($r['body'], '$2y$'));

$wrongPassword = call('POST', '/api/auth/login', ['email' => 'admin@vet.example', 'password' => '000000']);
expectStatus('вход с неверным паролем', 401, $wrongPassword);
$unknownEmail = call('POST', '/api/auth/login', ['email' => 'nobody@vet.example', 'password' => '123456']);
expectStatus('вход с несуществующей почтой', 401, $unknownEmail);
check('сообщения для неверного пароля и несуществующей почты одинаковы',
    ($wrongPassword['json']['error'] ?? 'a') === ($unknownEmail['json']['error'] ?? 'b'));
$r = call('POST', '/api/auth/login', ['email' => '', 'password' => '']);
expectStatus('вход с пустыми полями', 422, $r);
check('ошибки 422 указывают поля email и password', isset($r['json']['errors']['email'], $r['json']['errors']['password']));
expectStatus('вход с телом «abc» (не JSON)', 400, call('POST', '/api/auth/login', null, null, 'abc'));
check('вход с почтой в другом регистре (ADMIN@vet.example)', strlen(login('ADMIN@vet.example')) === 64);

// ---------------------------------------------------------------------
section('2. Защита адресов API (401)');
// ---------------------------------------------------------------------
foreach (['/api/appointments', '/api/animals', '/api/owners', '/api/doctors', '/api/users', '/api/auth/me'] as $path) {
    expectStatus("GET $path без токена", 401, call('GET', $path));
}
expectStatus('POST /api/appointments без токена', 401, call('POST', '/api/appointments', ['animal_id' => 1, 'title' => 'Без входа', 'date' => '2026-12-01T10:00']));
expectStatus('GET /api/appointments с неверным токеном', 401, call('GET', '/api/appointments', null, str_repeat('a', 64)));
$r = call('GET', '/api/auth/me', null, $doctor);
expectStatus('GET /api/auth/me с токеном врача', 200, $r);
check('/api/auth/me возвращает вошедшего пользователя без хеша',
    ($r['json']['email'] ?? '') === 'doctor@vet.example' && !isset($r['json']['password_hash']));
expectStatus('несуществующий адрес с токеном', 404, call('GET', '/api/unknown', null, $admin));
$r = call('DELETE', '/api/appointments', null, $admin);
expectStatus('DELETE /api/appointments (нет такого маршрута)', 405, $r);
check('в ответе 405 есть заголовок Allow', isset($r['headers']['allow']));

// ---------------------------------------------------------------------
section('3. Роли и права (403)');
// ---------------------------------------------------------------------
$created = call('POST', '/api/appointments', ['animal_id' => 2, 'doctor_id' => 3, 'title' => 'Проверка прав', 'date' => '2026-12-01T09:00'], $registrar);
expectStatus('registrar записывает на приём', 201, $created);
$id = $created['json']['id'] ?? 0;
expectStatus('doctor отмечает приём проведённым', 200, call('PATCH', "/api/appointments/$id", ['status' => 'done'], $doctor));
expectStatus('registrar удаляет приём', 403, call('DELETE', "/api/appointments/$id", null, $registrar));
expectStatus('doctor удаляет приём', 403, call('DELETE', "/api/appointments/$id", null, $doctor));
expectStatus('doctor добавляет животное', 403, call('POST', '/api/animals', ['name' => 'Шарик', 'owner_id' => 1], $doctor));
expectStatus('registrar удаляет владельца', 403, call('DELETE', '/api/owners/5', null, $registrar));
expectStatus('registrar добавляет врача', 403, call('POST', '/api/doctors', ['name' => 'Новый врач'], $registrar));
expectStatus('registrar смотрит пользователей', 403, call('GET', '/api/users', null, $registrar));
expectStatus('doctor создаёт пользователя', 403, call('POST', '/api/users', ['name' => 'Хакер', 'email' => 'h@vet.example', 'password' => '123456', 'role' => 'admin'], $doctor));
$r = call('GET', '/api/users', null, $admin);
expectStatus('admin смотрит пользователей', 200, $r);
check('в списке пользователей НЕТ хешей паролей', count(rows($r)) === 3 && !str_contains($r['body'], 'password_hash'));
expectStatus('admin удаляет приём', 204, call('DELETE', "/api/appointments/$id", null, $admin));

// ---------------------------------------------------------------------
section('4. Приёмы: полный цикл (создание → поиск → изменение → удаление)');
// ---------------------------------------------------------------------
$r = call('POST', '/api/appointments', ['animal_id' => 5, 'doctor_id' => 2, 'title' => 'Удаление клеща', 'date' => '2026-12-05T14:30'], $registrar);
expectStatus('создание приёма', 201, $r);
check('в ответе есть Location', str_starts_with($r['headers']['location'] ?? '', '/api/appointments/'));
check('статус по умолчанию — scheduled', ($r['json']['status'] ?? '') === 'scheduled');
check('дата вернулась в формате API 2026-12-05T14:30', ($r['json']['date'] ?? '') === '2026-12-05T14:30');
check('сервер подставил имена животного, владельца и врача',
    ($r['json']['animal'] ?? '') === 'Барсик' && ($r['json']['owner'] ?? '') === 'Иванов И.И.' && ($r['json']['doctor'] ?? '') === 'Петров');
$id = $r['json']['id'] ?? 0;
check('номер приёма — число, а не строка', is_int($id));

$r = call('GET', '/api/appointments?q=' . rawurlencode('КЛЕЩ'), null, $doctor);   // русские буквы в адресе кодируются
check('поиск по части причины без учёта регистра находит приём', count(rows($r)) === 1 && (rows($r)[0]['id'] ?? 0) === $id);
$r = call('GET', '/api/appointments?q=' . rawurlencode("' OR 1=1 --"), null, $admin);
check('SQL-инъекция в поиске не срабатывает (ничего не найдено, запрос не сломан)', $r['status'] === 200 && rows($r) === [] && is_array($r['json']));
$r = call('GET', '/api/appointments?q=' . rawurlencode('%'), null, $admin);
check('знак % в поиске ищется как обычный символ', $r['status'] === 200 && rows($r) === [] && is_array($r['json']));
$r = call('GET', '/api/appointments?sort=-id', null, $admin);
check('sort=-id: новый приём первый', (rows($r)[0]['id'] ?? 0) === $id);
$r = call('GET', '/api/appointments?sort=date', null, $admin);
$dates = array_column(rows($r), 'date');
$sorted = $dates;
sort($sorted);
check('sort=date: по возрастанию даты', count($dates) === 9 && $dates === $sorted);
$r = call('GET', '/api/appointments?status=done', null, $admin);
check('фильтр status=done оставляет только проведённые', count(rows($r)) === 3 && count(array_filter(rows($r), fn($a) => $a['status'] !== 'done')) === 0);
$r = call('GET', '/api/appointments?animal_id=1', null, $admin);
check('фильтр animal_id=1 — приёмы Рекса', count(rows($r)) === 2);
expectStatus('фильтр animal_id=abc', 422, call('GET', '/api/appointments?animal_id=abc', null, $admin));

$r = call('PATCH', "/api/appointments/$id", ['status' => 'cancelled'], $doctor);
expectStatus('PATCH: отменить приём', 200, $r);
check('изменился только статус', ($r['json']['status'] ?? '') === 'cancelled' && ($r['json']['title'] ?? '') === 'Удаление клеща');
$r = call('PATCH', "/api/appointments/$id", ['doctor_id' => null], $admin);
check('PATCH: врача можно снять (null)', $r['status'] === 200 && array_key_exists('doctor_id', $r['json']) && $r['json']['doctor_id'] === null);

$r = call('POST', '/api/appointments', ['animal_id' => '1', 'doctor_id' => 99, 'title' => 'Да', 'date' => '', 'status' => 'x'], $admin);
expectStatus('создание с неверными данными', 422, $r);
check('в ответе 422 перечислены поля animal_id, doctor_id, title, date, status',
    isset($r['json']['errors']['animal_id'], $r['json']['errors']['doctor_id'], $r['json']['errors']['title'], $r['json']['errors']['date'], $r['json']['errors']['status']));
expectStatus('несуществующая дата 2026-02-30T10:00', 422, call('POST', '/api/appointments', ['animal_id' => 1, 'title' => 'Осмотр', 'date' => '2026-02-30T10:00'], $admin));
$r = call('POST', '/api/appointments', ['animal_id' => 2, 'doctor_id' => 1, 'title' => 'Осмотр', 'date' => '2026-11-01T10:00'], $admin);
expectStatus('врач занят в это время (UNIQUE из ЛР №8)', 409, $r);
check('конфликт времени привязан к полю date', isset($r['json']['errors']['date']));

expectStatus('удаление приёма', 204, call('DELETE', "/api/appointments/$id", null, $admin));
expectStatus('повторное удаление', 404, call('DELETE', "/api/appointments/$id", null, $admin));
expectStatus('GET удалённого приёма', 404, call('GET', "/api/appointments/$id", null, $admin));
expectStatus('PATCH несуществующего приёма', 404, call('PATCH', '/api/appointments/9999', ['status' => 'done'], $admin));

// ---------------------------------------------------------------------
section('5. Животные, владельцы, врачи');
// ---------------------------------------------------------------------
$r = call('GET', '/api/animals', null, $doctor);
check('в списке животных есть имя владельца (нужно клиенту из ЛР №5)', ($r['json'][0]['owner'] ?? '') === 'Иванов И.И.');
$r = call('GET', '/api/animals/2/appointments', null, $doctor);
check('история приёмов Мурки — 2 приёма', count(rows($r)) === 2);
$r = call('POST', '/api/animals', ['name' => 'Тузик', 'owner_id' => 5], $registrar);
expectStatus('registrar добавляет животное', 201, $r);
check('вид по умолчанию — other', ($r['json']['species'] ?? '') === 'other');
$animal = $r['json']['id'] ?? 0;
expectStatus('владельца с животными удалить нельзя', 409, call('DELETE', '/api/owners/5', null, $admin));
expectStatus('животное с приёмами удалить нельзя', 409, call('DELETE', '/api/animals/1', null, $admin));
expectStatus('admin удаляет животное без приёмов', 204, call('DELETE', "/api/animals/$animal", null, $admin));
expectStatus('admin удаляет владельца без животных', 204, call('DELETE', '/api/owners/5', null, $admin));
$r = call('POST', '/api/owners', ['name' => 'Морозова Е.Н.', 'phone' => '+79000000009', 'email' => ''], $registrar);
expectStatus('registrar добавляет владельца без почты', 201, $r);
check('пустая почта сохранена как null', array_key_exists('email', $r['json'] ?? []) && $r['json']['email'] === null);
expectStatus('владелец с тем же телефоном', 409, call('POST', '/api/owners', ['name' => 'Двойник', 'phone' => '+79000000009'], $admin));
$r = call('POST', '/api/doctors', ['name' => 'Кузнецов', 'specialty' => 'офтальмолог'], $admin);
expectStatus('admin добавляет врача', 201, $r);
expectStatus('admin удаляет врача Петрова', 204, call('DELETE', '/api/doctors/2', null, $admin));
$r = call('GET', '/api/appointments/2', null, $admin);
check('приём Петрова остался без врача (ON DELETE SET NULL)', $r['status'] === 200 && array_key_exists('doctor_id', $r['json']) && $r['json']['doctor_id'] === null);

// ---------------------------------------------------------------------
section('6. Пользователи, завершение сессии и срок действия токена');
// ---------------------------------------------------------------------
$r = call('POST', '/api/users', ['name' => 'Новый Регистратор', 'email' => 'new@vet.example', 'password' => 'secret1', 'role' => 'registrar'], $admin);
expectStatus('admin создаёт пользователя', 201, $r);
check('в ответе нет пароля и хеша', !isset($r['json']['password']) && !isset($r['json']['password_hash']));
expectStatus('пользователь с повторной почтой', 409, call('POST', '/api/users', ['name' => 'Двойник', 'email' => 'NEW@vet.example', 'password' => 'secret1', 'role' => 'doctor'], $admin));
expectStatus('пользователь со слабым паролем', 422, call('POST', '/api/users', ['name' => 'Слабый', 'email' => 'weak@vet.example', 'password' => '123', 'role' => 'doctor'], $admin));
expectStatus('пользователь с неизвестной ролью', 422, call('POST', '/api/users', ['name' => 'Директор', 'email' => 'boss@vet.example', 'password' => 'secret1', 'role' => 'boss'], $admin));
check('новый пользователь входит со своим паролем', strlen(login('new@vet.example', 'secret1')) === 64);

$token = login('doctor@vet.example');
expectStatus('токен работает до выхода', 200, call('GET', '/api/appointments', null, $token));
expectStatus('POST /api/auth/logout', 204, call('POST', '/api/auth/logout', null, $token));
expectStatus('после выхода токен не работает', 401, call('GET', '/api/appointments', null, $token));

$token = login('doctor@vet.example');
// «Состарим» все токены прямо в базе: срок вышел час назад (тест подключается к той же базе, что и сервер)
try {
    $pdo = App\Core\Database::connection();
    $pdo->exec("UPDATE auth_tokens SET expires_at = now() - interval '1 hour'");
    $hashes = $pdo->query('SELECT password_hash FROM users')->fetchAll(PDO::FETCH_COLUMN);
    check('в таблице users только хеши паролей, открытого пароля нет',
        count($hashes) === 4 && count(array_filter($hashes, fn($h) => str_starts_with($h, '$2y$'))) === 4);
    $stmt = $pdo->prepare('SELECT count(*) FROM auth_tokens WHERE token_hash = :value');
    $stmt->execute(['value' => $token]);
    $plain = (int) $stmt->fetchColumn();
    $stmt->execute(['value' => hash('sha256', $token)]);
    check('в таблице auth_tokens лежит хеш токена (SHA-256), а не сам токен', $plain === 0 && (int) $stmt->fetchColumn() === 1);
} catch (Throwable $e) {
    check('подключение к базе данных из теста', false, $e->getMessage());
}
expectStatus('токен с истёкшим сроком', 401, call('GET', '/api/appointments', null, $token));

// ---------------------------------------------------------------------
section('7. Кеширование в Redis');
// ---------------------------------------------------------------------
$redis = App\Core\Cache::redis();                          // то же соединение, что у приложения (ключи с префиксом vetclinic:)
if ($redis === null) {
    check('Redis доступен тесту (php bin/redis-check.php)', false, 'не удалось подключиться к Redis');
} else {
    passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/reset-db.php') . ' > ' . $devNull);   // разделы 1–6 меняли данные
    $admin = login('admin@vet.example');                   // раздел 6 «состарил» токены
    $registrar = login('registrar@vet.example');
    $doctor = login('doctor@vet.example');
    $hit = fn(array $r): string => $r['headers']['x-cache'] ?? '-';   // значение заголовка X-Cache: HIT, MISS или BYPASS

    // --- справочник врачей
    $a = call('GET', '/api/doctors', null, $registrar);
    $b = call('GET', '/api/doctors', null, $registrar);
    check('врачи: первый запрос — MISS, второй — HIT', $hit($a) === 'MISS' && $hit($b) === 'HIT', 'получено ' . $hit($a) . ', ' . $hit($b));
    check('врачи: данные из кеша совпадают с данными из базы', $a['json'] === $b['json'] && count(rows($a)) === 3);
    $ttl = $redis->ttl('doctors:all');
    check('у ключа doctors:all время жизни от 1 до 300 с', $ttl > 0 && $ttl <= 300, "ttl = $ttl");
    expectStatus('кеш не отменяет проверку входа: без токена', 401, call('GET', '/api/doctors'));

    // --- справочник животных и инвалидация при добавлении
    $a = call('GET', '/api/animals', null, $registrar);
    $b = call('GET', '/api/animals', null, $registrar);
    check('животные: MISS, затем HIT', $hit($a) === 'MISS' && $hit($b) === 'HIT', 'получено ' . $hit($a) . ', ' . $hit($b));
    call('POST', '/api/animals', ['name' => 'Тузик', 'owner_id' => 5, 'species' => 'dog'], $registrar);
    $c = call('GET', '/api/animals', null, $registrar);
    check('после POST животного справочник пересоздан (MISS) и содержит Тузика',
        $hit($c) === 'MISS' && in_array('Тузик', array_column(rows($c), 'name'), true));

    // --- карточка приёма и инвалидация при изменении
    $a = call('GET', '/api/appointments/1', null, $doctor);
    $b = call('GET', '/api/appointments/1', null, $doctor);
    check('карточка приёма: MISS, затем HIT', $hit($a) === 'MISS' && $hit($b) === 'HIT', 'получено ' . $hit($a) . ', ' . $hit($b));
    check('в Redis лежит JSON карточки (ключ vetclinic:appointments:item:r0:1)',
        json_decode((string) $redis->get('appointments:item:r0:1'), true) === $a['json']);
    call('PATCH', '/api/appointments/1', ['title' => 'Плановый осмотр и прививка'], $registrar);
    $c = call('GET', '/api/appointments/1', null, $doctor);
    check('после PATCH карточка пересоздана (MISS) и содержит новую причину',
        $hit($c) === 'MISS' && ($c['json']['title'] ?? '') === 'Плановый осмотр и прививка', 'получено ' . $hit($c) . ', ' . ($c['json']['title'] ?? ''));

    // --- список приёмов: ключ из всех параметров, X-Total-Count, версия
    $a = call('GET', '/api/appointments?sort=-id', null, $admin);
    $b = call('GET', '/api/appointments?sort=-id', null, $admin);
    check('список: MISS, затем HIT', $hit($a) === 'MISS' && $hit($b) === 'HIT', 'получено ' . $hit($a) . ', ' . $hit($b));
    check('X-Total-Count одинаков при MISS и HIT и равен 8', ($a['headers']['x-total-count'] ?? '') === '8' && ($b['headers']['x-total-count'] ?? '') === '8');
    $r1 = call('GET', '/api/appointments?status=done', null, $admin);
    $r2 = call('GET', '/api/appointments?status=cancelled', null, $admin);
    check('разные параметры — разные ключи (оба MISS, данные разные)',
        $hit($r1) === 'MISS' && $hit($r2) === 'MISS' && count(rows($r1)) === 3 && count(rows($r2)) === 2);
    $r3 = call('GET', '/api/appointments?status=done&limit=1', null, $admin);
    check('limit входит в ключ: ?status=done&limit=1 — MISS и одна строка', $hit($r3) === 'MISS' && count(rows($r3)) === 1);
    $version = (int) $redis->get('appointments:version');
    $created = call('POST', '/api/appointments', ['animal_id' => 3, 'doctor_id' => 2, 'title' => 'Проверка кеша', 'date' => '2026-12-10T12:00'], $registrar);
    $newId = $created['json']['id'] ?? 0;
    $list = call('GET', '/api/appointments?sort=-id', null, $admin);
    check('после POST версия списков выросла, список — MISS, новый приём первый',
        (int) $redis->get('appointments:version') === $version + 1 && $hit($list) === 'MISS' && (rows($list)[0]['id'] ?? 0) === $newId);

    // --- отчёт по врачам
    $a = call('GET', '/api/reports/doctors', null, $admin);
    $b = call('GET', '/api/reports/doctors', null, $doctor);
    check('отчёт: MISS, затем HIT', $hit($a) === 'MISS' && $hit($b) === 'HIT', 'получено ' . $hit($a) . ', ' . $hit($b));
    expectStatus('кеш не отменяет проверку роли: регистратору отчёт недоступен', 403, call('GET', '/api/reports/doctors', null, $registrar));
    $before = array_sum(array_column(rows($a), 'total'));
    call('PATCH', "/api/appointments/$newId", ['status' => 'done'], $doctor);
    expectStatus('DELETE приёма', 204, call('DELETE', "/api/appointments/$newId", null, $admin));
    $report = call('GET', '/api/reports/doctors', null, $admin);
    check('после DELETE отчёт пересчитан (MISS): приёмов на один меньше',
        $hit($report) === 'MISS' && array_sum(array_column(rows($report), 'total')) === $before - 1);
    expectStatus('после DELETE карточка не «залипла»: GET — 404', 404, call('GET', "/api/appointments/$newId", null, $admin));
    check('отсутствующий приём (404) не кладётся в кеш', $redis->exists('appointments:item:r0:' . $newId) === 0);

    // --- переименование врача: имя есть в справочнике, отчёте, карточках и списках приёмов
    call('GET', '/api/appointments/2', null, $admin);
    call('GET', '/api/appointments?doctor_id=2', null, $admin);
    call('PATCH', '/api/doctors/2', ['name' => 'Петров А.В.'], $admin);
    $card = call('GET', '/api/appointments/2', null, $admin);
    $list = call('GET', '/api/appointments?doctor_id=2', null, $admin);
    $docs = call('GET', '/api/doctors', null, $admin);
    $report = call('GET', '/api/reports/doctors', null, $admin);
    check('после переименования врача карточка, список, справочник и отчёт пересозданы (все MISS)',
        [$hit($card), $hit($list), $hit($docs), $hit($report)] === ['MISS', 'MISS', 'MISS', 'MISS']);
    check('везде новое имя врача «Петров А.В.»',
        ($card['json']['doctor'] ?? '') === 'Петров А.В.' && (rows($list)[0]['doctor'] ?? '') === 'Петров А.В.'
        && in_array('Петров А.В.', array_column(rows($docs), 'name'), true) && in_array('Петров А.В.', array_column(rows($report), 'name'), true));
    check('в Redis выросла версия справочников refs:version', (int) $redis->get('refs:version') >= 1);

    // --- переименование владельца
    call('GET', '/api/animals', null, $admin);
    call('PATCH', '/api/owners/1', ['name' => 'Иванов Иван Иванович'], $admin);
    $animals = call('GET', '/api/animals', null, $admin);
    $card = call('GET', '/api/appointments/1', null, $admin);
    check('после переименования владельца справочник животных и карточка приёма показывают новое имя',
        $hit($animals) === 'MISS' && (rows($animals)[0]['owner'] ?? '') === 'Иванов Иван Иванович' && ($card['json']['owner'] ?? '') === 'Иванов Иван Иванович');

    // --- обход кеша и срок жизни
    $bypass = call('GET', '/api/doctors', null, $admin, null, ['X-Cache-Mode: off']);
    check('заголовок X-Cache-Mode: off обходит кеш (BYPASS)', $hit($bypass) === 'BYPASS', 'получено ' . $hit($bypass));
    call('GET', '/api/doctors', null, $admin);
    $redis->expire('doctors:all', 1);                      // «состарим» ключ: через секунду Redis его удалит
    sleep(2);
    $after = call('GET', '/api/doctors', null, $admin);
    check('по истечении времени жизни ключ удалён, следующий запрос — MISS', $hit($after) === 'MISS', 'получено ' . $hit($after));

    // --- все ключи приложения с префиксом
    $keys = $redis->keys('*');                             // KEYS с префиксом: phpredis добавляет vetclinic: сам
    check('все ключи приложения начинаются с префикса vetclinic:', $keys !== [] && count(array_filter($keys, fn($k) => !str_starts_with($k, 'vetclinic:'))) === 0);
}

// ---------------------------------------------------------------------
section('8. Очередь: письмо владельцу о приёме');
// ---------------------------------------------------------------------
use App\Core\Queue;
use App\Core\Database;

passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/reset-db.php') . ' > ' . $devNull);   // разделы 1–7 меняли данные и ставили письма
$admin = login('admin@vet.example');
$registrar = login('registrar@vet.example');
$doctor = login('doctor@vet.example');
$notes = fn(?int $appointment = null): array => rows(call('GET', '/api/notifications' . ($appointment ? "?appointment_id=$appointment" : ''), null, $registrar));
// Задачи очереди default одного типа. С ЛР №13 каждое изменение приёма ставит ещё и search_index, поэтому письма считаем по типу.
$jobsOf = fn(string $type): array => array_values(array_filter(array_map(fn($raw) => json_decode((string) $raw, true) ?? [],
    Queue::redis()->lRange('queue:default', 0, -1)), fn(array $job): bool => ($job['type'] ?? '') === $type));
$queued = fn(string $type): int => count($jobsOf($type));

$started = microtime(true);
$r = call('PATCH', '/api/appointments/1', ['status' => 'cancelled'], $registrar);   // регистратор отменяет приём Рекса (владелец Иванов)
$ms = (microtime(true) - $started) * 1000;
expectStatus('PATCH: отмена приёма', 200, $r);
check('ответ пришёл быстро (меньше 1 с), хотя «отправка письма» занимает 2 с', $ms < 1000, round($ms) . ' мс');
check('в ответе есть заголовок X-Job-Id (16 символов)', strlen($r['headers']['x-job-id'] ?? '') === 16, 'получено «' . ($r['headers']['x-job-id'] ?? '') . '»');
check('письмо лежит в очереди default (рядом — search_index для поиска), очередь отчётов пуста',
    $queued('notification') === 1 && $queued('search_index') === 1 && Queue::stats('reports')['waiting'] === 0, json_encode(Queue::stats()));
$job = $jobsOf('notification')[0] ?? [];
$raw = json_encode($job, JSON_UNESCAPED_UNICODE);
check('в задаче тип, событие, почта и снимок данных письма (не вся запись из базы)',
    ($job['type'] ?? '') === 'notification' && ($job['attempts'] ?? -1) === 0
    && array_keys($job['payload'] ?? []) === ['appointment_id', 'event', 'email', 'owner', 'animal', 'title', 'date', 'doctor']
    && $job['payload']['event'] === 'cancelled' && $job['payload']['email'] === 'ivanov@example.org', (string) $raw);
check('письма ещё нет: его «отправит» воркер', count($notes()) === 0);

$log = runWorker();
$s = Queue::stats();
check('воркер выполнил задачу: очередь, «в работе», повторы и «мёртвые» пусты', $s === ['waiting' => 0, 'processing' => 0, 'delayed' => 0, 'dead' => 0], json_encode($s));
check('в журнале воркера «начал» и «готово»', str_contains($log, 'notification: начал (попытка 1)') && str_contains($log, 'notification: готово за'));
$list = $notes();
check('письмо записано: Иванову, тема «Приём отменён», в тексте причина и кличка',
    count($list) === 1 && $list[0]['recipient'] === 'ivanov@example.org' && $list[0]['subject'] === 'Приём отменён'
    && str_contains($list[0]['message'], '«Плановый осмотр»') && str_contains($list[0]['message'], 'Рекс')
    && $list[0]['job_id'] === ($job['id'] ?? ''), json_encode($list, JSON_UNESCAPED_UNICODE));

$r = call('POST', '/api/appointments', ['animal_id' => 2, 'doctor_id' => 3, 'title' => 'Осмотр после прививки', 'date' => '2026-12-01T09:00'], $registrar);
expectStatus('POST: новая запись', 201, $r);
check('новая запись тоже ставит письмо (X-Job-Id)', strlen($r['headers']['x-job-id'] ?? '') === 16);
$newId = $r['json']['id'] ?? 0;
call('PATCH', "/api/appointments/$newId", ['date' => '2026-12-02T09:00'], $registrar);
call('PATCH', "/api/appointments/$newId", ['status' => 'done'], $doctor);
check('перенос и проведение — ещё два письма (в очереди 3 письма)', $queued('notification') === 3);
runWorker();
check('письма Петровой по порядку: запись, перенос, приём проведён',
    array_column(array_reverse($notes($newId)), 'subject') === ['Вы записаны на приём', 'Приём перенесён', 'Приём проведён'],
    json_encode(array_column($notes($newId), 'subject'), JSON_UNESCAPED_UNICODE));
check('в письме о переносе новое время', str_contains($notes($newId)[1]['message'] ?? '', '02.12.2026 в 09:00'));

$r = call('PATCH', '/api/appointments/4', ['title' => 'Осмотр уха и чистка'], $registrar);
check('правка причины обращения без переноса и смены статуса письма не ставит', !isset($r['headers']['x-job-id']) && $queued('notification') === 0);
$r = call('PATCH', '/api/appointments/3', ['status' => 'scheduled', 'date' => '2026-12-03T10:00'], $registrar);
check('владельцу без почты (Сидоров) письмо не ставится', $r['status'] === 200 && !isset($r['headers']['x-job-id']) && $queued('notification') === 0);

$r = call('PATCH', '/api/appointments/4', ['status' => 'cancelled'], $registrar, null, ['X-Queue-Mode: sync']);
check('режим sync: письмо отправлено прямо в запросе (X-Job-Id: sync, ответ дольше)', ($r['headers']['x-job-id'] ?? '') === 'sync');
check('режим sync: письма в очереди нет, а письмо уже в журнале', $queued('notification') === 0 && count($notes(4)) === 1);
expectStatus('GET /api/notifications без токена', 401, call('GET', '/api/notifications'));
expectStatus('врач смотрит журнал писем', 403, call('GET', '/api/notifications', null, $doctor));

// ---------------------------------------------------------------------
section('9. Воркер: ошибки, повторы, восстановление после сбоя, остановка');
// ---------------------------------------------------------------------
Queue::flush();
Queue::push('no_such_type', ['x' => 1]);
$log = runWorker();
$s = Queue::stats();
check('неудачная задача после всех попыток ушла в «мёртвую» очередь', $s === ['waiting' => 0, 'processing' => 0, 'delayed' => 0, 'dead' => 1], json_encode($s));
$dead = Queue::dead()[0] ?? [];
check('в «мёртвой» задаче число попыток (3) и текст ошибки', ($dead['attempts'] ?? 0) === 3 && str_contains($dead['error'] ?? '', 'Неизвестный тип'), json_encode($dead, JSON_UNESCAPED_UNICODE));
check('воркер не остановился из-за ошибки и записал два повтора', substr_count($log, 'повтор позже') === 2 && str_contains($log, 'воркер остановлен'));

Queue::flush();
Queue::push('demo', ['seconds' => 0, 'succeed_on' => 3]);
$log = runWorker();
$s = Queue::stats();
check('нестабильная задача выполнилась с третьей попытки', substr_count($log, 'готово за') === 1 && $s['dead'] === 0 && $s['delayed'] === 0, json_encode($s));

Queue::flush();
Queue::push('demo', ['seconds' => 1]);
$time = microtime(true);
Queue::push('demo', ['seconds' => 0, 'fail' => true]);
$log = runWorker('default', ['QUEUE_BACKOFF' => '1']);
check('паузы перед повторами растут: 1 с, затем 2 с', preg_match_all('/ОШИБКА/u', $log) === 3 && microtime(true) - $time >= 3, round(microtime(true) - $time, 1) . ' с');

Queue::flush();
Queue::push('demo', ['seconds' => 0]);
Queue::reserve('default', 1);                              // «воркер взял задачу и умер»
check('задача, взятая упавшим воркером, лежит в «в работе»', Queue::stats()['processing'] === 1);
$log = runWorker('default', ['QUEUE_STUCK_AFTER' => '0']);   // в тесте не ждём срока: других воркеров нет
check('новый воркер вернул её в очередь и выполнил', str_contains($log, 'возвращено в очередь') && str_contains($log, 'готово за') && Queue::stats()['processing'] === 0);

Queue::flush();
Queue::push('demo', ['seconds' => 30]);
$worker = startWorker('default');
waitFor($worker, 'demo: начал');
proc_terminate($worker[0], 9);                             // kill -9 посреди задачи
finishWorker($worker);
check('kill -9 посреди задачи: задача осталась в «в работе», а не пропала', Queue::stats()['processing'] === 1, json_encode(Queue::stats()));
Queue::redis()->lSet('queue:default:processing', 0, str_replace('"seconds":30', '"seconds":0', Queue::redis()->lIndex('queue:default:processing', 0)));
$log = runWorker('default', ['QUEUE_STUCK_AFTER' => '2']);
check('перезапущенный воркер не забирает только что взятую задачу (срок 2 с ещё не прошёл)', !str_contains($log, 'возвращено') && Queue::stats()['processing'] === 1);
sleep(2);
$log = runWorker('default', ['QUEUE_STUCK_AFTER' => '2']);
check('после перезапуска воркера задача выполнена', str_contains($log, 'возвращено в очередь задач, застрявших после сбоя: 1') && Queue::stats() === ['waiting' => 0, 'processing' => 0, 'delayed' => 0, 'dead' => 0]);

if (function_exists('pcntl_signal')) {
    Queue::flush();
    Queue::push('demo', ['seconds' => 2]);
    $worker = startWorker('default');
    $out = waitFor($worker, 'demo: начал');
    proc_terminate($worker[0], 2);                         // Ctrl+C (SIGINT) посреди задачи
    $log = $out . finishWorker($worker);
    check('Ctrl+C посреди задачи: воркер доделал её и вышел', str_contains($log, 'получен сигнал остановки') && str_contains($log, 'demo: готово за 2')
        && str_contains($log, 'выполнено задач: 1') && Queue::stats()['processing'] === 0, $log);
}

putenv('NOTIFY_SECONDS=0');
$payload = ['appointment_id' => 2, 'event' => 'done', 'email' => 'petrova@example.org', 'owner' => 'Петрова А.А.', 'animal' => 'Мурка', 'title' => 'Вакцинация кошки', 'date' => '2026-11-02T10:00', 'doctor' => 'Петров'];
(new App\Jobs\NotificationJob())->handle($payload, 'testjob00000001', 1);
(new App\Jobs\NotificationJob())->handle($payload, 'testjob00000001', 2);   // та же задача ещё раз (после сбоя до ack)
$count = (int) Database::connection()->query("SELECT COUNT(*) FROM notifications WHERE job_id = 'testjob00000001'")->fetchColumn();
check('идемпотентность: повторное выполнение не создаёт второго письма', $count === 1, "писем: $count");
call('DELETE', '/api/appointments/2', null, $admin);
(new App\Jobs\NotificationJob())->handle(['event' => 'cancelled'] + $payload, 'testjob00000002', 1);
$row = Database::connection()->query("SELECT appointment_id FROM notifications WHERE job_id = 'testjob00000002'")->fetch();
check('приём удалён до отправки: письмо всё равно уходит (без ссылки на приём)', $row !== false && $row['appointment_id'] === null);

// ---------------------------------------------------------------------
section('10. Отчёт по приёмам в фоне: POST → 202 → воркер → CSV-файл');
// ---------------------------------------------------------------------
passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/reset-db.php') . ' > ' . $devNull);
$admin = login('admin@vet.example');
$registrar = login('registrar@vet.example');
$doctor = login('doctor@vet.example');
$pdo = Database::connection();

$started = microtime(true);
$r = call('POST', '/api/reports', [], $admin);
$ms = (microtime(true) - $started) * 1000;
expectStatus('POST /api/reports', 202, $r);
check('ответ сразу (меньше 1 с), хотя отчёт строится дольше', $ms < 1000, round($ms) . ' мс');
check('в ответе Location и X-Job-Id', ($r['headers']['location'] ?? '') === '/api/reports/' . ($r['json']['id'] ?? '?') && strlen($r['headers']['x-job-id'] ?? '') === 16);
check('статус новой заявки — queued', ($r['json']['status'] ?? '') === 'queued');
check('задача лежит в очереди reports (в default — нет)', Queue::stats('reports')['waiting'] === 1 && $queued('report') === 0);   // в default может ждать events_export (ЛР №14)
$reportId = $r['json']['id'] ?? 0;
check('до воркера заявка queued, скачать нельзя (409)', (call('GET', "/api/reports/$reportId", null, $admin)['json']['status'] ?? '') === 'queued'
    && call('GET', "/api/reports/$reportId/download", null, $admin)['status'] === 409);

$log = runWorker('reports');
$r = call('GET', "/api/reports/$reportId", null, $admin);
$total = (int) $pdo->query('SELECT COUNT(*) FROM appointments')->fetchColumn();
$revenue = (float) $pdo->query("SELECT COALESCE(SUM(s.quantity * s.price), 0) FROM appointment_services s JOIN appointments a ON a.id = s.appointment_id WHERE a.status = 'done'")->fetchColumn();
check('после воркера done: строк столько, сколько приёмов, выручка как в базе',
    ($r['json']['status'] ?? '') === 'done' && ($r['json']['rows_count'] ?? -1) === $total && abs((float) ($r['json']['total_revenue'] ?? -1) - $revenue) < 0.01,
    json_encode($r['json'], JSON_UNESCAPED_UNICODE));
$file = call('GET', "/api/reports/$reportId/download", null, $admin);
expectStatus('скачивание готового отчёта', 200, $file);
$lines = array_values(array_filter(explode("\n", trim($file['body']))));
check('CSV: метка UTF-8, заголовок на русском, по строке на приём', str_starts_with($file['body'], "\xEF\xBB\xBF")
    && str_contains($lines[0], 'Номер;Дата;Статус') && count($lines) === $total + 1);
check('в строке приёма услуги и сумма', str_contains($file['body'], '"Обработка раны ×2, Первичный осмотр";3000,00'));

$r = call('POST', '/api/reports', ['date_from' => '2026-11-02', 'date_to' => '2026-11-05', 'status' => 'done'], $doctor);
$doctorReport = $r['json']['id'] ?? 0;
runWorker('reports');
check('отчёт с периодом и статусом: только проведённые 2–5 ноября (2 приёма)', (call('GET', "/api/reports/$doctorReport", null, $doctor)['json']['rows_count'] ?? -1) === 2);
expectStatus('отчёт с неверной датой', 422, call('POST', '/api/reports', ['date_from' => '2026-02-30'], $admin));
expectStatus('отчёт с концом периода раньше начала', 422, call('POST', '/api/reports', ['date_from' => '2026-12-01', 'date_to' => '2026-11-01'], $admin));
expectStatus('регистратор заказывает отчёт', 403, call('POST', '/api/reports', [], $registrar));
call('POST', '/api/users', ['name' => 'Петров (врач)', 'email' => 'petrov@vet.example', 'password' => 'secret1', 'role' => 'doctor'], $admin);
$doctor2 = login('petrov@vet.example', 'secret1');
expectStatus('врач смотрит чужую заявку', 403, call('GET', "/api/reports/$doctorReport", null, $doctor2));
expectStatus('администратор смотрит заявку врача', 200, call('GET', "/api/reports/$doctorReport", null, $admin));
expectStatus('несуществующая заявка', 404, call('GET', '/api/reports/9999', null, $admin));
expectStatus('POST /api/reports без токена', 401, call('POST', '/api/reports', []));

Queue::flush();
$pdo->exec("INSERT INTO report_requests (id, user_id) VALUES (500, 1)");
Queue::push('report', ['report_id' => 500], 'reports');
$pdo->exec("UPDATE report_requests SET date_from = '2026-01-01', date_to = '2026-12-31' WHERE id = 500");
$pdo->exec("ALTER TABLE report_requests ADD CONSTRAINT test_no_done CHECK (status <> 'done') NOT VALID");   // «сбой»: записать результат нельзя
runWorker('reports');
$failedReport = call('GET', '/api/reports/500', null, $admin)['json'] ?? [];
check('отчёт, который не удалось построить за 3 попытки: заявка failed с текстом ошибки, задача в «мёртвой» очереди',
    ($failedReport['status'] ?? '') === 'failed' && ($failedReport['error'] ?? '') !== '' && Queue::stats('reports')['dead'] === 1, json_encode($failedReport, JSON_UNESCAPED_UNICODE));
$pdo->exec('ALTER TABLE report_requests DROP CONSTRAINT test_no_done');

// ---------------------------------------------------------------------
section('11. Свои проверки: отдельные очереди, несколько воркеров, состояние очередей');
// ---------------------------------------------------------------------
Queue::flush();
call('POST', '/api/reports', [], $admin);
call('POST', '/api/reports', [], $admin);
call('PATCH', '/api/appointments/4', ['status' => 'done'], $doctor);
$time = microtime(true);
runWorker('default', ['NOTIFY_SECONDS' => '1']);
check('письмо не ждёт отчёты: воркер default выполнил его, отчёты остались в своей очереди',
    Queue::stats()['waiting'] === 0 && Queue::stats('reports')['waiting'] === 2 && microtime(true) - $time < 3, round(microtime(true) - $time, 1) . ' с');

$stats = call('GET', '/api/queue/stats', null, $admin);
expectStatus('GET /api/queue/stats (администратор)', 200, $stats);
check('в состоянии очередей видно 2 отчёта в ожидании и возраст самой старой задачи',
    ($stats['json']['reports']['waiting'] ?? -1) === 2 && is_int($stats['json']['reports']['oldest_wait_seconds'] ?? null)
    && array_key_exists('oldest_wait_seconds', $stats['json']['default'] ?? []) && $stats['json']['default']['oldest_wait_seconds'] === null, json_encode($stats['json']));
expectStatus('регистратор смотрит состояние очередей', 403, call('GET', '/api/queue/stats', null, $registrar));

Queue::flush();
for ($i = 0; $i < 6; $i++) {
    Queue::push('demo', ['seconds' => 1]);
}
$time = microtime(true);
$w1 = startWorker('default', ['--until-empty']);
waitFor($w1, 'demo: начал');                               // первый уже выполняет задачу, когда запускается второй
$w2 = startWorker('default', ['--until-empty']);
$log = finishWorker($w1) . finishWorker($w2);
$elapsed = microtime(true) - $time;
preg_match_all('/#(\w+) demo: готово/u', $log, $m);
check('два воркера: 6 задач по 1 с выполнены каждая ровно один раз', count($m[1]) === 6 && count(array_unique($m[1])) === 6, count($m[1]) . ' выполнено');
check('два воркера вдвое быстрее одного: меньше 5 с вместо 6', $elapsed < 5, round($elapsed, 1) . ' с');
Queue::flush();

// ---------------------------------------------------------------------
section('12. Журнал событий: запись');
// ---------------------------------------------------------------------
passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/reset-db.php') . ' > ' . $devNull);
$db = Database::connection();
$countEvents = fn(string $type): int => (int) $db->query('SELECT COUNT(*) FROM events WHERE type = ' . $db->quote($type))->fetchColumn();
$lastEvent = fn(string $type): array => $db->query('SELECT *, details::text AS details_text FROM events WHERE type = ' . $db->quote($type) . ' ORDER BY id DESC LIMIT 1')->fetch() ?: [];
$userId = fn(string $email): int => (int) $db->query('SELECT id FROM users WHERE email = ' . $db->quote($email))->fetchColumn();
$totalEvents = fn(): int => (int) $db->query('SELECT COUNT(*) FROM events')->fetchColumn();

$secret = 'Секрет-для-проверки-журнала-777';
$r = call('POST', '/api/auth/login', ['email' => 'registrar@vet.example', 'password' => $secret]);
expectStatus('вход с неверным паролем', 401, $r);
$e = $lastEvent('login_failed');
check('неудачный вход записан: участник известен, причина wrong_password, категория auth',
    (int) ($e['user_id'] ?? 0) === $userId('registrar@vet.example') && str_contains($e['details_text'] ?? '', 'wrong_password') && ($e['category'] ?? '') === 'auth');
check('пароля нет нигде в записи события', $e !== [] && !str_contains(json_encode($e, JSON_UNESCAPED_UNICODE), $secret));
check('номер запроса в событии совпадает с заголовком X-Request-Id', ($e['request_id'] ?? '') !== '' && $e['request_id'] === ($r['headers']['x-request-id'] ?? 'нет'));
call('POST', '/api/auth/login', ['email' => 'nobody@vet.example', 'password' => $secret]);
$e = $lastEvent('login_failed');
check('вход с неизвестной почтой: участник пустой, причина unknown_email', $e['user_id'] === null && str_contains($e['details_text'], 'unknown_email'));
$before = $countEvents('login_failed');
expectStatus('вход без пароля', 422, call('POST', '/api/auth/login', ['email' => 'admin@vet.example']));
check('ошибка проверки данных (422) — не событие', $countEvents('login_failed') === $before);

$r = call('POST', '/api/auth/login', ['email' => 'registrar@vet.example', 'password' => '123456']);
$registrar = $r['json']['token'] ?? '';
$e = $lastEvent('login');
check('вход записан: участник, почта и роль, токена в событии нет',
    (int) $e['user_id'] === $userId('registrar@vet.example') && str_contains($e['details_text'], '"role": "registrar"') && !str_contains(json_encode($e), $registrar));
$admin = login('admin@vet.example');
$doctor = login('doctor@vet.example');

$r = call('POST', '/api/appointments', ['animal_id' => 1, 'doctor_id' => 2, 'title' => 'Прививка от бешенства', 'date' => '2026-12-05T11:00'], $registrar);
$newId = $r['json']['id'] ?? 0;
$e = $lastEvent('appointment_created');
check('запись на приём: событие с номером приёма, автором и данными записи',
    (int) $e['entity_id'] === $newId && $e['entity_type'] === 'appointment' && (int) $e['user_id'] === $userId('registrar@vet.example')
    && str_contains($e['details_text'], 'Прививка от бешенства') && $e['request_id'] === ($r['headers']['x-request-id'] ?? ''));
call('PATCH', "/api/appointments/$newId", ['status' => 'done'], $doctor);
$e = $lastEvent('appointment_updated');
$d = json_decode($e['details_text'], true);
check('врач провёл приём: changed = [status], status = [scheduled, done], автор — врач',
    $d['changed'] === ['status'] && $d['status'] === ['scheduled', 'done'] && (int) $e['user_id'] === $userId('doctor@vet.example'), $e['details_text']);
call('PATCH', '/api/appointments/4', ['date' => '2026-12-06T12:30'], $registrar);
$d = json_decode($lastEvent('appointment_updated')['details_text'], true);
check('перенос: changed = [date], в details старое и новое время', $d['changed'] === ['date'] && ($d['date'][1] ?? '') === '2026-12-06T12:30', json_encode($d));
$before = $totalEvents();
expectStatus('запись с пустой причиной', 422, call('POST', '/api/appointments', ['animal_id' => 1, 'title' => '', 'date' => '2026-12-05T11:00'], $registrar));
expectStatus('запись на занятое время врача', 409, call('POST', '/api/appointments', ['animal_id' => 2, 'doctor_id' => 2, 'title' => 'Ещё раз', 'date' => '2026-12-05T11:00'], $registrar));
expectStatus('удаление несуществующего приёма', 404, call('DELETE', '/api/appointments/9999', null, $admin));
check('422, 409 и 404 — не события: журнал не изменился', $totalEvents() === $before, ($totalEvents() - $before) . ' новых');
call('DELETE', "/api/appointments/$newId", null, $admin);
$e = $lastEvent('appointment_deleted');
check('удаление приёма: событие с причиной обращения, взятой до удаления', (int) $e['entity_id'] === $newId && str_contains($e['details_text'], 'Прививка от бешенства'));

$owner = call('POST', '/api/owners', ['name' => 'Журналов Ж.Ж.', 'phone' => '+7 900 000-00-01', 'email' => ''], $registrar)['json'];
$animal = call('POST', '/api/animals', ['owner_id' => $owner['id'], 'name' => 'Шарик', 'species' => 'dog'], $registrar)['json'];
call('PATCH', '/api/animals/' . $animal['id'], ['breed' => 'Дворняга'], $registrar);
call('PATCH', '/api/owners/' . $owner['id'], ['phone' => '+7 900 000-00-02'], $registrar);
call('DELETE', '/api/animals/' . $animal['id'], null, $admin);
call('DELETE', '/api/owners/' . $owner['id'], null, $admin);
check('владелец и животное: созданы, изменены, удалены — по событию на действие',
    $countEvents('owner_created') === 1 && $countEvents('animal_created') === 1 && $countEvents('animal_updated') === 1
    && $countEvents('owner_updated') === 1 && $countEvents('animal_deleted') === 1 && $countEvents('owner_deleted') === 1);
check('изменение животного: в changed только breed', json_decode($lastEvent('animal_updated')['details_text'], true)['changed'] === ['breed']);
$doc = call('POST', '/api/doctors', ['name' => 'Журавлёв', 'specialty' => 'Хирург', 'is_active' => true], $admin)['json'];
call('PATCH', '/api/doctors/' . $doc['id'], ['is_active' => false], $admin);
call('DELETE', '/api/doctors/' . $doc['id'], null, $admin);
check('врач: создан, изменён (is_active), удалён', $countEvents('doctor_created') === 1 && $countEvents('doctor_deleted') === 1
    && json_decode($lastEvent('doctor_updated')['details_text'], true)['changed'] === ['is_active']);
$u = call('POST', '/api/users', ['name' => 'Стажёр', 'email' => 'intern@vet.example', 'password' => 'Стажёр-пароль-1', 'role' => 'registrar'], $admin)['json'];
call('PATCH', '/api/users/' . $u['id'], ['role' => 'doctor', 'password' => 'Новый-пароль-2'], $admin);
$e = $lastEvent('user_updated');
check('смена роли и пароля пользователя: в changed роль и факт смены пароля, самих паролей и хеша нет',
    json_decode($e['details_text'], true)['changed'] === ['role', 'password'] && !str_contains($e['details_text'], 'Новый-пароль-2') && !str_contains($e['details_text'], '$2y$'));
check('пароль нового пользователя не попал в журнал', !str_contains($lastEvent('user_created')['details_text'], 'Стажёр-пароль-1'));
call('DELETE', '/api/users/' . $u['id'], null, $admin);
check('удаление пользователя записано с его почтой и ролью', str_contains($lastEvent('user_deleted')['details_text'], 'intern@vet.example'));

$r = call('GET', '/api/debug/error', null, $doctor);
expectStatus('учебная ошибка /api/debug/error', 500, $r);
$e = $lastEvent('server_error');
$d = json_decode($e['details_text'] ?? '{}', true);
check('ошибка сервера записана: категория system, класс, файл, метод, путь, кто был в системе',
    ($e['category'] ?? '') === 'system' && $d['class'] === 'RuntimeException' && $d['path'] === '/api/debug/error' && $d['method'] === 'GET'
    && (int) $e['user_id'] === $userId('doctor@vet.example') && $e['request_id'] === ($r['headers']['x-request-id'] ?? ''));

call('POST', '/api/auth/logout', null, $doctor);
$e = $lastEvent('logout');
check('выход записан с участником (событие до отзыва токена)', (int) ($e['user_id'] ?? 0) === $userId('doctor@vet.example'));

// ---------------------------------------------------------------------
section('13. Журнал событий: фоновые задачи и отчёты');
// ---------------------------------------------------------------------
Queue::flush();
call('PATCH', '/api/appointments/1', ['status' => 'cancelled'], $registrar);
check('письмо ещё не отправлено — события notification_sent нет', $countEvents('notification_sent') === 0);
runWorker();
$e = $lastEvent('notification_sent');
check('воркер отправил письмо: событие без участника, с номером задачи и приёма, без почты владельца',
    $e !== [] && $e['user_id'] === null && (int) $e['entity_id'] === 1 && str_contains($e['details_text'], '"event": "cancelled"') && !str_contains($e['details_text'], '@'));
$jobId = json_decode($e['details_text'], true)['job_id'];
putenv('NOTIFY_SECONDS=0');
(new App\Jobs\NotificationJob())->handle(['appointment_id' => 1, 'event' => 'cancelled', 'email' => 'ivanov@example.org', 'owner' => 'Иванов И.И.',
    'animal' => 'Рекс', 'title' => 'Плановый осмотр', 'date' => '2026-11-01T10:00', 'doctor' => 'Иванова'], $jobId, 2);
check('повтор той же задачи не даёт второго события, как и второго письма', $countEvents('notification_sent') === 1);
$r = call('POST', '/api/reports', ['status' => 'done'], $admin);
$reportId = $r['json']['id'] ?? 0;
$e = $lastEvent('report_requested');
check('заказ отчёта записан: номер заявки, фильтр, номер задачи очереди',
    (int) $e['entity_id'] === $reportId && str_contains($e['details_text'], '"status": "done"') && str_contains($e['details_text'], $r['headers']['x-job-id'] ?? '?'));
runWorker('reports');
$e = $lastEvent('report_built');
check('воркер построил отчёт: участник — тот, кто заказал; число строк и время построения',
    (int) $e['user_id'] === $userId('admin@vet.example') && (int) $e['entity_id'] === $reportId && isset(json_decode($e['details_text'], true)['seconds']));
call('GET', "/api/reports/$reportId/download", null, $admin);
check('скачивание отчёта записано', (int) ($lastEvent('report_downloaded')['entity_id'] ?? 0) === $reportId);
Queue::push('no_such_type', ['x' => 1]);
runWorker();
$e = $lastEvent('job_failed');
check('задача ушла в «мёртвую» очередь — событие job_failed с текстом ошибки', $e !== [] && str_contains($e['details_text'], 'Неизвестный тип'));
Queue::flush();

$clean = App\Core\Events::clean(['email' => 'a@b.c', 'Password' => 'x', 'nested' => ['TOKEN' => 'y', 'deep' => ['secret' => 'z', 'ok' => 1]], 'authorization' => 'Bearer q']);
check('Events::clean: секреты удалены без учёта регистра и во вложенных массивах', $clean === ['email' => 'a@b.c', 'nested' => ['deep' => ['ok' => 1]]], json_encode($clean));
$before = $totalEvents();
$errorLog = ini_set('error_log', $devNull);              // сообщения журнала ошибок PHP здесь ожидаемы: не выводить их
App\Core\Events::log('no_such_event', 'проверка');
App\Core\Events::log('login', 'неверные данные', ['details' => ['bad' => "\xB1\x31"]]);   // не кодируется в JSON — INSERT не пройдёт
ini_set('error_log', (string) $errorLog);
check('журнал не ломает приложение: неизвестный тип и ошибка записи — без исключения, записей не прибавилось', $totalEvents() === $before);

// ---------------------------------------------------------------------
section('14. Журнал событий: просмотр через API');
// ---------------------------------------------------------------------
$ev = fn(string $query, ?string $token = null): array => call('GET', '/api/events' . $query, null, $token ?? $admin);
expectStatus('GET /api/events без токена', 401, call('GET', '/api/events'));
expectStatus('регистратор смотрит журнал', 403, $ev('', $registrar));
$r = $ev('?limit=5');
expectStatus('администратор смотрит журнал', 200, $r);
check('5 событий, самые новые первыми; общее число в X-Total-Count', count(rows($r)) === 5 && (int) ($r['headers']['x-total-count'] ?? 0) === $totalEvents()
    && rows($r)[0]['id'] > rows($r)[4]['id']);
check('в событии имя участника и details — объект', array_key_exists('user_name', rows($r)[0]) && is_array(rows($r)[0]['details']));
$r = $ev('?sort=time&limit=2&offset=2');
$ids = array_column(rows($r), 'id');
check('sort=time и вторая страница: старые первыми, записи 3 и 4', count($ids) === 2 && $ids[0] < $ids[1]
    && $ids === array_map('intval', $db->query('SELECT id FROM events ORDER BY occurred_at, id LIMIT 2 OFFSET 2')->fetchAll(PDO::FETCH_COLUMN)));
$reg = $userId('registrar@vet.example');
$r = $ev("?type=appointment_updated&user_id=$reg");
check('фильтр по типу и участнику', rows($r) !== [] && count(array_filter(rows($r), fn($x) => $x['type'] !== 'appointment_updated' || $x['user_id'] !== $reg)) === 0
    && (int) $r['headers']['x-total-count'] === (int) $db->query("SELECT COUNT(*) FROM events WHERE type = 'appointment_updated' AND user_id = $reg")->fetchColumn());
$db->exec("UPDATE events SET occurred_at = '2026-01-10 12:00+03' WHERE id = (SELECT MIN(id) FROM events)");
$r = $ev('?from=2026-01-10&to=2026-01-10');
check('фильтр по периоду: from и to включают весь день', (int) ($r['headers']['x-total-count'] ?? 0) === 1);
check('неизвестный тип: 422', $ev('?type=task_created')['status'] === 422);
check('неверная дата: 422', $ev('?from=2026-02-30')['status'] === 422);
$r = $ev('?user_id=' . rawurlencode('1 OR 1=1'));
check('SQL-инъекция в user_id не срабатывает (422)', $r['status'] === 422);
$r = $ev('?type=' . rawurlencode("login' OR '1'='1"));
check('SQL-инъекция в type не срабатывает (422), таблица на месте', $r['status'] === 422 && $totalEvents() > 0);
$rid = $lastEvent('server_error')['request_id'];
check('по номеру запроса находятся все его события', (int) $db->query('SELECT COUNT(*) FROM events WHERE request_id = ' . $db->quote($rid))->fetchColumn() === 1);

// ---------------------------------------------------------------------
section('15. Журнал событий: аналитика, очистка по сроку, индексы');
// ---------------------------------------------------------------------
$seed = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/seed-events.php') . ' 2>&1');
check('bin/seed-events.php создал около 20 000 событий', preg_match('/создано событий: (\d+)/u', $seed, $m) === 1 && (int) $m[1] >= 20000, substr($seed, 0, 100));
$out = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/analytics.php') . ' --json 2>&1');
$analytics = json_decode($out, true);
check('bin/analytics.php --json вернул 13 запросов без ошибок (10 по журналу и 3 по поиску из ЛР №13)', is_array($analytics) && count($analytics) === 13
    && count(array_filter($analytics, fn($x) => !is_array($x))) === 0, substr($out, 0, 150));
$q = function (int $n) use ($analytics): array {
    foreach (is_array($analytics) ? $analytics : [] as $title => $result) {
        if (str_starts_with($title, "$n. ")) {
            return is_array($result) ? $result : [];
        }
    }
    return [];
};
$all = $totalEvents();
$byType = array_map('intval', array_column($q(1), 'total'));
$sorted = $byType;
rsort($sorted);
check('1. по типам: сумма равна числу событий, от частых к редким', array_sum($byType) === $all && $byType === $sorted);
$top = $q(2);
check('2. самые активные: не больше пяти, первым — регистратор', count($top) <= 5 && ($top[0]['role'] ?? '') === 'registrar', json_encode($top[0] ?? [], JSON_UNESCAPED_UNICODE));
$days14 = (int) $db->query("SELECT COUNT(*) FROM events WHERE occurred_at >= now() - interval '14 days'")->fetchColumn();
check('3. по дням: сумма равна числу событий за 14 дней', array_sum(array_column($q(3), 'total')) === $days14);
$cats = array_column($q(4), 'category');
sort($cats);
check('4. категории: auth, data, job, report, system; сумма долей около 100 %', $cats === ['auth', 'data', 'job', 'report', 'system']
    && abs(array_sum(array_column($q(4), 'percent')) - 100) < 0.5);
$hours = array_column($q(5), 'total', 'hour');
check('5. по часам: днём (10–11 ч) событий во много раз больше, чем ночью (3–4 ч)', ($hours[10] ?? 0) > 20 * max(1, ($hours[3] ?? 0) + ($hours[4] ?? 0)));
$sus = $q(6);
check('6. подозрительная активность: найден адрес 198.51.100.23 с 60 неудачными входами', ($sus[0]['ip'] ?? '') === '198.51.100.23' && (int) $sus[0]['failed'] === 60);
$errDays = $q(0);
usort($errDays, fn($a, $b) => $b['errors'] <=> $a['errors']);
check('0 и 8. день аварии: самая высокая доля ошибок, в часы аварии ошибки 503', ($q(8)[0]['day'] ?? '') === ($errDays[0]['day'] ?? '-')
    && in_array('503', array_column($q(8), 'code'), true));

$old = (int) $db->query("SELECT COUNT(*) FROM events WHERE occurred_at < now() - interval '20 days'")->fetchColumn();
$purge = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/events-purge.php') . ' --days=20 2>&1');
$archive = glob($root . '/storage/exports/events-до-*.jsonl') ?: [];
$archived = $archive ? count(file(end($archive))) : 0;
check('очистка по сроку: старые события выгружены в архив и только потом удалены', $old > 0 && $archived === $old
    && (int) $db->query("SELECT COUNT(*) FROM events WHERE occurred_at < now() - interval '20 days'")->fetchColumn() === 0, trim($purge));
array_map('unlink', $archive);
$plan = implode("\n", $db->query("EXPLAIN SELECT COUNT(*) FROM events WHERE type = 'login_failed' AND occurred_at >= now() - interval '7 days'")->fetchAll(PDO::FETCH_COLUMN));
check('запрос «события типа X за период» идёт по индексу, а не полным просмотром таблицы', str_contains($plan, 'idx_events_') && !str_contains($plan, 'Seq Scan'), $plan);

// =====================================================================
// Лабораторная работа №13. Полнотекстовый поиск по приёмам (OpenSearch)
// =====================================================================
use App\Core\Search;
use App\Core\ClickHouse;

if ($skipSearch) {
    echo "\n16–19. Поиск: пропущены (--skip-search)\n";
} else {
// ---------------------------------------------------------------------
section('16. Подключение к OpenSearch и индекс');
// ---------------------------------------------------------------------
passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/reset-db.php') . ' > ' . $devNull);   // 8 приёмов и свежий индекс
$admin = login('admin@vet.example');
$registrar = login('registrar@vet.example');
$doctor = login('doctor@vet.example');
$osDoc = fn(int $id): array => Search::request('GET', '/' . Search::alias() . '/_doc/' . $id)['json'] ?? [];
$find = fn(string $query, string $extra = '', array $headers = [], ?string $token = null): array
    => call('GET', '/api/search?q=' . rawurlencode($query) . $extra, null, $token ?? $registrar, null, $headers);
$ids = fn(array $r): array => array_column($r['json']['results'] ?? [], 'id');

check('OpenSearch отвечает (Search::ping)', Search::ping(), 'запущен ли контейнер opensearch? curl ' . config('search')['url']);
$r = Search::request('GET', '/_alias/' . Search::alias());
$indexes = $r['status'] === 200 ? array_keys($r['json']) : [];
check('псевдоним appointments указывает ровно на один индекс appointments_v<время>', count($indexes) === 1 && str_starts_with($indexes[0], 'appointments_v'), json_encode($indexes));
check('в индексе 8 документов — все приёмы базы', (Search::request('GET', '/' . Search::alias() . '/_count')['json']['count'] ?? 0) === 8);
$props = array_values(Search::request('GET', '/' . Search::alias() . '/_mapping')['json'] ?? [])[0]['mappings']['properties'] ?? [];
check('структура: title, animal, diagnosis — text с анализатором russian', ($props['title']['analyzer'] ?? '') === 'russian'
    && ($props['animal']['analyzer'] ?? '') === 'russian' && ($props['diagnosis']['analyzer'] ?? '') === 'russian');
check('структура: status и species — keyword (фильтры), doctor_id — integer, date — date',
    ($props['status']['type'] ?? '') === 'keyword' && ($props['species']['type'] ?? '') === 'keyword'
    && ($props['doctor_id']['type'] ?? '') === 'integer' && ($props['date']['type'] ?? '') === 'date');
$tokens = array_column(Search::request('POST', '/' . Search::alias() . '/_analyze', ['analyzer' => 'russian', 'text' => 'рана раны раной'])['json']['tokens'] ?? [], 'token');
check('анализатор russian приводит «рана, раны, раной» к одной основе', count($tokens) === 3 && count(array_unique($tokens)) === 1, json_encode($tokens, JSON_UNESCAPED_UNICODE));
$d5 = $osDoc(5)['_source'] ?? [];
check('документ приёма 5 содержит кличку, владельца, врача и медицинскую запись', ($d5['animal'] ?? '') === 'Мурка' && ($d5['owner'] ?? '') === 'Петрова А.А.'
    && ($d5['doctor'] ?? '') === 'Иванова' && ($d5['diagnosis'] ?? '') === 'Поверхностная рана', json_encode($d5, JSON_UNESCAPED_UNICODE));
check('у приёма 7 врача нет: doctor_id = null', array_key_exists('doctor_id', $osDoc(7)['_source'] ?? []) && $osDoc(7)['_source']['doctor_id'] === null);
$old = $indexes[0] ?? '';
Search::reindexAll();
$after = array_keys(Search::request('GET', '/_alias/' . Search::alias())['json'] ?? []);
$all = array_column(Search::request('GET', '/_cat/indices/' . Search::alias() . '_v*?format=json')['json'] ?? [], 'index');
check('повторная переиндексация: псевдоним на новом индексе, старый удалён', count($after) === 1 && $after[0] !== $old && $all === $after, json_encode($all));
$bad = Search::appointmentDocument(2);
$bad['date'] = '02.11.2026';
try {
    Search::bulk([$bad], Search::alias());
    $error = '';
} catch (RuntimeException $e) {
    $error = $e->getMessage();
}
check('bulk сообщает о документе с неверной датой, а не молчит', str_contains($error, 'документ №2') && str_contains($error, 'date'), $error);

// ---------------------------------------------------------------------
section('17. Индексация: документы следят за изменениями в базе');
// ---------------------------------------------------------------------
Queue::flush();
$r = call('POST', '/api/appointments', ['animal_id' => 4, 'doctor_id' => 3, 'title' => 'Осмотр клюва', 'date' => '2026-12-10T10:00'], $registrar);
$newId = $r['json']['id'] ?? 0;
check('создание приёма ставит задачу search_index с номером приёма', $queued('search_index') === 1 && ($jobsOf('search_index')[0]['payload'] ?? []) === ['appointment_id' => $newId]);
check('до воркера документа нового приёма в индексе нет', ($osDoc($newId)['found'] ?? null) === false);
$log = runWorker();
check('после воркера документ появился («search_index: готово»)', ($osDoc($newId)['found'] ?? false) === true && str_contains($log, 'search_index: готово'), $log);
call('PATCH', "/api/appointments/$newId", ['title' => 'Осмотр клюва и перьев'], $registrar);
check('до воркера в индексе старая причина (копия отстаёт от базы)', ($osDoc($newId)['_source']['title'] ?? '') === 'Осмотр клюва');
runWorker();
check('после воркера — новая причина', ($osDoc($newId)['_source']['title'] ?? '') === 'Осмотр клюва и перьев');
Queue::flush();
call('PATCH', "/api/appointments/$newId", ['title' => 'Осмотр клюва и перьев'], $registrar);
check('сохранение без изменений задачу search_index не ставит', $queued('search_index') === 0);

call('PATCH', '/api/animals/3', ['name' => 'Бобик Второй'], $registrar);
check('изменение клички ставит search_index по animal_id', ($jobsOf('search_index')[0]['payload'] ?? []) === ['animal_id' => 3]);
runWorker();
check('после воркера кличка обновилась в обоих приёмах Бобика (3 и 6)', ($osDoc(3)['_source']['animal'] ?? '') === 'Бобик Второй' && ($osDoc(6)['_source']['animal'] ?? '') === 'Бобик Второй');
call('PATCH', '/api/owners/2', ['name' => 'Петрова-Смирнова А.А.'], $registrar);
runWorker();
check('переименование владельца обновило документы приёмов его животного (2 и 5)', ($osDoc(2)['_source']['owner'] ?? '') === 'Петрова-Смирнова А.А.'
    && ($osDoc(5)['_source']['owner'] ?? '') === 'Петрова-Смирнова А.А.');
call('PATCH', '/api/doctors/2', ['name' => 'Петровский'], $admin);
runWorker();
check('переименование врача обновило его приёмы (2, 4, 6)', ($osDoc(2)['_source']['doctor'] ?? '') === 'Петровский' && ($osDoc(4)['_source']['doctor'] ?? '') === 'Петровский'
    && ($osDoc(6)['_source']['doctor'] ?? '') === 'Петровский');
expectStatus('удаление врача Сидоровой', 204, call('DELETE', '/api/doctors/3', null, $admin));
runWorker();
$src = $osDoc($newId)['_source'] ?? [];
check('после удаления врача его приём остался в поиске, но без врача (doctor_id = null)', ($osDoc($newId)['found'] ?? false) === true
    && array_key_exists('doctor_id', $src) && $src['doctor_id'] === null && $src['doctor'] === null, json_encode($osDoc($newId)['_source'] ?? [], JSON_UNESCAPED_UNICODE));
expectStatus('удаление приёма', 204, call('DELETE', "/api/appointments/$newId", null, $admin));
runWorker();
check('после воркера документа удалённого приёма нет', ($osDoc($newId)['found'] ?? null) === false);
$ok = true;
try {
    (new App\Jobs\SearchIndexJob())->handle(['appointment_id' => $newId], 'test', 1);   // повтор той же задачи
    (new App\Jobs\SearchIndexJob())->handle(['appointment_id' => 2], 'test', 1);
    (new App\Jobs\SearchIndexJob())->handle(['appointment_id' => 2], 'test', 1);
} catch (Throwable $e) {
    $ok = false;
}
check('идемпотентность: повтор задачи (удалённый приём, тот же приём дважды) не ошибка', $ok && ($osDoc(2)['_source']['owner'] ?? '') === 'Петрова-Смирнова А.А.');

// ---------------------------------------------------------------------
section('18. Поиск через API');
// ---------------------------------------------------------------------
passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/reset-db.php') . ' > ' . $devNull);
$admin = login('admin@vet.example');
$registrar = login('registrar@vet.example');
$doctor = login('doctor@vet.example');
$find = fn(string $query, string $extra = '', array $headers = [], ?string $token = null): array    // токены новые: после reset-db старые недействительны
    => call('GET', '/api/search?q=' . rawurlencode($query) . $extra, null, $token ?? $registrar, null, $headers);

expectStatus('GET /api/search без токена', 401, call('GET', '/api/search?q=' . rawurlencode('рана')));
$r = call('GET', '/api/search', null, $registrar);
expectStatus('запрос без слов для поиска', 422, $r);
check('в ответе 422 назван параметр q', isset($r['json']['errors']['q']));
expectStatus('неверный фильтр status', 422, $find('рана', '&status=closed'));
expectStatus('неверный фильтр species', 422, $find('рана', '&species=dragon'));
expectStatus('doctor_id не число', 422, $find('рана', '&doctor_id=abc'));

$r = $find('вакцинация');
expectStatus('GET /api/search?q=вакцинация', 200, $r);
check('«вакцинация» находит приёмы 2 и 8', $ids($r) === array_values(array_intersect($ids($r), [2, 8])) && count($ids($r)) === 2, json_encode($ids($r)));
check('engine = opensearch, заголовки X-Search-Engine и X-Total-Count', ($r['json']['engine'] ?? '') === 'opensearch'
    && ($r['headers']['x-search-engine'] ?? '') === 'opensearch' && (int) ($r['headers']['x-total-count'] ?? -1) === ($r['json']['total'] ?? -2));
check('в результате оценка (score), время (took_ms) и подсветка <mark> в причине', ($r['json']['results'][0]['score'] ?? 0) > 0 && isset($r['json']['took_ms'])
    && str_contains($r['json']['results'][0]['highlight']['title'] ?? '', '<mark>'));
check('опечатка «вакцинацыя» находит те же приёмы (нечёткий поиск)', count(array_intersect($ids($find('вакцинацыя')), [2, 8])) === 2);
check('форма слова: «раной» находит «Обработка раны» (приём 5)', in_array(5, $ids($find('раной')), true));
check('слова в другом порядке: «уха осмотр» — первым приём 4 «Осмотр уха»', ($ids($find('уха осмотр'))[0] ?? 0) === 4);
check('кличка: «Рекс» находит оба приёма Рекса (1 и 4)', count(array_intersect($ids($find('Рекс')), [1, 4])) === 2);
check('порода: «попугай» находит приём Кеши (7)', $ids($find('попугай')) === [7]);
check('специальность врача: «дерматолог» — приёмов нет (у Сидоровой их нет)', $ids($find('дерматолог')) === []);
check('медицинская запись: «хлоргексидин» (только в назначениях) находит приём 5', $ids($find('хлоргексидин')) === [5]);
$r = $find('абракадабра');
check('ничего не найдено: код 200, пустой список, total 0 и понятное сообщение', $r['status'] === 200 && ($r['json']['results'] ?? null) === []
    && ($r['json']['total'] ?? -1) === 0 && is_string($r['json']['message'] ?? null) && $r['json']['message'] !== '');
check('фильтр status=scheduled: «осмотр» — только запланированные 1 и 4', $ids($find('осмотр', '&status=scheduled')) === [4, 1] || $ids($find('осмотр', '&status=scheduled')) === [1, 4]);
check('фильтр doctor_id=2: «осмотр» — только приём 4 у Петрова', $ids($find('осмотр', '&doctor_id=2')) === [4]);
check('фильтр species=bird: «осмотр» — ничего (у Кеши «Подрезка когтей»)', $ids($find('осмотр', '&species=bird')) === []);
check('фильтр animal_id=1: «осмотр» — приёмы Рекса', count(array_intersect($ids($find('осмотр', '&animal_id=1')), [1, 4])) === 2 && count($ids($find('осмотр', '&animal_id=1'))) === 2);
$p1 = $find('осмотр', '&limit=2');
$p2 = $find('осмотр', '&limit=2&offset=2');
check('страницы: limit=2 — 2 записи, offset=2 — оставшаяся, total везде 3', count($p1['json']['results'] ?? []) === 2 && count($p2['json']['results'] ?? []) === 1
    && ($p1['json']['total'] ?? 0) === 3 && ($p2['json']['total'] ?? 0) === 3 && array_intersect($ids($p1), $ids($p2)) === []);

// Ранжирование: совпадение в причине обращения (вес 3) выше, чем в породе (вес 1,5)
$cat = call('POST', '/api/animals', ['owner_id' => 4, 'name' => 'Варя', 'species' => 'cat', 'breed' => 'Мейн-кун'], $registrar)['json']['id'] ?? 0;
$a = call('POST', '/api/appointments', ['animal_id' => 1, 'title' => 'Консультация по уходу за мейн-куном', 'date' => '2026-12-11T10:00'], $registrar)['json']['id'] ?? 0;
$b = call('POST', '/api/appointments', ['animal_id' => $cat, 'title' => 'Плановый визит', 'date' => '2026-12-11T11:00'], $registrar)['json']['id'] ?? 0;
$x = call('POST', '/api/appointments', ['animal_id' => 2, 'title' => '<script>alert(1)</script> Удаление клеща', 'date' => '2026-12-11T12:00'], $registrar)['json']['id'] ?? 0;
runWorker();
$order = $ids($find('мейн-кун'));
check('ранжирование: приём, где слово в причине, выше приёма, где оно только в породе', $a && $b && array_search($a, $order, true) !== false
    && array_search($b, $order, true) !== false && array_search($a, $order, true) < array_search($b, $order, true), 'порядок: ' . json_encode($order));
$xs = array_values(array_filter($find('клеща')['json']['results'] ?? [], fn($h) => $h['id'] === $x))[0] ?? [];
check('безопасность: в подсветке HTML экранирован (&lt;script&gt;), настоящего <script> нет',
    str_contains($xs['highlight']['title'] ?? '', '&lt;script&gt;') && !str_contains($xs['highlight']['title'] ?? '', '<script>'), $xs['highlight']['title'] ?? 'приём не найден');
expectStatus('спецсимволы в запросе не ломают поиск', 200, $find('" OR 1=1 -- ( ) [ ] { } * ? \\'));
expectStatus('запрос из служебных слов («и в на от») не ломает поиск', 200, $find('и в на от'));
expectStatus('слишком длинный запрос — 422', 422, $find(str_repeat('кот ', 60)));
expectStatus('врач тоже может искать', 200, $find('рана', '', [], $doctor));

$e = $db->query("SELECT *, details::text AS details_text FROM events WHERE type = 'search' ORDER BY id DESC LIMIT 1")->fetch() ?: [];
$last = json_decode($e['details_text'] ?? '{}', true);
check('поиск записан в журнал (тип и категория search): запрос, число найденного, время, движок', ($last['q'] ?? '') === 'рана' && isset($last['found'], $last['took_ms'])
    && ($last['engine'] ?? '') === 'opensearch' && ($e['category'] ?? '') === 'search', $e['details_text'] ?? 'нет событий search');
check('администратор видит поиски в GET /api/events?type=search', (rows(call('GET', '/api/events?type=search&limit=1', null, $admin))[0]['type'] ?? '') === 'search');
expectStatus('регистратор журнал не читает', 403, call('GET', '/api/events?type=search', null, $registrar));

$r = $find('осмотр', '', ['X-Search-Mode: postgres']);
check('запасной поиск: X-Search-Mode: postgres включает PostgreSQL (engine = postgres), «осмотр» найден', ($r['json']['engine'] ?? '') === 'postgres'
    && ($r['headers']['x-search-engine'] ?? '') === 'postgres' && count(array_intersect($ids($r), [1, 3, 4])) === 3);
$r = $find('Рекс', '', ['X-Search-Mode: postgres']);
check('запасной поиск проще: кличку «Рекс» (её нет в причине) он не находит, а OpenSearch находит', ($r['json']['total'] ?? -1) === 0 && isset($r['json']['message']));
check('форма ответа запасного поиска та же: results, total, took_ms, message', array_key_exists('results', $find('осмотр', '', ['X-Search-Mode: postgres'])['json'] ?? [])
    && array_key_exists('took_ms', $find('осмотр', '', ['X-Search-Mode: postgres'])['json'] ?? []));

// ---------------------------------------------------------------------
section('19. Свои проверки поиска');
// ---------------------------------------------------------------------
check('регистр и пробелы: «  ВАКЦИНАЦИЯ  » находит то же, что «вакцинация»', $ids($find('  ВАКЦИНАЦИЯ  ')) === $ids($find('вакцинация')) && $ids($find('вакцинация')) !== []);
check('поиск по фамилии владельца: «Кузнецова» находит приём Кеши (7)', in_array(7, $ids($find('Кузнецова')), true));
call('PATCH', '/api/appointments/7', ['status' => 'done'], $registrar);
check('согласованность в конечном счёте: до воркера фильтр status=done ещё не видит приём 7', !in_array(7, $ids($find('когтей', '&status=done')), true));
runWorker();
check('после воркера приём 7 находится с фильтром status=done', in_array(7, $ids($find('когтей', '&status=done')), true));
call('PATCH', '/api/animals/4', ['name' => 'Иннокентий'], $registrar);
runWorker();
check('после переименования животного приём находится по новой кличке «Иннокентий»', in_array(7, $ids($find('Иннокентий')), true));
check('…и больше не находится по старой кличке «Кеша»', !in_array(7, $ids($find('Кеша')), true));
check('фильтр по животному: «вакцинация» у Барсика (animal_id=5) — только приём 8', $ids($find('вакцинация', '&animal_id=5')) === [8]);

// Повышенная сложность: синонимы клиники, группировка результатов, аналитика журнала поиска
check('синонимы: «прививка» находит «Вакцинация кошки» и «Вакцинация от бешенства» (2 и 8)', count(array_intersect($ids($find('прививка')), [2, 8])) === 2);
check('синонимы работают для форм слова: «прививку» и «уши» («Осмотр уха», приём 4)', count(array_intersect($ids($find('прививку')), [2, 8])) === 2
    && in_array(4, $ids($find('уши')), true));
$r = $find('вакцинация');
check('группировка: facets — сколько найдено по статусам и видам животных', ($r['json']['facets']['status']['done'] ?? 0) === 2
    && ($r['json']['facets']['species']['cat'] ?? 0) === 2, json_encode($r['json']['facets'] ?? null));
$pg = $find('осмотр', '', ['X-Search-Mode: postgres'])['json'] ?? [];
check('у запасного поиска группировки нет (facets = null)', array_key_exists('facets', $pg) && $pg['facets'] === null);
$find('абракадабра');
$out = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/analytics.php') . ' --json');
$an = json_decode($out, true) ?? [];
$pick = fn(string $prefix): array => array_values(array_filter($an, fn($k) => str_starts_with($k, $prefix), ARRAY_FILTER_USE_KEY))[0] ?? [];
$top = $pick('10. ');
$counts = array_map('intval', array_column($top, 'searches'));
$sortedCounts = $counts;
rsort($sortedCounts);
$real = (int) $db->query("SELECT COUNT(*) FROM events WHERE type = 'search' AND lower(trim(details->>'q')) = 'вакцинация'")->fetchColumn();
check('аналитика поиска: частые запросы по убыванию, «вакцинация» с верным числом; «абракадабра» среди запросов без результата',
    $counts !== [] && $counts === $sortedCounts && (int) (array_column($top, 'searches', 'query')['вакцинация'] ?? -1) === $real
    && in_array('абракадабра', array_column($pick('11. '), 'query'), true), json_encode($top, JSON_UNESCAPED_UNICODE));

}

// =====================================================================
// Лабораторная работа №14. Анализ журнала событий: ClickHouse и Grafana (разделы 20–24)
// Нужен запущенный ClickHouse (docker compose up -d clickhouse); Grafana нужна только для живой проверки в разделе 23.
// =====================================================================
if ($skipAnalytics) {
    echo "\n20–24. ClickHouse и аналитика: пропущены (--skip-analytics)\n";
} else {
section('20. Подключение к ClickHouse, таблица events и дневные итоги');
// ---------------------------------------------------------------------
$chUrl = config('clickhouse')['url'];
// Достижим ли ClickHouse: проверяем сами, не через код приложения, чтобы отличить «не запущен» от «клиент написан с ошибкой»
$chReachable = trim((string) @file_get_contents($chUrl . '/ping', false, stream_context_create(['http' => ['timeout' => 3, 'ignore_errors' => true]]))) === 'Ok.';
check('ClickHouse запущен и отвечает по сети (' . $chUrl . ')', $chReachable,
    'нет связи: docker compose up -d clickhouse, подождите несколько секунд и проверьте CLICKHOUSE_PORT');
// Безопасные обёртки: ошибка запроса не роняет тест, а даёт пустой результат, и проверка просто не проходит
$chq = function (string $sql, array $params = []): array {
    try {
        return ClickHouse::query($sql, $params);
    } catch (Throwable $e) {
        return [];
    }
};
$chx = function (string $sql): bool {
    try {
        ClickHouse::execute($sql);
        return true;
    } catch (Throwable $e) {
        return false;
    }
};
$exportAll = function (): int {
    try {
        return App\Jobs\EventsExportJob::exportAll();
    } catch (Throwable $e) {
        return -1;
    }
};
if ($chReachable) {
    check('ClickHouse::ping() видит ClickHouse (заголовки X-ClickHouse-User / X-ClickHouse-Key)', ClickHouse::ping());
    $two = null;
    try {
        $two = ClickHouse::query('SELECT 1 + 1 AS two')[0]['two'] ?? null;
    } catch (Throwable $e) {
    }
    check('ClickHouse::query() возвращает строки как массивы, а числа как числа (FORMAT JSONEachRow)', $two === 2, 'получено ' . var_export($two, true));
    $param = null;
    try {
        $param = ClickHouse::query('SELECT {x:UInt32} + 1 AS r', ['x' => 41])[0]['r'] ?? null;
    } catch (Throwable $e) {
    }
    check('значения параметров подставляет ClickHouse (param_x в адресе), а не склейка строк', $param === 42, 'получено ' . var_export($param, true));
    $inj = null;
    try {
        $inj = ClickHouse::query('SELECT {s:String} AS s', ['s' => "Рекс'); DROP TABLE events; --"])[0]['s'] ?? null;
    } catch (Throwable $e) {
    }
    check('«опасная» строка в параметре остаётся просто строкой (защита от SQL-инъекции)', $inj === "Рекс'); DROP TABLE events; --");
    $thrown = null;
    try {
        ClickHouse::query('SELECT * FROM table_which_does_not_exist');
    } catch (Throwable $e) {
        $thrown = $e;
    }
    check('ошибка запроса — исключение с текстом ClickHouse (код не 503: это не «нет связи»)',
        $thrown !== null && $thrown->getCode() !== 503 && str_contains($thrown->getMessage(), 'table_which_does_not_exist'), $thrown?->getMessage() ?? 'исключения нет');
    $down = null;
    try {
        $out = (string) shell_exec('CLICKHOUSE_PORT=1 ' . escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg(
            'define("BASE_PATH", ' . var_export($root, true) . '); define("APP_PATH", BASE_PATH . "/app"); require APP_PATH . "/autoload.php"; require APP_PATH . "/helpers.php";'
            . ' try { App\Core\ClickHouse::query("SELECT 1"); echo "ok"; } catch (Throwable $e) { echo $e->getCode(); }'));
        $down = trim($out);                                         // отдельный процесс с портом 1: там ClickHouse «не запущен»
    } catch (Throwable $e) {
    }
    check('ClickHouse недоступен — исключение с кодом 503, и быстро (connect_timeout)', $down === '503', 'получено: ' . var_export($down, true));

    passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/clickhouse-init.php') . ' --recreate > ' . $devNull, $initCode);
    check('php bin/clickhouse-init.php --recreate создаёт базу, таблицы и представление', $initCode === 0);
    $db14 = ['db' => config('clickhouse')['database']];
    $t = $chq("SELECT engine, partition_key, sorting_key, create_table_query FROM system.tables WHERE database = {db:String} AND name = 'events'", $db14)[0] ?? [];
    check('таблица events: движок MergeTree', ($t['engine'] ?? '') === 'MergeTree', 'движок «' . ($t['engine'] ?? 'таблицы нет') . '»');
    check('таблица events: разделы по месяцам toYYYYMM(occurred_at)', str_contains(str_replace(' ', '', $t['partition_key'] ?? ''), 'toYYYYMM(occurred_at)'), $t['partition_key'] ?? '');
    check('таблица events: порядок хранения (день, тип, номер)', str_replace(' ', '', $t['sorting_key'] ?? '') === 'toDate(occurred_at),type,id', $t['sorting_key'] ?? '');
    check('таблица events: срок хранения TTL — старые события удаляются сами', str_contains($t['create_table_query'] ?? '', 'TTL '), substr($t['create_table_query'] ?? '', -120));
    $cols = array_column($chq("SELECT name, type FROM system.columns WHERE database = {db:String} AND table = 'events'", $db14), 'type', 'name');
    check('столбцы type, category, user_role — LowCardinality(String); время — DateTime64(3, \'UTC\'); user_id без NULL',
        ($cols['type'] ?? '') === 'LowCardinality(String)' && ($cols['category'] ?? '') === 'LowCardinality(String)' && ($cols['user_role'] ?? '') === 'LowCardinality(String)'
        && ($cols['occurred_at'] ?? '') === "DateTime64(3, 'UTC')" && ($cols['user_id'] ?? '') === 'UInt32', json_encode($cols));
    $mv = $chq("SELECT name, engine FROM system.tables WHERE database = {db:String} AND name IN ('events_daily', 'events_daily_mv') ORDER BY name", $db14);
    check('дневные итоги: таблица events_daily (AggregatingMergeTree) и материализованное представление events_daily_mv',
        array_column($mv, 'engine', 'name') === ['events_daily' => 'AggregatingMergeTree', 'events_daily_mv' => 'MaterializedView'], json_encode($mv));

    $n = 0;
    $back = [];
    try {
        ClickHouse::execute('DROP TABLE IF EXISTS test_tmp');
        ClickHouse::execute("CREATE TABLE test_tmp (id UInt32, name String, at DateTime64(3, 'UTC')) ENGINE = Memory");
        $n = ClickHouse::insert('test_tmp', [['id' => 1, 'name' => 'Мурка «британка»', 'at' => '2026-01-02 03:04:05.678'], ['id' => 2, 'name' => "Кавычка \" и перенос\nстроки", 'at' => '2026-01-02 03:04:06.000']]);
        $back = ClickHouse::query('SELECT id, name, toString(at) AS at FROM test_tmp ORDER BY id');
    } catch (Throwable $e) {
    }
    $chx('DROP TABLE IF EXISTS test_tmp');
    check('insert() вставляет пачку одним запросом: русский текст, кавычки, переводы строк и миллисекунды без искажений',
        $n === 2 && ($back[0]['name'] ?? '') === 'Мурка «британка»' && ($back[1]['name'] ?? '') === "Кавычка \" и перенос\nстроки" && ($back[0]['at'] ?? '') === '2026-01-02 03:04:05.678',
        json_encode($back, JSON_UNESCAPED_UNICODE));
    check('insert() пустого массива ничего не делает и возвращает 0', ClickHouse::insert('events', []) === 0);
    $bad = false;
    try {
        ClickHouse::insert('events; DROP TABLE events', [['id' => 1]]);
    } catch (InvalidArgumentException $e) {
        $bad = true;
    }
    check('insert() не принимает «странное» имя таблицы', $bad);

    // ---------------------------------------------------------------------
    section('21. Выгрузка событий из PostgreSQL в ClickHouse через очередь');
    // ---------------------------------------------------------------------
    passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/reset-db.php') . ' > ' . $devNull);   // чистая база, пустой ClickHouse и очередь
    $registrar = login('registrar@vet.example');
    $doctor = login('doctor@vet.example');
    Queue::flush();
    Queue::redis()->del('export:scheduled', 'export:lock');          // Queue::flush() чистит только списки очереди: ключи выгрузки удаляем сами
    $db = Database::connection();
    $pgCount = fn(): int => (int) $db->query('SELECT COUNT(*) FROM events')->fetchColumn();
    $chCount = fn(): int => (int) ($chq('SELECT count() AS n FROM events')[0]['n'] ?? -1);

    call('POST', '/api/auth/login', ['email' => 'nobody@vet.example', 'password' => 'неверный']);           // неудачный вход: сотрудник неизвестен
    $created = call('POST', '/api/appointments', ['animal_id' => 1, 'doctor_id' => 1, 'title' => 'Осмотр для выгрузки', 'date' => '2026-12-20T10:00'], $registrar);
    $apptId = $created['json']['id'] ?? 0;
    call('PATCH', "/api/appointments/$apptId", ['title' => 'Осмотр для выгрузки (повторный)'], $registrar);
    call('PATCH', "/api/appointments/$apptId", ['status' => 'done'], $doctor);
    check('приём создан, изменён и проведён (события записаны в PostgreSQL)', $apptId > 0 && $pgCount() >= 6, 'событий в PostgreSQL: ' . $pgCount());
    check('после нескольких событий ждёт ровно одна задача events_export (задачи «склеиваются»: SET NX)', $queued('events_export') === 1, 'events_export в очереди: ' . $queued('events_export'));
    $ttl = Queue::redis()->ttl('export:scheduled');
    check('ключ export:scheduled существует и исчезнет сам (TTL от 1 до 60 с)', $ttl > 0 && $ttl <= 60, 'ttl = ' . var_export($ttl, true));
    check('до воркера в ClickHouse пусто: выгружает воркер, а не запрос пользователя', $chCount() === 0, 'в ClickHouse ' . $chCount());

    runWorker();
    check('после воркера в ClickHouse столько же событий, сколько в PostgreSQL', $pgCount() > 0 && $chCount() === $pgCount(), 'PostgreSQL ' . $pgCount() . ', ClickHouse ' . $chCount());
    check('очередь пуста, «мёртвых» задач нет, ключ export:scheduled удалён воркером',
        Queue::stats()['waiting'] === 0 && Queue::stats()['dead'] === 0 && Queue::redis()->exists('export:scheduled') === 0, json_encode(Queue::stats()));
    $row = $chq("SELECT user_name, user_role, category, entity_type, entity_id FROM events WHERE type = 'appointment_created' ORDER BY id DESC LIMIT 1")[0] ?? [];
    check('appointment_created в ClickHouse: Светлана Регистратор (registrar), объект appointment с номером созданного приёма',
        ($row['user_name'] ?? '') === 'Светлана Регистратор' && ($row['user_role'] ?? '') === 'registrar' && ($row['entity_type'] ?? '') === 'appointment'
        && ($row['entity_id'] ?? 0) === $apptId && ($row['category'] ?? '') === 'data', json_encode($row, JSON_UNESCAPED_UNICODE));
    $upd = $chq("SELECT user_role FROM events WHERE type = 'appointment_updated' AND entity_id = {id:UInt32} ORDER BY id", ['id' => $apptId]);
    check('изменения приёма: сначала регистратор, потом врач (проведение)', array_column($upd, 'user_role') === ['registrar', 'doctor'], json_encode($upd));
    $anon = $chq("SELECT user_id, user_name, user_role, JSONExtractString(details, 'email') AS email FROM events WHERE type = 'login_failed' ORDER BY id DESC LIMIT 1")[0] ?? [];
    check('неудачный вход: user_id = 0, имя и роль пустые, а JSON с дополнительными данными сохранился',
        ($anon['user_id'] ?? -1) === 0 && ($anon['user_name'] ?? 'x') === '' && ($anon['user_role'] ?? 'x') === '' && ($anon['email'] ?? '') === 'nobody@vet.example',
        json_encode($anon, JSON_UNESCAPED_UNICODE));
    $leak = (int) ($chq("SELECT count() AS n FROM events WHERE positionCaseInsensitive(details, 'password') > 0 OR position(details, 'неверный') > 0")[0]['n'] ?? -1);
    check('пароль из неудачного входа не попал в ClickHouse', $leak === 0, "строк с паролем: $leak");
    $age = (int) ($chq("SELECT dateDiff('second', max(occurred_at), now()) AS d FROM events")[0]['d'] ?? 99999);
    check('время перенесено в UTC верно: последнее событие было меньше двух минут назад', $age >= -5 && $age < 120, "разница $age с");
    check('повторный перенос ничего не делает: exportAll() вернул 0, дублей нет (отметка — max(id) в ClickHouse)', $exportAll() === 0 && $chCount() === $pgCount());

    passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/seed-events.php') . ' --count=12000 --days=30 --clear > ' . $devNull);   // сразу в PostgreSQL, минуя Events::log
    $before = $chCount();
    $missing = $pgCount() - $before;
    $moved = $exportAll();
    check('большой журнал переносится пачками по export_batch (5000) и полностью', $moved === $missing && $missing > 12000 && $chCount() === $pgCount(),
        "перенесено $moved из $missing; PostgreSQL " . $pgCount() . ', ClickHouse ' . $chCount());
    $dups = (int) ($chq('SELECT count() - uniqExact(id) AS d FROM events')[0]['d'] ?? -1);
    check('в ClickHouse нет повторяющихся номеров событий', $dups === 0, "повторов: $dups");
    $daily = (int) ($chq('SELECT sum(total) AS n FROM events_daily')[0]['n'] ?? -1);
    check('материализованное представление посчитало дневные итоги сразу при вставке: sum(total) = числу событий', $daily === $chCount(), "events_daily $daily, events " . $chCount());

    Queue::redis()->set('export:lock', 'другой воркер', ['ex' => 60]);
    $locked = false;
    try {
        (new App\Jobs\EventsExportJob())->handle([], 'testjob00000014', 1);
    } catch (RuntimeException $e) {
        $locked = true;
    }
    Queue::redis()->del('export:lock');
    check('пока export:lock занят другим воркером, задача не выгружает, а просит повторить позже', $locked);

    Queue::flush();
    Queue::redis()->del('export:scheduled', 'export:lock');
    Queue::push('events_export', []);
    $log = runWorker('default', ['CLICKHOUSE_PORT' => '1']);       // воркер, который не видит ClickHouse
    check('ClickHouse недоступен: задача не падает и не уходит в «мёртвые», события дозагрузятся позже',
        Queue::stats()['dead'] === 0 && Queue::stats()['waiting'] === 0 && str_contains($log, 'отложена'), json_encode(Queue::stats()) . ' ' . substr($log, -160));

    // ---------------------------------------------------------------------
    section('22. Аналитические запросы в ClickHouse (sql/clickhouse-analytics.sql)');
    // ---------------------------------------------------------------------
    passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/reset-db.php') . ' > ' . $devNull);
    passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/seed-events.php') . ' --count=6000 --days=30 --clear > ' . $devNull);
    passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/seed-search-events.php') . ' --count=800 --days=30 > ' . $devNull);
    $exportAll();
    $out = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/analytics-ch.php') . ' --json 2>&1');
    $ch = json_decode($out, true);
    check('bin/analytics-ch.php --json вернул десять запросов (0–9)', is_array($ch) && count($ch) === 10, substr($out, 0, 160));
    $ch = is_array($ch) ? $ch : [];
    $qq = function (int $n) use ($ch): ?array {
        foreach ($ch as $title => $result) {
            if (str_starts_with($title, "$n. ")) {
                return $result;
            }
        }
        return null;
    };
    check('все запросы выполняются без ошибок', count(array_filter(range(0, 9), fn($n) => $qq($n) === null)) === 0,
        'с ошибкой: ' . implode(', ', array_filter(range(0, 9), fn($n) => $qq($n) === null)));
    $pg = fn(string $sql): array => $db->query($sql)->fetchAll();
    $total = $pgCount();

    $byType = $qq(1) ?? [];
    $pgTypes = array_column($pg('SELECT type, COUNT(*) AS n FROM events GROUP BY type'), 'n', 'type');
    $chTypes = array_column($byType, 'total', 'type');
    ksort($pgTypes);
    ksort($chTypes);
    $desc = array_column($byType, 'total');
    $sorted = $desc;
    rsort($sorted);
    check('1. по типам: числа совпадают с PostgreSQL, от частых к редким', $byType !== [] && $pgTypes == $chTypes && $desc === $sorted, json_encode(array_slice($byType, 0, 3)));

    $days = $qq(2) ?? [];
    $dates = array_column($days, 'day');
    $datesSorted = $dates;
    sort($datesSorted);
    $ts = time() - 14 * 86400;
    $pgDays = (int) $db->query("SELECT COUNT(*) FROM events WHERE occurred_at >= to_timestamp($ts)")->fetchColumn();
    check('2. по дням за 14 дней: сумма совпадает с PostgreSQL (допуск 2 на границе), даты по возрастанию',
        $days !== [] && abs(array_sum(array_column($days, 'total')) - $pgDays) <= 2 && $dates === $datesSorted && count($days) <= 15, 'сумма ' . array_sum(array_column($days, 'total')) . ", в PostgreSQL $pgDays");

    $top = $qq(3) ?? [];
    $pgTop = $pg('SELECT u.name, COUNT(*) AS n FROM events e JOIN users u ON u.id = e.user_id GROUP BY u.id, u.name ORDER BY n DESC LIMIT 1')[0] ?? [];
    check('3. самые активные: не больше пяти, первый — тот же сотрудник с тем же числом действий, что в PostgreSQL (регистратор)',
        $top !== [] && count($top) <= 5 && ($top[0]['name'] ?? '') === ($pgTop['name'] ?? '?') && (int) ($top[0]['actions'] ?? -1) === (int) ($pgTop['n'] ?? -2) && ($top[0]['role'] ?? '') === 'registrar',
        json_encode($top[0] ?? [], JSON_UNESCAPED_UNICODE));

    $cat = $qq(4) ?? [];
    $ts7 = time() - 7 * 86400;
    $pgCat = array_column($pg("SELECT category, COUNT(*) AS n FROM events WHERE occurred_at >= to_timestamp($ts7) GROUP BY category"), 'n', 'category');
    $chCat = array_column($cat, 'total', 'category');
    $near = $pgCat !== [] && count($chCat) === count($pgCat) && count(array_filter($pgCat, fn($n, $c) => abs($n - ($chCat[$c] ?? -99)) <= 2, ARRAY_FILTER_USE_BOTH)) === count($pgCat);
    check('4. категории за 7 дней: числа совпадают с PostgreSQL, доли в сумме около 100 %', $near && abs(array_sum(array_column($cat, 'percent')) - 100) < 0.5, json_encode($cat, JSON_UNESCAPED_UNICODE));

    $hours = $qq(5) ?? [];
    $hh = array_column($hours, 'hour');
    $hs = $hh;
    sort($hs);
    $peak = (int) ($hours[array_search(max(array_column($hours, 'total') ?: [0]), array_column($hours, 'total'))]['hour'] ?? -1);
    check('5. часы пик: сумма равна числу событий, часы по возрастанию, пик — утром (10–11) или вечером (17–18) по Москве',
        $hours !== [] && array_sum(array_column($hours, 'total')) === $total && $hh === $hs && in_array($peak, [10, 11, 17, 18], true), "пик в $peak ч");

    $err = $qq(0) ?? [];
    check('0. доля ошибок по дням — от 0 до 100 %, есть день «аварии» с заметно большей долей',
        $err !== [] && count(array_filter($err, fn($x) => $x['error_percent'] < 0 || $x['error_percent'] > 100)) === 0 && max(array_column($err, 'error_percent')) > 2 * min(array_column($err, 'error_percent')));
    $s6 = $qq(6) ?? [];
    $pgVac = (int) $db->query("SELECT COUNT(*) FROM events WHERE type = 'search' AND details->>'q' = 'вакцинация'")->fetchColumn();
    check('6. поисковые запросы: самый частый — «вакцинация», число совпадает с PostgreSQL', ($s6[0]['query'] ?? '') === 'вакцинация' && (int) ($s6[0]['searches'] ?? -1) === $pgVac, json_encode($s6[0] ?? [], JSON_UNESCAPED_UNICODE));

    $w = $qq(7) ?? [];
    $pgCreated = (int) $db->query("SELECT COUNT(*) FROM events WHERE type = 'appointment_created'")->fetchColumn();
    $byDow = array_column($w, 'created_per_day', 'weekday');
    check('7. приёмы по дням недели (из events_daily): записей столько же, сколько в PostgreSQL; в воскресенье записывают меньше всего',
        count($w) === 7 && array_sum(array_column($w, 'created')) === $pgCreated && ($byDow[7] ?? 999) === min($byDow), json_encode($w));
    $roles = array_column($qq(8) ?? [], 'staff', 'role');
    check('8. роли (из events_daily, uniqMerge): 2 регистратора и 3 врача', ($roles['registrar'] ?? 0) === 2 && ($roles['doctor'] ?? 0) === 3, json_encode($roles, JSON_UNESCAPED_UNICODE));
    $sec = $qq(9) ?? [];
    $brute = array_values(array_filter($sec, fn($r) => !str_starts_with($r['ip'], '192.168.')))[0] ?? [];
    check('9. безопасность: найден чужой адрес с ночным подбором пароля (не из сети клиники)', ($brute['failed'] ?? 0) >= 50 && preg_match('/^[0-5](,[0-5])*$/', (string) ($brute['hours'] ?? '')) === 1,
        json_encode($brute, JSON_UNESCAPED_UNICODE));

    // ---------------------------------------------------------------------
    section('23. Grafana: источник данных и информационная панель');
    // ---------------------------------------------------------------------
    $dashFile = $root . '/grafana/dashboards/events.json';
    $dash = is_file($dashFile) ? json_decode((string) file_get_contents($dashFile), true) : null;
    check('grafana/dashboards/events.json — корректный JSON панели с постоянным uid', is_array($dash) && isset($dash['panels']) && ($dash['uid'] ?? '') !== '');
    $panels = [];
    foreach (($dash['panels'] ?? []) as $p) {
        foreach (($p['type'] ?? '') === 'row' ? ($p['panels'] ?? []) : [$p] as $inner) {
            $panels[] = $inner;
        }
    }
    $types = array_unique(array_column($panels, 'type'));
    $needed = ['barchart' => 'столбчатая диаграмма', 'timeseries' => 'линейный график', 'piechart' => 'круговая диаграмма', 'table' => 'таблица'];
    $missing = array_values(array_diff_key($needed, array_flip($types)));
    check('на панели есть столбчатая диаграмма, линейный график, круговая диаграмма и таблица', $missing === [], 'не хватает: ' . implode(', ', $missing));
    $queries = [];
    foreach ($panels as $p) {
        foreach (($p['targets'] ?? []) as $tg) {
            if (!empty($tg['rawSql'])) {
                $queries[] = ['panel' => $p['title'] ?? '?', 'target' => $tg];
            }
        }
    }
    $okDs = $queries !== [] && count(array_filter($queries, fn($q) => ($q['target']['datasource']['uid'] ?? '') === 'clickhouse-events' && stripos($q['target']['rawSql'], 'events') !== false)) === count($queries);
    check('у каждой визуализации свой SQL к events / events_daily и источник clickhouse-events', $okDs && count($queries) >= 4, 'запросов: ' . count($queries));
    check('все запросы привязаны к периоду панели ($__timeFilter)', $queries !== [] && count(array_filter($queries, fn($q) => str_contains($q['target']['rawSql'], '$__timeFilter('))) === count($queries));

    $grafana = 'http://127.0.0.1:' . (getenv('GRAFANA_PORT') ?: '3000');
    $gcall = function (string $method, string $path, ?array $body = null) use ($grafana): array {
        $ctx = stream_context_create(['http' => ['method' => $method, 'timeout' => 20, 'ignore_errors' => true,
            'header' => 'Authorization: Basic ' . base64_encode('admin:admin') . "\r\nContent-Type: application/json", 'content' => $body === null ? '' : json_encode($body)]]);
        $text = @file_get_contents($grafana . $path, false, $ctx);
        return ['ok' => $text !== false, 'json' => $text === false ? null : json_decode($text, true)];
    };
    if (!$gcall('GET', '/api/health')['ok']) {
        echo "  ----  Grafana не запущена ($grafana): живая проверка пропущена (docker compose up -d grafana)\n";
    } else {
        $h = $gcall('POST', '/api/datasources/uid/clickhouse-events/health');
        check('Grafana: источник данных ClickHouse создан автоматически (provisioning) и работает', ($h['json']['status'] ?? '') === 'OK', json_encode($h['json'], JSON_UNESCAPED_UNICODE));
        $loaded = $gcall('GET', '/api/dashboards/uid/' . ($dash['uid'] ?? ''));
        check('Grafana загрузила панель из файла', ($loaded['json']['dashboard']['title'] ?? '') === ($dash['title'] ?? '?'));
        $failedPanels = [];
        foreach ($queries as $q) {
            $r = $gcall('POST', '/api/ds/query', ['queries' => [$q['target'] + ['intervalMs' => 3600000, 'maxDataPoints' => 500]], 'from' => 'now-30d', 'to' => 'now']);
            $res = $r['json']['results']['A'] ?? [];
            if (!$r['ok'] || isset($res['error']) || empty($res['frames'][0]['data']['values'][0])) {
                $failedPanels[] = $q['panel'];
            }
        }
        check('Grafana выполняет запросы всех ' . count($queries) . ' панелей и получает данные', $failedPanels === [], 'без данных или с ошибкой: ' . implode('; ', $failedPanels));
    }

    // ---------------------------------------------------------------------
    section('24. Свои проверки аналитики');
    // ---------------------------------------------------------------------
    passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/reset-db.php') . ' > ' . $devNull);
    $registrar = login('registrar@vet.example');
    Queue::flush();
    Queue::redis()->del('export:scheduled', 'export:lock');
    $created = call('POST', '/api/appointments', ['animal_id' => 3, 'doctor_id' => 2, 'title' => 'Сквозная проверка аналитики', 'date' => '2026-12-21T12:00'], $registrar);
    $newId = $created['json']['id'] ?? 0;
    call('GET', '/api/search?q=' . rawurlencode('сквозная'), null, $registrar, null, ['X-Search-Mode: postgres']);
    runWorker();
    $n = (int) ($chq("SELECT count() AS n FROM events WHERE type = 'appointment_created' AND entity_id = {id:UInt32}", ['id' => $newId])[0]['n'] ?? 0);
    check('сквозная проверка: приём, созданный в приложении, через очередь и воркер оказался в ClickHouse', $newId > 0 && $n === 1, "строк: $n");
    $s = $chq("SELECT JSONExtractString(details, 'q') AS q, JSONExtractString(details, 'engine') AS engine FROM events WHERE type = 'search' ORDER BY id DESC LIMIT 1")[0] ?? [];
    check('поисковый запрос тоже доехал: в details текст запроса и движок (postgres — запасной поиск)', ($s['q'] ?? '') === 'сквозная' && ($s['engine'] ?? '') === 'postgres', json_encode($s, JSON_UNESCAPED_UNICODE));
    check('по одному событию — одна строка в дневных итогах этого дня (представление сработало на вставке воркера)',
        (int) ($chq("SELECT sum(total) AS n FROM events_daily WHERE day = today() AND type = 'appointment_created'")[0]['n'] ?? 0) === 1);

    Queue::flush();
    Queue::redis()->del('export:scheduled');
    shell_exec('CLICKHOUSE_ENABLED=0 ' . escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg(
        'define("BASE_PATH", ' . var_export($root, true) . '); define("APP_PATH", BASE_PATH . "/app"); require APP_PATH . "/autoload.php"; require APP_PATH . "/helpers.php";'
        . ' App\Core\Events::log("report_built", "проверка выключенной выгрузки");'));
    check('CLICKHOUSE_ENABLED=0: событие записывается в PostgreSQL, а задача выгрузки не ставится', $queued('events_export') === 0
        && (int) $db->query("SELECT COUNT(*) FROM events WHERE description = 'проверка выключенной выгрузки'")->fetchColumn() === 1);

    Queue::flush();
    Queue::redis()->del('export:scheduled', 'export:lock');
    passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/seed-search-events.php') . ' --count=300 --days=7 > ' . $devNull);
    $chx('TRUNCATE TABLE events');                                  // «ClickHouse потерял данные»: отметка max(id) = 0
    $chx('TRUNCATE TABLE events_daily');
    $moved = $exportAll();
    check('восстановление после потери копии: exportAll() с нуля переносит весь журнал без пропусков', $moved === $pgCount() && $chCount() === $pgCount(), "перенесено $moved из " . $pgCount());

    // Сравнение скорости на одних и тех же данных (небольшой объём, чтобы тест шёл быстро)
    passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/seed-clickhouse.php') . ' --count=300000 > ' . $devNull, $c1);
    passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/load-bigevents.php') . ' --count=300000 > ' . $devNull, $c2);
    $pgBig = $pg('SELECT type, COUNT(*) AS n FROM events_big GROUP BY type');
    $chBig = $chq('SELECT type, count() AS n FROM events_big GROUP BY type');
    check('events_big создана в обеих базах: по 300 000 строк, одинаковые 11 типов событий',
        $c1 === 0 && $c2 === 0 && array_sum(array_column($pgBig, 'n')) === 300000 && array_sum(array_column($chBig, 'n')) === 300000
        && count($pgBig) === 11 && array_diff(array_column($pgBig, 'type'), array_column($chBig, 'type')) === []);
    $out = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/benchmark-ch.php') . ' --n=1 2>&1');
    check('bin/benchmark-ch.php печатает таблицу сравнения из 6 запросов и место на диске', substr_count($out, "\n| ") === 7 && str_contains($out, 'Место на диске'), substr($out, 0, 200));
    $chx('DROP TABLE IF EXISTS events_big');
    $db->exec('DROP TABLE IF EXISTS events_big');
}
}

// ---------------------------------------------------------------------
echo "\nИтого: $passed прошло, $failed не прошло\n";
passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/reset-db.php') . ' > ' . $devNull);   // убираем за собой
exit($failed === 0 ? 0 : 1);
