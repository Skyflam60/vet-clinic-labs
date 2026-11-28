<?php
// bin/events-explain.php — зачем журналу индексы: время запроса «события типа X за период» с разными индексами.
//
//     php bin/seed-events.php --count=200000 --days=90    # сначала журнал побольше
//     php bin/events-explain.php
//
// Индексы удаляются внутри транзакции и возвращаются откатом (ROLLBACK): в PostgreSQL DROP INDEX тоже транзакционный,
// поэтому база после скрипта та же. Каждый вариант выполняется 5 раз, в таблице — медиана времени EXPLAIN ANALYZE.

declare(strict_types=1);

define('BASE_PATH', dirname(__DIR__));
define('APP_PATH', BASE_PATH . '/app');
require APP_PATH . '/autoload.php';
require APP_PATH . '/helpers.php';

$pdo = App\Core\Database::connection();
$queries = [
    'неудачные входы за 7 дней'   => "type = 'login_failed' AND occurred_at >= now() - interval '7 days'",
    'заказы отчётов за 30 дней'  => "type = 'report_requested' AND occurred_at >= now() - interval '30 days'",
];
$variants = [
    'оба индекса (как в схеме)'         => [],
    'только (type, occurred_at)'        => ['idx_events_occurred_at'],
    'только (occurred_at)'              => ['idx_events_type_time'],
    'без индексов'                      => ['idx_events_occurred_at', 'idx_events_type_time'],
];

echo 'событий в журнале: ' . number_format((int) $pdo->query('SELECT COUNT(*) FROM events')->fetchColumn(), 0, ',', ' ') . "\n";
foreach ($queries as $title => $where) {
    $found = (int) $pdo->query("SELECT COUNT(*) FROM events WHERE $where")->fetchColumn();
    echo "\n$title (найдено $found): SELECT COUNT(*) FROM events WHERE $where\n";
    echo '  ' . mb_str_pad('индексы', 28) . mb_str_pad('план', 46) . "время, мс\n";
    foreach ($variants as $name => $drop) {
        $times = [];
        $plan = '';
        for ($i = 0; $i < 5; $i++) {
            $pdo->beginTransaction();
            foreach ($drop as $index) {
                $pdo->exec("DROP INDEX $index");
            }
            $lines = $pdo->query("EXPLAIN ANALYZE SELECT COUNT(*) FROM events WHERE $where")->fetchAll(PDO::FETCH_COLUMN);
            $pdo->rollBack();
            $text = implode("\n", $lines);
            preg_match('/Execution Time: ([\d.]+)/', $text, $m);
            $times[] = (float) $m[1];
            preg_match('/(Seq Scan|Index Only Scan using \w+|Index Scan using \w+|Bitmap Index Scan on \w+)/', $text, $p);
            $plan = $p[1] ?? '?';
        }
        sort($times);
        echo '  ' . mb_str_pad($name, 28) . mb_str_pad($plan, 46) . sprintf('%9.2f', $times[2]) . "\n";
    }
}
