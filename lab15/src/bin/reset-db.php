<?php
// bin/reset-db.php — возвращает базу данных к исходному состоянию: выполняет sql/schema.sql и sql/seed.sql,
// очищает кеш приложения в Redis (иначе в кеше остались бы данные прежней базы), очищает очередь задач
// удаляет созданные файлы отчётов и перестраивает поисковый индекс (если OpenSearch запущен).
// Запуск:  php bin/reset-db.php
// Тесты и эксперименты меняют данные; после них базу удобно вернуть одной командой.
// Внимание: таблицы users, projects, tasks, auth_tokens, notifications, report_requests и events удаляются и создаются заново.

declare(strict_types=1);

define('BASE_PATH', dirname(__DIR__));
define('APP_PATH', BASE_PATH . '/app');
require APP_PATH . '/autoload.php';
require APP_PATH . '/helpers.php';

$pdo = App\Core\Database::connection();
foreach (['schema', 'seed'] as $name) {
    $pdo->exec(file_get_contents(BASE_PATH . '/sql/' . $name . '.sql'));   // exec выполняет весь файл целиком
    echo 'выполнен sql/' . $name . '.sql' . PHP_EOL;
}

$removed = App\Core\Cache::flushApp();
echo 'кеш очищен (удалено ключей: ' . $removed . ')' . PHP_EOL;

try {
    App\Core\Queue::flush();
    echo 'очередь задач очищена' . PHP_EOL;
} catch (Throwable $e) {
    echo 'очередь не очищена (Redis недоступен)' . PHP_EOL;
}
foreach (glob(BASE_PATH . '/storage/reports/*.csv') ?: [] as $file) {
    unlink($file);
}

// Копия журнала в ClickHouse должна соответствовать базе: очищаем её (если ClickHouse недоступен или задания по нему ещё не выполнены, просто сообщаем)
// и убираем ключи выгрузки в Redis, чтобы первая же новая задача не считалась «уже поставленной»
if (config('clickhouse')['enabled']) {
    try {
        App\Core\ClickHouse::execute('TRUNCATE TABLE IF EXISTS events');
        echo 'таблица events в ClickHouse очищена' . PHP_EOL;
    } catch (Throwable $e) {
        echo 'ClickHouse не очищен: ' . $e->getMessage() . PHP_EOL;
    }
    try {
        App\Core\Queue::redis()->del('export:scheduled', 'export:lock');
    } catch (Throwable $e) {
    }
}

// Поисковый индекс должен соответствовать базе: перестраиваем его (если OpenSearch недоступен или задания по поиску ещё не выполнены, просто сообщаем)
if (config('search')['enabled']) {
    try {
        $result = App\Core\Search::reindexAll();
        echo 'индекс поиска перестроен (задач: ' . $result['count'] . ')' . PHP_EOL;
    } catch (Throwable $e) {
        echo 'индекс поиска не обновлён: ' . $e->getMessage() . PHP_EOL;
    }
}
