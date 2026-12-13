<?php
// bin/clickhouse-init.php — создаёт в ClickHouse базу analytics, таблицу событий и дневные итоги из sql/clickhouse-schema.sql.
// Запуск:  php bin/clickhouse-init.php              # создать, если ещё нет (повторный запуск безопасен)
//          php bin/clickhouse-init.php --recreate   # удалить events, events_daily и events_daily_mv и создать заново (все данные в ней пропадут!)
// Код завершения: 0 — готово, 1 — ClickHouse недоступен или запрос не выполнился.

declare(strict_types=1);

define('BASE_PATH', dirname(__DIR__));
define('APP_PATH', BASE_PATH . '/app');
require APP_PATH . '/autoload.php';
require APP_PATH . '/helpers.php';

use App\Core\ClickHouse;

try {
    // Базу создаём запросом к базе default: analytics ещё может не существовать
    ClickHouse::request('CREATE DATABASE IF NOT EXISTS ' . config('clickhouse')['database'], '', ['database' => 'default']);
    echo 'база ' . config('clickhouse')['database'] . ' готова' . PHP_EOL;

    if (in_array('--recreate', $argv, true)) {
        foreach (['events_daily_mv', 'events_daily', 'events'] as $table) {      // сначала представление, потом таблицы
            ClickHouse::execute('DROP TABLE IF EXISTS ' . $table);
        }
        echo 'таблицы events, events_daily и представление events_daily_mv удалены' . PHP_EOL;
    }

    // Запросы в файле разделены точкой с запятой; комментарии (от «--» до конца строки) отбрасываем, чтобы «;» в них не мешала разбору
    $text = preg_replace('/--.*$/m', '', file_get_contents(BASE_PATH . '/sql/clickhouse-schema.sql'));
    foreach (array_filter(array_map('trim', explode(';', $text))) as $sql) {
        ClickHouse::execute($sql);
        echo 'выполнен запрос: ' . preg_replace('/\s+/', ' ', mb_substr($sql, 0, 60)) . '...' . PHP_EOL;
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'Не получилось: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
