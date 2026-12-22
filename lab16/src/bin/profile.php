<?php
// bin/profile.php — профилирование: сколько времени занимают основные запросы API и что говорит PostgreSQL про свои запросы (лабораторная работа №16).
//
// Профилирование — это измерение: где система тратит время. Без измерений оптимизировать нельзя: «тормозит, наверное, база» чаще всего неправда.
//
// Запуск (сервер приложения должен работать: php -S localhost:8000 -t public):
//     php bin/profile.php                       # время ответа основных запросов API: 20 запросов на сценарий
//     php bin/profile.php --n=50                # больше запросов
//     php bin/profile.php --explain             # ещё и планы запросов PostgreSQL: где база просматривает таблицу целиком (Seq Scan)
//     php bin/profile.php --url=http://localhost:8080
// Лучше всего профилировать на большой базе: php bin/load-bigdata.php (500 тысяч задач; загрузка занимает от нескольких секунд до минуты).
// После правки и перезапуска сервера (php bin/reset-db.php, если менялась схема) запустите скрипт ещё раз и сравните цифры: это «до и после».
//
// Как читать таблицу:
//   первый   — время первого запроса (кеш пуст: самый медленный случай);   среднее и p95 — по остальным запросам (p95: 95% запросов были не медленнее);
//   сервер   — сколько времени сервер сам сообщает о себе (заголовок X-Response-Time), остальное — сеть и клиент;
//   SQL      — сколько запросов к базе выполнено (заголовок X-DB-Queries): если число большое или растёт вместе с данными, ищите «N+1»;
//   кеш      — заголовок X-Cache (HIT: из Redis, MISS: из базы).

declare(strict_types=1);

define('BASE_PATH', dirname(__DIR__));
define('APP_PATH', BASE_PATH . '/app');
require APP_PATH . '/autoload.php';
require APP_PATH . '/helpers.php';

$options = getopt('', ['url::', 'n::', 'explain']);
$base = rtrim((string) ($options['url'] ?? 'http://localhost:8000'), '/');
$n = max(3, (int) ($options['n'] ?? 20));

// ---------------------------------------------------------------------
// Инструменты (ГОТОВО)
// ---------------------------------------------------------------------

// Один запрос. Возвращает ['ms' => время в миллисекундах, 'status' => код, 'headers' => [...], 'body' => тело ответа]
function request(string $method, string $url, ?string $token, ?array $body = null): array
{
    $headers = ['Accept: application/json', 'Content-Type: application/json'];
    if ($token !== null) {
        $headers[] = 'Authorization: Bearer ' . $token;
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 60,
        CURLOPT_POSTFIELDS => $body === null ? null : json_encode($body, JSON_UNESCAPED_UNICODE),
    ]);
    $start = hrtime(true);
    $response = curl_exec($ch);
    $ms = (hrtime(true) - $start) / 1e6;
    if ($response === false) {
        fwrite(STDERR, "Не удалось подключиться к $url. Запущен ли сервер?\n");
        exit(2);
    }
    $head = substr($response, 0, curl_getinfo($ch, CURLINFO_HEADER_SIZE));
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $parsed = [];
    foreach (explode("\n", $head) as $line) {
        if (str_contains($line, ':')) {
            [$name, $value] = explode(':', $line, 2);
            $parsed[strtolower(trim($name))] = trim($value);
        }
    }
    return ['ms' => $ms, 'status' => $status, 'headers' => $parsed, 'body' => substr($response, strlen($head))];
}

// Статистика по списку времён (миллисекунды): ['avg' => среднее, 'p95' => значение, медленнее которого только 5% запросов, 'max' => самое долгое]
function stats(array $times): array
{
    sort($times);
    $count = count($times);
    return [
        'avg' => array_sum($times) / $count,
        'p95' => $times[(int) min($count - 1, floor(0.95 * $count))],   // элемент на 95-й позиции отсортированного списка
        'max' => $times[$count - 1],
    ];
}

function fmt(float $ms): string
{
    return $ms >= 100 ? number_format($ms, 0, ',', '') : number_format($ms, 1, ',', '');
}

// Строка фиксированной ширины (в символах, а не в байтах: русские буквы занимают по два байта)
function pad(string $text, int $width): string
{
    return $text . str_repeat(' ', max(0, $width - (int) preg_match_all('/./u', $text)));
}

// ---------------------------------------------------------------------
// Время ответа API
// ---------------------------------------------------------------------

$login = request('POST', $base . '/api/auth/login', null, ['email' => 'anna@example.com', 'password' => '123456']);
$token = $login['status'] === 200 ? (json_decode($login['body'], true)['token'] ?? null) : null;
if ($token === null) {
    fwrite(STDERR, "Не удалось войти под anna@example.com. Запущен ли сервер ($base) и создана ли база (php bin/init-db.php)?\n");
    exit(2);
}

// Сценарии: что именно измеряем (название, адрес). Все запросы только читают данные.
$scenarios = [
    ['Кто я (проверка входа)',             '/api/auth/me'],
    ['Список проектов',                    '/api/projects'],
    ['Список задач (новые сверху)',        '/api/tasks?sort=-id'],
    ['Задачи по статусу, по сроку',        '/api/tasks?status=in_progress&sort=due_date'],
    ['Поиск по части названия (список)',   '/api/tasks?q=' . rawurlencode('отчёт')],
    ['Полнотекстовый поиск (/api/search)', '/api/search?q=' . rawurlencode('отчёт')],
    ['Задачи проекта 1',                   '/api/projects/1/tasks'],
    ['Отчёт по проектам',                  '/api/reports/summary'],
    ['Журнал событий (50 записей)',        '/api/events?limit=50'],
    ['Свои уведомления',                   '/api/notifications'],
];

$probe = request('GET', $base . '/api/tasks?limit=1', $token);
echo "Сервер: $base. Запросов на сценарий: $n. Задач в базе: " . ($probe['headers']['x-total-count'] ?? '?') . ".\n";
if ((int) ($probe['headers']['x-total-count'] ?? 0) < 100000) {
    echo "Данных мало: проблемы с индексами и выборкой всех строк почти не видны. Загрузите большие данные: php bin/load-bigdata.php\n";
}
echo "\n";
echo pad('Сценарий', 38) . pad('первый', 9) . pad('среднее', 9) . pad('p95', 9) . pad('сервер', 9) . pad('SQL', 5) . "кеш\n";
echo str_repeat('-', 38 + 9 * 4 + 5 + 5) . "\n";
foreach ($scenarios as [$name, $path]) {
    $first = request('GET', $base . $path, $token);
    $times = [];
    $last = $first;
    for ($i = 0; $i < $n; $i++) {
        $last = request('GET', $base . $path, $token);
        $times[] = $last['ms'];
    }
    $s = stats($times);
    $server = $last['headers']['x-response-time'] ?? '-';
    echo pad($name, 38) . pad(fmt($first['ms']), 9) . pad(fmt($s['avg']), 9) . pad(fmt($s['p95']), 9)
        . pad(str_replace(' ms', '', $server), 9) . pad($last['headers']['x-db-queries'] ?? '-', 5) . ($last['headers']['x-cache'] ?? '-')
        . ($last['status'] !== 200 ? "   (код {$last['status']})" : '') . "\n";
}
echo "\nВремя в миллисекундах. «сервер» и «SQL» видны, если выполнено задание 3.1 (заголовки X-Response-Time и X-DB-Queries).\n";

// ---------------------------------------------------------------------
// Планы запросов PostgreSQL
// ---------------------------------------------------------------------

if (!isset($options['explain'])) {
    echo "Планы запросов PostgreSQL: php bin/profile.php --explain\n";
    exit(0);
}

// Запросы, за которыми стоит следить. EXPLAIN (ANALYZE) выполняет запрос по-настоящему и показывает, как база его выполнила.
$queries = [
    ['Поиск по части названия (ILIKE)',    'tasks',           "SELECT id, title FROM tasks WHERE title ILIKE '%отчёт%' ORDER BY id LIMIT 100"],
    ['Сортировка списка по сроку',         'tasks',           'SELECT id FROM tasks ORDER BY due_date, id LIMIT 100'],
    ['Задачи проекта (по номеру проекта)', 'tasks',           'SELECT id FROM tasks WHERE project_id = 7 ORDER BY id LIMIT 100'],
    ['Просроченные токены (при входе)',    'auth_tokens',     'SELECT COUNT(*) FROM auth_tokens WHERE expires_at < now()'],
    ['События одного участника',           'events',          'SELECT id FROM events WHERE user_id = 1 ORDER BY occurred_at DESC LIMIT 50'],
    ['Заявки на отчёт участника',          'report_requests', 'SELECT id FROM report_requests WHERE user_id = 1'],
    ['AI-задачи участника',                'ai_jobs',         'SELECT id FROM ai_jobs WHERE user_id = 1'],
];
$pdo = App\Core\Database::connection();
echo "\nПланы запросов PostgreSQL. «Seq Scan» — база просматривает таблицу ЦЕЛИКОМ; на больших таблицах это признак отсутствия индекса.\n";
echo "(таблицы меньше 1000 строк база просматривает целиком всегда: это нормально, загрузите большие данные: php bin/load-bigdata.php)\n\n";
$problems = 0;
foreach ($queries as [$name, $table, $sql]) {
    $rows = (int) $pdo->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn();   // сколько строк в таблице (имя таблицы берётся из списка выше)
    $plan = $pdo->query('EXPLAIN (ANALYZE, COSTS OFF, TIMING OFF) ' . $sql)->fetchAll(PDO::FETCH_COLUMN);
    $seq = false;
    $time = '?';
    foreach ($plan as $line) {
        if (preg_match('/Seq Scan on ' . $table . '\b/', $line)) {
            $seq = true;
        }
        if (preg_match('/Execution Time: ([\d.]+) ms/', $line, $m)) {
            $time = $m[1];
        }
    }
    $big = (int) $rows >= 1000;
    $mark = $seq && $big ? "\033[31m⚠ Seq Scan на таблице $table (строк: $rows)\033[0m" : ($seq ? "Seq Scan (таблица маленькая: строк $rows)" : "\033[32m✔ индекс\033[0m");
    $problems += $seq && $big ? 1 : 0;
    echo pad($name, 38) . pad($time . ' мс', 12) . $mark . "\n";
}
echo $problems === 0 ? "\nНа больших таблицах «Seq Scan» не найден.\n" : "\nНайдено мест с «Seq Scan» на больших таблицах: $problems. Подробнее: EXPLAIN (ANALYZE) запрос в psql; решение: sql/schema.sql (задание 3.5).\n";
