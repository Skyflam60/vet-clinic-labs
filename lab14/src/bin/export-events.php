<?php
// bin/export-events.php — переносит события журнала ветклиники из PostgreSQL в ClickHouse без очереди.
// Запуск:  php bin/export-events.php --status     # сколько событий в PostgreSQL и сколько в ClickHouse
//          php bin/export-events.php --all        # перенести всё, что накопилось (по пачкам, с печатью хода работы)
//          php bin/export-events.php --reset      # очистить таблицу ClickHouse и перенести всё заново
// Обычно этого делать не нужно: новые события переносит воркер (задача events_export). Скрипт нужен, чтобы перенести журнал,
// накопленный до подключения ClickHouse (например, 20 000 событий после php bin/seed-events.php), и чтобы проверить работу руками.
// Код завершения: 0 — готово, 1 — ClickHouse недоступен или перенос не удался.

declare(strict_types=1);

define('BASE_PATH', dirname(__DIR__));
define('APP_PATH', BASE_PATH . '/app');
require APP_PATH . '/autoload.php';
require APP_PATH . '/helpers.php';

use App\Core\ClickHouse;
use App\Core\Database;
use App\Jobs\EventsExportJob;

$status = function (): void {
    $pg = (int) Database::connection()->query('SELECT COUNT(*) FROM events')->fetchColumn();
    $ch = (int) (ClickHouse::query('SELECT count() AS n FROM events')[0]['n'] ?? 0);
    $last = (int) (ClickHouse::query('SELECT max(id) AS m FROM events')[0]['m'] ?? 0);
    echo "PostgreSQL: $pg событий\nClickHouse: $ch событий (последний номер: $last)\n";
    echo $pg === $ch ? "Всё перенесено.\n" : 'Не перенесено: ' . abs($pg - $ch) . "\n";
};

try {
    if (in_array('--reset', $argv, true)) {
        ClickHouse::execute('TRUNCATE TABLE events');
        ClickHouse::execute('TRUNCATE TABLE IF EXISTS events_daily');        // дневные итоги пересчитает материализованное представление
        echo "таблицы events и events_daily в ClickHouse очищены\n";
        $argv[] = '--all';
    }
    if (in_array('--all', $argv, true)) {
        $start = microtime(true);
        $total = 0;
        while (($n = EventsExportJob::exportBatch()) > 0) {
            $total += $n;
            echo "перенесена пачка: $n (всего $total)\n";
        }
        printf("перенесено событий: %d за %.2f с\n", $total, microtime(true) - $start);
    }
    $status();
} catch (Throwable $e) {
    fwrite(STDERR, 'Не получилось: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
