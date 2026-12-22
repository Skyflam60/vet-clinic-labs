<?php
// bin/init-db.php — создаёт таблицы и тестовые данные, ЕСЛИ базы ещё нет (лабораторная работа №16).
//
// Отличие от bin/reset-db.php: reset-db всегда начинает с нуля и удаляет все данные, а init-db ничего не трогает, если таблицы уже есть.
// Поэтому его безопасно запускать при каждом старте приложения (так делают контейнеры app и worker в docker-compose.yml):
// на «чистом» компьютере система сама создаст базу, а при повторном запуске сохранит то, что в ней накопилось.
// Запуск:  php bin/init-db.php

declare(strict_types=1);

define('BASE_PATH', dirname(__DIR__));
define('APP_PATH', BASE_PATH . '/app');
require APP_PATH . '/autoload.php';
require APP_PATH . '/helpers.php';

// 1. База после запуска контейнера отвечает не сразу: ждём её до 30 секунд (ГОТОВО)
$pdo = null;
for ($try = 1; $try <= 30; $try++) {
    try {
        $pdo = App\Core\Database::connection();
        break;
    } catch (Throwable $e) {
        echo "ждём PostgreSQL ($try из 30): " . $e->getMessage() . PHP_EOL;
        sleep(1);
    }
}
if ($pdo === null) {
    echo 'PostgreSQL не отвечает. Проверьте: docker compose ps, переменные DB_HOST и DB_PORT.' . PHP_EOL;
    exit(1);
}

// 2. Приложение и воркер стартуют одновременно, и оба вызывают этот скрипт. Блокировка (advisory lock) пускает по одному:
//    второй дождётся, пока первый создаст таблицы, и увидит, что всё уже готово (ГОТОВО)
$pdo->query('SELECT pg_advisory_lock(16)');

// users — главная таблица системы. Если её нет, база пустая: создаём таблицы и данные теми же файлами, что и reset-db.php
$exists = $pdo->query("SELECT to_regclass('public.users')")->fetchColumn();   // имя таблицы или NULL, если такой нет
if ($exists === null || $exists === false) {
    foreach (['schema', 'seed'] as $name) {
        $pdo->exec(file_get_contents(BASE_PATH . '/sql/' . $name . '.sql'));
        echo 'выполнен sql/' . $name . '.sql' . PHP_EOL;
    }
    echo 'база создана' . PHP_EOL;
} else {
    echo 'база уже создана: данные не тронуты' . PHP_EOL;
}

$pdo->query('SELECT pg_advisory_unlock(16)');
