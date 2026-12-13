<?php
// bin/seed-search-events.php — добавляет в журнал правдоподобные события поиска по приёмам ветклиники (лабораторная работа №14).
//
// Зачем: чтобы анализировать, что и как часто ищут, нужны тысячи поисковых запросов, а руками их набирается десяток.
// Скрипт создаёт события типа search за последние дни так, как искали бы в работающей клинике:
//   • ищут регистраторы (кличка, фамилия владельца) и врачи (диагноз, жалоба, процедура); администратор — редко;
//   • популярные запросы повторяются чаще редких; ищут в часы работы клиники (8–21 по Москве), в воскресенье реже;
//   • иногда запрос ничего не находит (опечатка, слово, которого нет в приёмах);
//   • время ответа у OpenSearch и у запасного поиска в PostgreSQL разное, изредка бывают медленные запросы.
// Все события помечены details.synthetic = true (их убирает ключ --clear). Случайность управляемая (--seed=14).
//
// Запуск:  php bin/seed-search-events.php                  # 2 000 событий за 30 дней
//          php bin/seed-search-events.php --count=500 --days=14 --clear

declare(strict_types=1);

define('BASE_PATH', dirname(__DIR__));
define('APP_PATH', BASE_PATH . '/app');
require APP_PATH . '/autoload.php';
require APP_PATH . '/helpers.php';

date_default_timezone_set('Europe/Moscow');                                     // клиника работает по московскому времени
$o = getopt('', ['count::', 'days::', 'seed::', 'clear']);
$count = max(1, (int) ($o['count'] ?? 2000));
$days = max(2, (int) ($o['days'] ?? 30));
mt_srand((int) ($o['seed'] ?? 14));

$pdo = App\Core\Database::connection();
if (isset($o['clear'])) {
    $removed = $pdo->exec("DELETE FROM events WHERE type = 'search' AND details->>'synthetic' = 'true'");
    echo "удалено прежних тестовых поисковых событий: $removed\n";
}

$users = $pdo->query("SELECT id, name, role FROM users WHERE email LIKE '%@vet.example' ORDER BY id")->fetchAll();
if (!$users) {
    fwrite(STDERR, "В базе нет сотрудников: сначала php bin/reset-db.php\n");
    exit(1);
}
$roleWeight = ['registrar' => 5, 'doctor' => 3, 'admin' => 1];                  // регистратура ищет чаще всех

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

// Что ищут: запрос => [вес, сколько обычно находится]. Ноль — опечатки и слова, которых в приёмах нет.
$queries = [
    'вакцинация' => [30, 14], 'рвота' => [22, 6], 'Рекс' => [18, 4], 'хромота' => [14, 3], 'прививка' => [12, 14],
    'дерматит' => [10, 3], 'кастрация' => [9, 2], 'Петрова' => [8, 5], 'УЗИ' => [7, 4], 'отит' => [6, 2],
    'аллергия' => [6, 3], 'Мурка' => [5, 2], 'вокцинация' => [4, 13], 'чипирование' => [3, 0], 'паспорт' => [3, 0],
    'стерилизация' => [3, 2], 'клещ' => [2, 0], 'ожирение' => [2, 1],
];
$weights = array_map(fn(array $q): int => $q[0], $queries);
$userWeights = [];
foreach ($users as $i => $u) {
    $userWeights[$i] = $roleWeight[$u['role']] ?? 1;
}

$today = new DateTimeImmutable('today');
$cutoff = new DateTimeImmutable(date('Y-m-d H:00:00'));
$hourWeights = [8 => 2, 9 => 6, 10 => 10, 11 => 10, 12 => 7, 13 => 5, 14 => 6, 15 => 7, 16 => 8, 17 => 9, 18 => 8, 19 => 5, 20 => 2];
$dayWeights = [];
for ($d = 0; $d < $days; $d++) {
    $dow = (int) $today->modify("-$d days")->format('N');
    $dayWeights[$d] = ($dow === 7 ? 0.35 : ($dow === 6 ? 0.7 : 1.0)) * (1.0 + 0.01 * ($days - $d));
}
$passed = 0.0;
foreach ($hourWeights as $hour => $w) {
    $passed += $hour < (int) date('G') ? $w : 0;
}
$dayWeights[0] *= max(0.0, $passed / array_sum($hourWeights));                 // сегодня искали только в прошедшие часы

$rows = [];
for ($n = 0; $n < $count; $n++) {
    do {
        $d = (int) weighted($dayWeights);
        $h = (int) weighted($hourWeights);
        $at = $today->modify("-$d days")->setTime($h, mt_rand(0, 59), mt_rand(0, 59));
    } while ($at >= $cutoff);

    $q = (string) weighted($weights);
    $i = (int) weighted($userWeights);
    $user = $users[$i];
    $found = $queries[$q][1] === 0 ? 0 : max(1, $queries[$q][1] + mt_rand(-2, 2));
    $engine = mt_rand(0, 99) < 94 ? 'opensearch' : 'postgres';                  // изредка OpenSearch недоступен: ищет PostgreSQL
    $tookMs = $engine === 'opensearch' ? mt_rand(8, 45) : mt_rand(60, 150);
    if (mt_rand(0, 99) < 3) {
        $tookMs += mt_rand(80, 300);                                            // редкие медленные запросы
    }
    $rows[] = [
        $at->format('Y-m-d H:i:sP'), $user['id'], 'Поиск: «' . $q . '» (найдено: ' . $found . ')',
        json_encode(['synthetic' => true, 'q' => $q, 'found' => $found, 'took_ms' => $tookMs, 'engine' => $engine], JSON_UNESCAPED_UNICODE),
        '192.168.10.' . (11 + $i), bin2hex(random_bytes(8)),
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

echo 'создано поисковых событий: ' . count($rows) . " за $days дней\n";
foreach ($pdo->query("SELECT details->>'q' AS q, COUNT(*) AS n FROM events WHERE type = 'search' AND details->>'synthetic' = 'true' GROUP BY q ORDER BY n DESC LIMIT 5") as $r) {
    printf("  %-20s %5d\n", $r['q'], $r['n']);
}
