<?php
// bin/search-demo.php — поиск приёмов из консоли, без сервера и входа: видно оценки релевантности и подсветку.
// Запуск:
//     php bin/search-demo.php "вакцинация"
//     php bin/search-demo.php "вакцинацыя"                  # с опечаткой
//     php bin/search-demo.php "рана" --status=done --limit=5
//     php bin/search-demo.php "осмотр" --doctor=1 --species=dog

declare(strict_types=1);

define('BASE_PATH', dirname(__DIR__));
define('APP_PATH', BASE_PATH . '/app');
require APP_PATH . '/autoload.php';
require APP_PATH . '/helpers.php';

use App\Core\Search;

$options = getopt('', ['status::', 'doctor::', 'animal::', 'species::', 'limit::']);
$words = array_values(array_filter(array_slice($argv, 1), fn(string $a): bool => !str_starts_with($a, '--')));
$q = trim((string) ($words[0] ?? ''));
if ($q === '') {
    echo "Использование: php bin/search-demo.php \"слова для поиска\" [--status=done] [--doctor=1] [--animal=1] [--species=cat] [--limit=10]\n";
    exit(1);
}
if (!Search::ping()) {
    echo "OpenSearch не отвечает. Проверьте: php bin/search-check.php\n";
    exit(1);
}

$filters = [
    'status'    => (string) ($options['status'] ?? ''),
    'species'   => (string) ($options['species'] ?? ''),
    'doctor_id' => isset($options['doctor']) ? (int) $options['doctor'] : null,
    'animal_id' => isset($options['animal']) ? (int) $options['animal'] : null,
];
try {
    $found = Search::search($q, $filters, (int) ($options['limit'] ?? 10));
} catch (Throwable $e) {
    echo 'Поиск не удался: ' . $e->getMessage() . "\n";
    exit(1);
}

printf("запрос «%s»: найдено %d, OpenSearch искал %d мс\n\n", $q, $found['total'], $found['took']);
if ($found['results'] === []) {
    echo "Приёмов не найдено. Попробуйте другие слова.\n";
}
// <mark>слово</mark> в консоли показываем ярко-жёлтым
$mark = fn(string $s): string => str_replace(['<mark>', '</mark>'], ["\033[1;33m", "\033[0m"], htmlspecialchars_decode($s));
foreach ($found['results'] as $hit) {
    $h = (array) $hit['highlight'];
    printf("  оценка %-7s №%-6d %s  [%s, %s]\n", $hit['score'] ?? '-', $hit['id'], $mark($h['title'] ?? $hit['title']), $hit['status'], $hit['date']);
    printf("                        %s (%s), владелец %s, врач %s\n",
        $mark($h['animal'] ?? $hit['animal']), $mark($h['breed'] ?? ($hit['breed'] ?? $hit['species'])),
        $mark($h['owner'] ?? $hit['owner']), $mark($h['doctor'] ?? ($hit['doctor'] ?? 'не назначен')));
    foreach (['complaints' => 'жалобы', 'diagnosis' => 'диагноз', 'prescriptions' => 'назначения', 'specialty' => 'специальность'] as $field => $label) {
        if (isset($h[$field])) {
            echo "                        $label: ", $mark($h[$field]), "\n";
        }
    }
}
