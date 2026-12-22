<?php
// bin/analytics-ch.php — выполняет SQL-запросы из sql/clickhouse-analytics.sql в ClickHouse и печатает результаты таблицами (ГОТОВО: менять не нужно).
// Запуск:  php bin/analytics-ch.php                # все запросы
//          php bin/analytics-ch.php --only=3       # один запрос по номеру
//          php bin/analytics-ch.php --json         # результат в формате JSON (для тестов и других программ)
// Файл sql/clickhouse-analytics.sql разбит на запросы строками вида «-- @query название»; строки-комментарии внутри запроса пропускаются.
// Код завершения: 0 — все запросы выполнены, 1 — какой-то запрос не написан (в нём остался TODO) или упал (в выводе будет написано, какой).

declare(strict_types=1);

define('BASE_PATH', dirname(__DIR__));
define('APP_PATH', BASE_PATH . '/app');
require APP_PATH . '/autoload.php';
require APP_PATH . '/helpers.php';

use App\Core\ClickHouse;

$o = getopt('', ['json', 'only::']);
$json = isset($o['json']);
$only = isset($o['only']) ? (string) $o['only'] : null;

// Разбираем файл на запросы
$queries = [];
$current = null;
foreach (explode("\n", file_get_contents(BASE_PATH . '/sql/clickhouse-analytics.sql')) as $line) {
    if (preg_match('/^--\s*@query\s+(.+)$/', $line, $m)) {
        $current = trim($m[1]);
        $queries[$current] = '';
    } elseif ($current !== null && !str_starts_with(ltrim($line), '--')) {
        $queries[$current] .= $line . "\n";
    }
}

$results = [];
$problems = 0;
foreach ($queries as $title => $sql) {
    if ($only !== null && !str_starts_with($title, $only . '.')) {
        continue;
    }
    $sql = trim($sql);
    try {
        $rows = $sql === '' ? null : ClickHouse::query($sql);
    } catch (Throwable $e) {
        $results[$title] = null;
        $problems++;
        if (!$json) {
            echo "\n$title\n  ОШИБКА: " . trim(explode("\n", $e->getMessage())[0]) . "\n";
        }
        continue;
    }
    if ($rows === null || (count($rows) === 1 && isset($rows[0]['todo']))) {      // запрос не написан: пусто или заглушка SELECT 'TODO ...'
        $results[$title] = null;
        $problems++;
        if (!$json) {
            echo "\n$title\n  (запрос не написан: найдите TODO под этим заголовком в sql/clickhouse-analytics.sql)\n";
        }
        continue;
    }
    $results[$title] = $rows;
    if ($json) {
        continue;
    }
    echo "\n$title\n";
    if ($rows === []) {
        echo "  (пустой результат)\n";
        continue;
    }
    $columns = array_keys($rows[0]);
    $widths = [];
    foreach ($columns as $col) {
        $widths[$col] = max(mb_strlen($col), ...array_map(fn(array $r): int => mb_strlen((string) $r[$col]), $rows));
    }
    $pad = fn(string $s, int $w): string => $s . str_repeat(' ', max(0, $w - mb_strlen($s)));
    echo '  ' . implode('  ', array_map(fn($c) => $pad($c, $widths[$c]), $columns)) . "\n";
    echo '  ' . implode('  ', array_map(fn($c) => str_repeat('-', $widths[$c]), $columns)) . "\n";
    foreach ($rows as $r) {
        echo '  ' . implode('  ', array_map(fn($c) => $pad((string) $r[$c], $widths[$c]), $columns)) . "\n";
    }
}

if ($json) {
    echo json_encode($results, JSON_UNESCAPED_UNICODE);
} else {
    echo "\n" . ($problems === 0 ? 'Все запросы выполнены.' : "Не выполнено запросов: $problems.") . "\n";
}
exit($problems === 0 ? 0 : 1);
