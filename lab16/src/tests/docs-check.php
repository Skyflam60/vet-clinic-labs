<?php
// tests/docs-check.php — проверка документации проекта (лабораторная работа №16).
//
// Код можно проверить тестами, а документацию нельзя... но её готовность проверить можно: файлы на месте, в них нет «заглушек» TODO,
// есть обязательные разделы и таблицы, на схеме упомянуты все компоненты. Это не оценка качества текста (его читает человек),
// а страховка от забытых мест.
//
//     php tests/docs-check.php                      # документация лежит в папке docs рядом с папкой src, а README.md рядом с docs
//     php tests/docs-check.php --docs=../docs       # другая папка (README.md ищется на уровень выше)
// Код завершения 0 — все проверки прошли, 1 — есть ошибки.

declare(strict_types=1);

$root = dirname(__DIR__);
$docs = rtrim(dirname($root) . '/docs', '/');
foreach ($argv as $a) {
    if (str_starts_with($a, '--docs=')) {
        $docs = rtrim(substr($a, 7), '/');
        $docs = str_starts_with($docs, '/') || preg_match('#^[A-Za-z]:[\\\\/]#', $docs) ? $docs : $root . '/' . $docs;
    }
}
$readme = dirname($docs) . '/README.md';

$passed = 0;
$failed = 0;

function check(string $name, bool $ok, string $details = ''): void
{
    global $passed, $failed;
    if ($ok) {
        $passed++;
        echo "  \033[32mPASS\033[0m  $name\n";
    } else {
        $failed++;
        echo "  \033[31mFAIL\033[0m  $name" . ($details !== '' ? "  ($details)" : '') . "\n";
    }
}

// Текст файла или null, если файла нет
function text(string $path): ?string
{
    return is_file($path) ? (string) file_get_contents($path) : null;
}

// Каких слов нет в тексте (без учёта регистра): список недостающих
function missing(string $text, array $words): array
{
    return array_values(array_filter($words, fn(string $w): bool => !preg_match('/' . $w . '/iu', $text)));
}

// Остались ли в тексте заглушки «TODO» из заготовки
function hasPlaceholders(string $text): bool
{
    return str_contains($text, 'TODO') || str_contains($text, 'ЗАПОЛНИТЕ');
}

echo "Документация: $docs\n";

// ---------------------------------------------------------------------
echo "\n38. Архитектура (docs/architecture.md)\n";
// ---------------------------------------------------------------------
$t = text($docs . '/architecture.md');
check('файл docs/architecture.md есть и написан (не меньше 1200 знаков)', $t !== null && (int) preg_match_all('/./us', $t) >= 1200, $t === null ? 'файла нет' : 'знаков: ' . (int) preg_match_all('/./us', $t));
check('в нём нет заглушек TODO', $t !== null && !hasPlaceholders($t));
preg_match('/!\[[^\]]*\]\(([^)]+)\)/', (string) $t, $img);
check('есть схема архитектуры (картинка) и файл картинки существует', isset($img[1]) && is_file($docs . '/' . $img[1]), isset($img[1]) ? 'нет файла ' . $img[1] : 'нет ![схема](путь)');
$gone = $t === null ? ['всё'] : missing($t, ['PostgreSQL', 'Redis', 'OpenSearch', 'ClickHouse', 'Grafana', 'воркер', 'AI', 'событи']);
check('описаны все компоненты: PostgreSQL, Redis, OpenSearch, ClickHouse, Grafana, воркер, AI, события', $gone === [], 'не упомянуты: ' . implode(', ', $gone));

// ---------------------------------------------------------------------
echo "\n39. Результаты тестирования (docs/testing.md)\n";
// ---------------------------------------------------------------------
$t = text($docs . '/testing.md');
check('файл docs/testing.md есть, в нём нет заглушек TODO', $t !== null && !hasPlaceholders($t), $t === null ? 'файла нет' : '');
$tableLines = $t === null ? 0 : count(array_filter(explode("\n", $t), fn(string $l): bool => str_starts_with(trim($l), '|')));
check('в нём таблица результатов не короче 12 строк (кроме заголовка)', $tableLines >= 14, "строк таблицы: $tableLines");
$gone = $t === null ? ['всё'] : missing($t, ['PostgreSQL', 'Redis', 'очеред', 'OpenSearch', 'ClickHouse', 'Grafana', 'AI', 'авториз', 'кеш', 'событи']);
check('в таблице есть проверки каждого компонента', $gone === [], 'нет проверок: ' . implode(', ', $gone));

// ---------------------------------------------------------------------
echo "\n40. План демонстрации (docs/demo.md)\n";
// ---------------------------------------------------------------------
$t = text($docs . '/demo.md');
check('файл docs/demo.md есть, в нём нет заглушек TODO', $t !== null && !hasPlaceholders($t), $t === null ? 'файла нет' : '');
$gone = $t === null ? ['всё'] : array_values(array_filter(['назначение', 'архитектура', 'сценарий', 'запасной план'], fn(string $h): bool => !preg_match('/^#+\s.*' . $h . '/imu', $t)));
check('есть разделы: назначение, архитектура, сценарий, запасной план', $gone === [], 'нет разделов: ' . implode(', ', $gone));
check('сценарий расписан по минутам (не меньше трёх упоминаний «мин»)', $t !== null && preg_match_all('/\d+\s*мин/u', $t) >= 3);

// ---------------------------------------------------------------------
echo "\n41. Оптимизация: до и после (docs/changes.md)\n";
// ---------------------------------------------------------------------
$t = text($docs . '/changes.md');
check('файл docs/changes.md есть, в нём нет заглушек TODO', $t !== null && !hasPlaceholders($t), $t === null ? 'файла нет' : '');
$numeric = $t === null ? 0 : count(array_filter(explode("\n", $t), fn(string $l): bool => str_starts_with(trim($l), '|') && preg_match_all('/\d/', $l) >= 2 && !preg_match('/^\|\s*-/', trim($l))));
check('в нём таблица «до и после» с цифрами: не меньше 5 исправленных мест', $numeric >= 5, "строк с цифрами: $numeric");

// ---------------------------------------------------------------------
echo "\n42. Итоговый отчёт (README.md)\n";
// ---------------------------------------------------------------------
$t = text($readme);
check('файл README.md есть, в нём нет заглушек TODO', $t !== null && !hasPlaceholders($t), $t === null ? 'файла ' . $readme . ' нет' : '');
$gone = $t === null ? ['всё'] : array_values(array_filter(['цель', 'описание', 'перечень', 'тестирован', 'оптимизац', 'демонстрац', 'заключение', 'чек-лист'], fn(string $h): bool => !preg_match('/^#+\s.*' . $h . '/imu', $t)));
check('есть разделы: цель, описание системы, перечень функций, тестирование, оптимизация, демонстрация, заключение, чек-лист', $gone === [], 'нет разделов: ' . implode(', ', $gone));
$done = $t === null ? 0 : (int) preg_match_all('/^\s*- \[[xXхХ]\]/mu', $t);
$open = $t === null ? 0 : (int) preg_match_all('/^\s*- \[ \]/m', $t);
check('чек-лист готовности: отмечено не меньше 8 пунктов, неотмеченных нет', $done >= 8 && $open === 0, "отмечено: $done, не отмечено: $open");

echo "\nИтого: $passed прошло, $failed не прошло\n";
exit($failed === 0 ? 0 : 1);
