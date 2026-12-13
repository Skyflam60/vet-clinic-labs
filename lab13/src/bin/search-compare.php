<?php
// bin/search-compare.php — сравнение двух способов поиска приёмов: PostgreSQL (ILIKE по причине обращения) и OpenSearch.
// Запуск:
//     php bin/search-compare.php               # по 20 запросов на сценарий
//     php bin/search-compare.php --n=50
// Для сравнения скорости загрузите много приёмов: php bin/load-searchdata.php 100000, затем php bin/reindex.php
// На маленькой базе (8 приёмов) сравнивайте качество: что находит и что пропускает каждый способ.
// Для каждого сценария печатается, сколько приёмов нашёл каждый способ и сколько миллисекунд занял запрос (медиана по n запросам).
// Поиск в PostgreSQL здесь — тот же запасной поиск, что в приложении (ILIKE по title, AppointmentRepository::search).

declare(strict_types=1);

define('BASE_PATH', dirname(__DIR__));
define('APP_PATH', BASE_PATH . '/app');
require APP_PATH . '/autoload.php';
require APP_PATH . '/helpers.php';

use App\Core\Search;
use App\Models\AppointmentRepository;

$options = getopt('', ['n::']);
$n = max(3, (int) ($options['n'] ?? 20));

// Сценарии для тестовых данных из sql/seed.sql: запрос и «что проверяем»
$scenarios = [
    ['осмотр',            'слово есть в причине: найдёт и ILIKE'],
    ['вакцинацыя',        'опечатка в слове «вакцинация»'],
    ['уха осмотр',        'нужные слова в другом порядке (в базе «Осмотр уха»)'],
    ['раны лапы',         'другие формы слов: в причине «раны», в жалобах «на лапе»'],
    ['Рекс',              'кличка животного (в причине её нет)'],
    ['попугай',           'порода животного'],
    ['хирург',            'специальность врача'],
    ['Петрова',           'имя владельца'],
    ['хлоргексидин',      'слово только из назначений медицинской записи'],
    ['абракадабра',       'слова нет нигде: оба способа ничего не находят'],
];

// Сценарии для большой базы (php bin/load-searchdata.php). Если приёмов больше 10 000, используются они.
$bigScenarios = [
    ['вакцинация',               'частое слово в причине обращения'],
    ['вакцинация от бешенства',  'фраза: ILIKE находит её только подряд, OpenSearch — любое из слов'],
    ['вакцинации от бешенства',  'те же слова в другой форме (ILIKE не найдёт ничего)'],
    ['отит',                     'слово только из диагноза'],
    ['хромает лапа',             'жалобы и причина другими словами («Хромота задней лапы»)'],
    ['британская',               'порода животного'],
    ['Ковалёва',                 'фамилия врача'],
    ['дерматид',                 'опечатка в диагнозе «дерматит»'],
];

if (!Search::ping()) {
    echo "OpenSearch не отвечает. Проверьте: php bin/search-check.php\n";
    exit(1);
}
$total = (int) App\Core\Database::connection()->query('SELECT COUNT(*) FROM appointments')->fetchColumn();
if ($total >= 10000) {
    $scenarios = $bigScenarios;
}
echo "Приёмов в базе: $total. Запросов на сценарий: $n.\n";
if ($total < 10000) {
    echo "(Приёмов мало: время почти одинаково, смотрите на то, ЧТО находит каждый способ. Для скорости: php bin/load-searchdata.php 100000 и php bin/reindex.php)\n";
}
echo "\n| Запрос | Что проверяем | PostgreSQL: найдено | PostgreSQL, мс | OpenSearch: найдено | OpenSearch, мс | Лучший результат OpenSearch |\n";
echo "|--------|---------------|--------------------:|---------------:|--------------------:|---------------:|-----------------------------|\n";

// Медиана: «типичное» время; одно случайно медленное выполнение не портит картину, как портит среднее
$median = function (array $values): float {
    sort($values);
    $middle = intdiv(count($values), 2);
    return count($values) % 2 ? $values[$middle] : ($values[$middle - 1] + $values[$middle]) / 2;
};

$repo = new AppointmentRepository();
foreach ($scenarios as [$q, $what]) {
    try {
        $repo->search('', null, null, $q, '', 10, 0);            // прогрев
        Search::search($q);
        $timesPg = $timesOs = [];
        for ($i = 0; $i < $n; $i++) {
            $t = hrtime(true);
            $pg = $repo->search('', null, null, $q, '', 10, 0);
            $timesPg[] = (hrtime(true) - $t) / 1e6;

            $t = hrtime(true);
            $os = Search::search($q);                            // вместе с передачей по сети, как увидит приложение
            $timesOs[] = (hrtime(true) - $t) / 1e6;
        }
    } catch (Throwable $e) {
        printf("| %s | %s | — | — | — | — | ошибка: %s |\n", $q, $what, $e->getMessage());
        continue;
    }
    $top = $os['results'][0] ?? null;
    $best = $top ? $top['title'] . ' (' . $top['animal'] . ')' : '—';
    printf("| %s | %s | %d | %.1f | %d | %.1f | %s |\n", $q, $what, $pg['total'], $median($timesPg), $os['total'], $median($timesOs),
        mb_strlen($best) > 45 ? mb_substr($best, 0, 42) . '...' : $best);
}
