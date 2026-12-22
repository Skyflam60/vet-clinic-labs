<?php
// bin/benchmark-ch.php — одинаковые запросы к одним и тем же по форме данным: PostgreSQL против ClickHouse (ГОТОВО: менять не нужно).
//
// Запуск (сначала создайте данные: php bin/seed-clickhouse.php и php bin/load-bigevents.php):
//     php bin/benchmark-ch.php                 # каждый запрос выполняется 3 раза, берётся среднее
//     php bin/benchmark-ch.php --n=5
// Результат печатается таблицей в формате Markdown: её можно вставить в отчёт.
// Честность сравнения: оба раза считается одно и то же по смыслу; в PostgreSQL есть первичный ключ и индекс по времени;
// измерение ClickHouse включает передачу ответа по HTTP, а PostgreSQL — передачу по сети; первый запуск каждого запроса не учитывается (прогрев).

declare(strict_types=1);

define('BASE_PATH', dirname(__DIR__));
define('APP_PATH', BASE_PATH . '/app');
require APP_PATH . '/autoload.php';
require APP_PATH . '/helpers.php';

use App\Core\ClickHouse;
use App\Core\Database;

$n = max(1, (int) (getopt('', ['n::'])['n'] ?? 3));

$queries = [
    'События по типам'                => ['SELECT type, COUNT(*) AS total FROM events_big GROUP BY type ORDER BY total DESC',
                                          'SELECT type, count() AS total FROM events_big GROUP BY type ORDER BY total DESC'],
    'События по дням (90 дней)'       => ['SELECT occurred_at::date AS day, COUNT(*) AS total FROM events_big GROUP BY day ORDER BY day',
                                          'SELECT toDate(occurred_at) AS day, count() AS total FROM events_big GROUP BY day ORDER BY day'],
    'Десять самых активных участников' => ['SELECT user_id, COUNT(*) AS n FROM events_big GROUP BY user_id ORDER BY n DESC, user_id LIMIT 10',
                                          'SELECT user_id, count() AS n FROM events_big GROUP BY user_id ORDER BY n DESC, user_id LIMIT 10'],
    'Среднее время по типам'          => ['SELECT type, ROUND(AVG(duration_ms), 1) AS avg_ms FROM events_big GROUP BY type ORDER BY type',
                                          'SELECT type, round(avg(duration_ms), 1) AS avg_ms FROM events_big GROUP BY type ORDER BY type'],
    'Часы суток за последние 7 дней'  => ["SELECT EXTRACT(HOUR FROM occurred_at)::int AS hour, COUNT(*) AS total FROM events_big WHERE occurred_at >= now() - interval '7 days' GROUP BY hour ORDER BY hour",
                                          'SELECT toHour(occurred_at) AS hour, count() AS total FROM events_big WHERE occurred_at >= now() - INTERVAL 7 DAY GROUP BY hour ORDER BY hour'],
    'Разных участников среди поисков' => ["SELECT COUNT(DISTINCT user_id) AS users FROM events_big WHERE type = 'search'",
                                          "SELECT count(DISTINCT user_id) AS users FROM events_big WHERE type = 'search'"],
];

try {
    $pdo = Database::connection();
    $rowsPg = (int) $pdo->query('SELECT COUNT(*) FROM events_big')->fetchColumn();
    $rowsCh = (int) ClickHouse::query('SELECT count() AS n FROM events_big')[0]['n'];
} catch (Throwable $e) {
    fwrite(STDERR, 'Нет данных для сравнения: ' . $e->getMessage() . "\nСоздайте их: php bin/seed-clickhouse.php и php bin/load-bigevents.php\n");
    exit(1);
}
echo "Строк в таблице events_big: PostgreSQL $rowsPg, ClickHouse $rowsCh. Повторов на запрос: $n.\n\n";

// Среднее время n выполнений в миллисекундах (первый запуск — прогрев — не учитывается)
$measure = function (callable $run) use ($n): float {
    $run();
    $times = [];
    for ($i = 0; $i < $n; $i++) {
        $start = hrtime(true);
        $run();
        $times[] = (hrtime(true) - $start) / 1e6;
    }
    return array_sum($times) / count($times);
};

echo "| Запрос | PostgreSQL, мс | ClickHouse, мс | ClickHouse быстрее |\n|--------|---------------:|---------------:|-------------------:|\n";
$rows = [];
foreach ($queries as $name => [$pgSql, $chSql]) {
    $pg = $measure(fn() => $pdo->query($pgSql)->fetchAll());
    $ch = $measure(fn() => ClickHouse::query($chSql));
    $rows[] = [$name, $pg, $ch];
    printf("| %s | %s | %s | ×%s |\n", $name, number_format($pg, 0, ',', ''), number_format($ch, $ch < 10 ? 1 : 0, ',', ''), number_format($pg / max(0.1, $ch), 1, ',', ''));
}

$sizePg = $pdo->query("SELECT pg_total_relation_size('events_big')")->fetchColumn();
$sizeCh = ClickHouse::query("SELECT sum(bytes_on_disk) AS b FROM system.parts WHERE database = currentDatabase() AND table = 'events_big' AND active")[0]['b'];
printf("\nМесто на диске: PostgreSQL %.0f МБ (с индексами), ClickHouse %.0f МБ. ClickHouse компактнее в %.1f раза.\n", $sizePg / 1048576, $sizeCh / 1048576, $sizePg / max(1, $sizeCh));
