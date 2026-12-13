<?php
// bin/seed-clickhouse.php — создаёт в ClickHouse большую таблицу events_big с миллионами строк для сравнения скорости.
//
// Зачем: на 20 000 событиях любая база отвечает мгновенно. Разница между PostgreSQL и ClickHouse видна на миллионах строк.
// Данные генерирует сам ClickHouse запросом INSERT ... SELECT ... FROM numbers(N): numbers(N) — «таблица» из чисел 0..N-1, а остальное
// считается из них. Миллион строк создаётся за секунды: данные не пересылаются по сети.
// Те же данные (по форме) создаёт в PostgreSQL скрипт bin/load-bigevents.php; сравнивает их bin/benchmark-ch.php.
//
// Запуск:  php bin/seed-clickhouse.php                 # 5 000 000 строк
//          php bin/seed-clickhouse.php --count=10000000
// Структура: журнал «сети ветклиник» за 90 дней, 500 сотрудников (одни активные, другие почти нет), 11 типов событий с разной частотой.

declare(strict_types=1);

define('BASE_PATH', dirname(__DIR__));
define('APP_PATH', BASE_PATH . '/app');
require APP_PATH . '/autoload.php';
require APP_PATH . '/helpers.php';

use App\Core\ClickHouse;

$count = max(1000, (int) (getopt('', ['count::'])['count'] ?? 5000000));
$chunk = 1000000;

try {
    ClickHouse::execute('DROP TABLE IF EXISTS events_big');
    ClickHouse::execute(
        'CREATE TABLE events_big (
            id UInt64, occurred_at DateTime, type LowCardinality(String), user_id UInt32, duration_ms UInt32
         ) ENGINE = MergeTree PARTITION BY toYYYYMM(occurred_at) ORDER BY (toDate(occurred_at), type, id)'
    );
    $start = microtime(true);
    for ($from = 0; $from < $count; $from += $chunk) {
        $to = min($from + $chunk, $count);
        ClickHouse::execute(
            "INSERT INTO events_big
             SELECT number + 1 AS id,
                    now() - toIntervalSecond(rand() % 7776000) AS occurred_at,
                    multiIf(r < 30, 'appointment_updated', r < 48, 'appointment_created', r < 60, 'login', r < 68, 'logout', r < 83, 'search',
                            r < 88, 'notification_sent', r < 92, 'animal_created', r < 95, 'owner_created', r < 98, 'login_failed',
                            r < 99, 'server_error', 'report_requested') AS type,
                    toUInt32(1 + floor(500 * pow(rand() / 4294967295, 2))) AS user_id,
                    toUInt32(5 + floor(200 * pow(rand() / 4294967295, 3))) AS duration_ms
             FROM (SELECT number, rand() % 100 AS r FROM numbers($from, " . ($to - $from) . ')) AS t'
        );
        printf("создано строк: %d из %d\n", $to, $count);
    }
    $size = ClickHouse::query("SELECT formatReadableSize(sum(bytes_on_disk)) AS disk, formatReadableSize(sum(data_uncompressed_bytes)) AS raw FROM system.parts WHERE database = currentDatabase() AND table = 'events_big' AND active")[0];
    printf("готово за %.1f с. На диске %s (без сжатия было бы %s)\n", microtime(true) - $start, $size['disk'], $size['raw']);
} catch (Throwable $e) {
    fwrite(STDERR, 'Не получилось: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
