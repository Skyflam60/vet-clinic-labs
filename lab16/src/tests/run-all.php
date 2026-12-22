<?php
// tests/run-all.php — запускает ВСЕ проверки системы одной командой и печатает общий итог (лабораторная работа №16).
//
//     php tests/run-all.php                         # api-tests (компоненты), e2e-tests (сквозные сценарии), docs-check (документация)
//     php tests/run-all.php http://localhost:8000   # другой адрес сервера
//     php tests/run-all.php --skip-search --skip-analytics   # OpenSearch / ClickHouse и Grafana не запущены (лёгкий набор)
//     php tests/run-all.php --verbose               # показывать весь вывод, а не только непройденные проверки
//     php tests/run-all.php --docs=../docs          # где лежит документация (по умолчанию: папка docs рядом с папкой src)
// Код завершения 0 — всё прошло, 1 — есть ошибки. Отдельный воркер на время запуска остановите: тесты запускают воркер сами.

declare(strict_types=1);

$root = dirname(__DIR__);
$verbose = in_array('--verbose', $argv, true);
$passthrough = array_values(array_filter(array_slice($argv, 1), fn(string $a): bool => $a !== '--verbose' && !str_starts_with($a, '--docs=')));
$docsArgs = array_values(array_filter(array_slice($argv, 1), fn(string $a): bool => str_starts_with($a, '--docs=')));
$urlArgs = array_values(array_filter($passthrough, fn(string $a): bool => !str_starts_with($a, '--')));

$runs = [
    ['api-tests  (компоненты по одному)', 'tests/api-tests.php', $passthrough],
    ['e2e-tests  (сквозные сценарии)', 'tests/e2e-tests.php', array_values(array_filter($passthrough, fn(string $a): bool => $a !== '--skip-reports'))],
    ['docs-check (документация)', 'tests/docs-check.php', $docsArgs],
];

$summary = [];
$totalPassed = 0;
$totalFailed = 0;
foreach ($runs as [$title, $script, $arguments]) {
    echo "\n=== $title ===\n";
    $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/' . $script) . ' ' . implode(' ', array_map('escapeshellarg', $arguments));
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($process);
    foreach (explode("\n", $output) as $line) {
        $plain = (string) preg_replace('/\x1b\[[0-9;]*m/', '', $line);
        if ($verbose || str_contains($plain, 'FAIL') || str_starts_with($plain, 'Итого') || str_starts_with($plain, 'Не удалось')) {
            echo $line . "\n";
        }
    }
    if (preg_match('/Итого: (\d+) прошло, (\d+) не прошло/', $output, $m)) {
        $summary[$title] = [(int) $m[1], (int) $m[2]];
        $totalPassed += (int) $m[1];
        $totalFailed += (int) $m[2];
    } else {
        $summary[$title] = null;                           // скрипт не дошёл до итога (сервер не запущен, ошибка в коде)
        $totalFailed++;
        echo "  \033[31mСкрипт не завершился итогом (код $code). Запущен ли сервер? Первые строки вывода:\033[0m\n" . implode("\n", array_slice(explode("\n", trim($output)), 0, 5)) . "\n";
    }
}

echo "\n=== Итог ===\n";
foreach ($summary as $title => $result) {
    printf("  %s %s\n", $title . str_repeat(' ', max(0, 38 - (int) preg_match_all('/./u', $title))), $result === null ? "\033[31mне завершился\033[0m" : "{$result[0]} прошло, {$result[1]} не прошло");
}
echo "\nВсего: $totalPassed прошло, $totalFailed не прошло\n";
exit($totalFailed === 0 ? 0 : 1);
