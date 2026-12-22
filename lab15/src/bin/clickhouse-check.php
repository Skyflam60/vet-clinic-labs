<?php
// bin/clickhouse-check.php — проверка связи приложения с ClickHouse (ГОТОВО: менять не нужно).
// Запуск:  php bin/clickhouse-check.php      Код завершения: 0 — ClickHouse работает как нужно, 1 — есть проблема.
// Проверяет задания 1.1 (request), 1.2 (query), 2.1 (таблица) и 2.2 (insert). Если порт занят, используйте CLICKHOUSE_PORT=8124.

declare(strict_types=1);

define('BASE_PATH', dirname(__DIR__));
define('APP_PATH', BASE_PATH . '/app');
require APP_PATH . '/autoload.php';
require APP_PATH . '/helpers.php';

use App\Core\ClickHouse;

$c = config('clickhouse');
$ok = true;

try {
    $text = trim(ClickHouse::request('SELECT version()'));
    echo "ClickHouse отвечает: версия $text ({$c['url']})\n";
} catch (Throwable $e) {
    echo "ClickHouse недоступен ({$c['url']}): " . $e->getMessage() . "\n";
    echo "Проверьте: docker compose ps, docker compose up -d clickhouse, переменную CLICKHOUSE_PORT; задание 1.1 в app/Core/ClickHouse.php.\n";
    exit(1);
}

$rows = ClickHouse::query('SELECT 1 + 1 AS two');
$two = $rows[0]['two'] ?? null;
echo 'проверочный запрос SELECT 1 + 1 вернул ' . ($two === null ? '(ничего: задание 1.2 не выполнено)' : $two) . "\n";
$ok = $ok && $two === 2;

try {
    $table = ClickHouse::query("SELECT engine, partition_key, sorting_key FROM system.tables WHERE database = {db:String} AND name = 'events'", ['db' => $c['database']]);
    if ($table === []) {
        echo "таблицы events нет: выполните php bin/clickhouse-init.php\n";
        $ok = false;
    } else {
        $t = $table[0];
        $count = ClickHouse::query('SELECT count() AS n FROM events')[0]['n'] ?? '?';
        echo "таблица events: движок {$t['engine']}, ключ раздела «{$t['partition_key']}», порядок «{$t['sorting_key']}», строк: $count\n";
        $ok = $ok && $t['engine'] === 'MergeTree';
        if ($t['engine'] !== 'MergeTree') {
            echo "  (движок должен быть MergeTree: задание 2.1 в sql/clickhouse-schema.sql, затем php bin/clickhouse-init.php --recreate)\n";
        }
    }

    // Пробная вставка во временную таблицу: проверяет метод insert (задание 2.2); таблица сразу удаляется
    ClickHouse::execute('DROP TABLE IF EXISTS check_tmp');
    ClickHouse::execute('CREATE TABLE check_tmp (id UInt32, name String) ENGINE = Memory');
    $inserted = ClickHouse::insert('check_tmp', [['id' => 1, 'name' => 'раз'], ['id' => 2, 'name' => 'два']]);
    $read = ClickHouse::query('SELECT count() AS n FROM check_tmp')[0]['n'] ?? 0;
    ClickHouse::execute('DROP TABLE check_tmp');
    echo "тестовая вставка: $inserted " . ($inserted === 2 ? 'строки' : 'строк (задание 2.2 не выполнено?)') . ", прочитано $read\n";
    $ok = $ok && $inserted === 2 && $read === 2;
} catch (Throwable $e) {
    echo 'Ошибка: ' . $e->getMessage() . "\n";
    $ok = false;
}

echo $ok ? "ClickHouse готов к работе.\n" : "Есть проблемы: проверьте задания 1.1, 1.2, 2.1, 2.2.\n";
exit($ok ? 0 : 1);
