<?php
// bin/load-bigevents.php — создаёт в PostgreSQL таблицу events_big с миллионами строк, такую же по форме, как в ClickHouse:
// журнал «сети ветклиник» за 90 дней, 500 сотрудников, 11 типов событий с разной частотой (как в bin/seed-clickhouse.php).
// Нужна для честного сравнения: bin/benchmark-ch.php гоняет одинаковые запросы в PostgreSQL и в ClickHouse.
// Запуск:  php bin/load-bigevents.php                 # 5 000 000 строк (займёт около минуты)
//          php bin/load-bigevents.php --count=10000000
// Таблица events_big лежит рядом с обычными таблицами приложения и удаляется командой DROP TABLE events_big (php bin/reset-db.php её тоже удалит).

declare(strict_types=1);

define('BASE_PATH', dirname(__DIR__));
define('APP_PATH', BASE_PATH . '/app');
require APP_PATH . '/autoload.php';
require APP_PATH . '/helpers.php';

$count = max(1000, (int) (getopt('', ['count::'])['count'] ?? 5000000));
$chunk = 500000;

$pdo = App\Core\Database::connection();
$pdo->exec('DROP TABLE IF EXISTS events_big');
$pdo->exec('CREATE TABLE events_big (id BIGINT PRIMARY KEY, occurred_at TIMESTAMP NOT NULL, type VARCHAR(30) NOT NULL, user_id INTEGER NOT NULL, duration_ms INTEGER NOT NULL)');
$start = microtime(true);
for ($from = 1; $from <= $count; $from += $chunk) {
    $to = min($from + $chunk - 1, $count);
    $pdo->exec(
        "INSERT INTO events_big
         SELECT s.i,
                now() - random() * interval '90 days',
                CASE WHEN s.r < 30 THEN 'appointment_updated' WHEN s.r < 48 THEN 'appointment_created' WHEN s.r < 60 THEN 'login'
                     WHEN s.r < 68 THEN 'logout' WHEN s.r < 83 THEN 'search' WHEN s.r < 88 THEN 'notification_sent'
                     WHEN s.r < 92 THEN 'animal_created' WHEN s.r < 95 THEN 'owner_created' WHEN s.r < 98 THEN 'login_failed'
                     WHEN s.r < 99 THEN 'server_error' ELSE 'report_requested' END,
                1 + floor(500 * power(random(), 2))::int,
                5 + floor(200 * power(random(), 3))::int
         FROM (SELECT i, floor(random() * 100) AS r FROM generate_series($from, $to) AS i) AS s"
    );
    printf("создано строк: %d из %d\n", $to, $count);
}
$pdo->exec('CREATE INDEX events_big_time ON events_big (occurred_at)');     // как в рабочей системе: индекс по времени
$pdo->exec('ANALYZE events_big');
$size = $pdo->query("SELECT pg_size_pretty(pg_total_relation_size('events_big'))")->fetchColumn();
printf("готово за %.1f с. Таблица вместе с индексами занимает %s\n", microtime(true) - $start, $size);
