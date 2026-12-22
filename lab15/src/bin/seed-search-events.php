<?php
// bin/seed-search-events.php — добавляет в журнал правдоподобные события поиска (ГОТОВО: менять не нужно).
//
// Зачем: чтобы анализировать, что и как часто ищут, нужны тысячи поисковых запросов, а при ручной работе их набирается десяток.
// Скрипт создаёт события типа search за последние дни: популярные запросы повторяются чаще редких, ищут в рабочие часы и по будням,
// иногда запрос ничего не находит (опечатка, неизвестное слово), время ответа у OpenSearch и PostgreSQL разное.
// Все события помечены details.synthetic = true (их можно убрать ключом --clear). Для разных запусков набор одинаков в течение часа.
//
// Запуск:  php bin/seed-search-events.php                  # 2 000 событий за 30 дней
//          php bin/seed-search-events.php --count=500 --days=14 --clear

declare(strict_types=1);

define('BASE_PATH', dirname(__DIR__));
define('APP_PATH', BASE_PATH . '/app');
require APP_PATH . '/autoload.php';
require APP_PATH . '/helpers.php';

$o = getopt('', ['count::', 'days::', 'seed::', 'clear']);
$count = max(1, (int) ($o['count'] ?? 2000));
$days = max(2, (int) ($o['days'] ?? 30));
mt_srand((int) ($o['seed'] ?? 14));

$pdo = App\Core\Database::connection();
if (isset($o['clear'])) {
    $removed = $pdo->exec("DELETE FROM events WHERE type = 'search' AND details->>'synthetic' = 'true'");
    echo "удалено прежних тестовых поисковых событий: $removed\n";
}

$users = $pdo->query('SELECT id, name FROM users ORDER BY id')->fetchAll();
if (!$users) {
    fwrite(STDERR, "В базе нет участников: сначала php bin/reset-db.php\n");
    exit(1);
}

function weighted(array $weights): string|int
{
    $r = mt_rand() / mt_getrandmax() * array_sum($weights);
    foreach ($weights as $key => $w) {
        if (($r -= $w) <= 0) {
            return $key;
        }
    }
    return array_key_last($weights);
}

// Что ищут: запрос => (вес, сколько обычно находится). Нулевое «находится» — запросы с опечатками и неизвестными словами.
$queries = [
    'форма' => [30, 12], 'отчёт' => [26, 9], 'уведомление' => [18, 6], 'экран входа' => [14, 3], 'каталог' => [11, 4],
    'поиск' => [9, 5], 'авторизация' => [8, 2], 'тексты' => [6, 4], 'квартальный отчёт' => [5, 2], 'макет' => [4, 3],
    'форсма' => [4, 11], 'отчет за квартал' => [3, 2], 'паспорт' => [3, 0], 'заказчик' => [3, 7], 'договор' => [2, 0],
    'bug' => [2, 0], 'иконки' => [2, 1], 'релиз' => [2, 2],
];
$weights = array_map(fn(array $q): int => $q[0], $queries);

$today = new DateTimeImmutable('today');
$cutoff = new DateTimeImmutable(date('Y-m-d H:00:00'));
$hourWeights = [0 => 0.1, 1 => 0.05, 2 => 0.05, 3 => 0.05, 4 => 0.1, 5 => 0.2, 6 => 0.5, 7 => 1.5, 8 => 4, 9 => 8, 10 => 10, 11 => 9,
                12 => 6, 13 => 5, 14 => 8, 15 => 9, 16 => 8, 17 => 5, 18 => 2.5, 19 => 1.2, 20 => 0.8, 21 => 0.5, 22 => 0.3, 23 => 0.2];
$dayWeights = [];
for ($d = 0; $d < $days; $d++) {
    $weekend = (int) $today->modify("-$d days")->format('N') >= 6;
    $dayWeights[$d] = ($weekend ? 0.2 : 1.0) * (1.0 + 0.02 * ($days - $d));      // по выходным почти не ищут; к сегодняшнему дню ищут чуть больше
}
$passed = 0.0;
foreach ($hourWeights as $hour => $w) {
    $passed += $hour <= (int) date('G') ? $w : 0;
}
$dayWeights[0] *= max(0.05, $passed / array_sum($hourWeights));

$rows = [];
for ($n = 0; $n < $count; $n++) {
    do {
        $d = (int) weighted($dayWeights);
        $h = (int) weighted($hourWeights);
        $at = $today->modify("-$d days")->setTime($h, mt_rand(0, 59), mt_rand(0, 59));
    } while ($at > $cutoff);

    $q = (string) weighted($weights);
    $user = $users[mt_rand(0, count($users) - 1)];
    $found = $queries[$q][1] === 0 ? 0 : max(1, $queries[$q][1] + mt_rand(-2, 2));
    $engine = mt_rand(0, 99) < 94 ? 'opensearch' : 'postgres';                  // изредка OpenSearch недоступен, и поиск идёт через PostgreSQL
    $tookMs = $engine === 'opensearch' ? mt_rand(6, 45) : mt_rand(2, 12);
    if (mt_rand(0, 99) < 3) {
        $tookMs += mt_rand(80, 300);                                            // редкие медленные запросы
    }
    $rows[] = [
        $at->format('Y-m-d H:i:sP'), $user['id'], 'Поиск: «' . $q . '» (найдено: ' . $found . ')',
        json_encode(['synthetic' => true, 'q' => $q, 'found' => $found, 'took_ms' => $tookMs, 'engine' => $engine, 'status' => '', 'project_id' => null], JSON_UNESCAPED_UNICODE),
        '10.0.1.' . (5 + ($user['id'] - 1) * 6), bin2hex(random_bytes(8)),
    ];
}
usort($rows, fn($a, $b) => strcmp($a[0], $b[0]));

$pdo->beginTransaction();
foreach (array_chunk($rows, 500) as $chunk) {
    $sql = "INSERT INTO events (occurred_at, type, category, user_id, entity_type, entity_id, description, details, ip, request_id) VALUES "
         . implode(', ', array_fill(0, count($chunk), "(?, 'search', 'search', ?, NULL, NULL, ?, ?, ?, ?)"));
    $pdo->prepare($sql)->execute(array_merge(...$chunk));
}
$pdo->commit();

echo "создано поисковых событий: " . count($rows) . " за $days дней\n";
foreach ($pdo->query("SELECT details->>'q' AS q, COUNT(*) AS n FROM events WHERE type = 'search' AND details->>'synthetic' = 'true' GROUP BY q ORDER BY n DESC LIMIT 5") as $r) {
    printf("  %-20s %5d\n", $r['q'], $r['n']);
}
