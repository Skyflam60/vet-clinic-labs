<?php
// bin/events-purge.php — очистка журнала по сроку хранения: удаляет события старше N дней.
//
//     php bin/events-purge.php                 # старше 90 дней
//     php bin/events-purge.php --days=30 --dry-run   # только показать, сколько удалилось бы
//
// Это единственный случай, когда записи журнала удаляют: журнал растёт без конца, а старые события
// для работы уже не нужны. Перед удалением они выгружаются в архив storage/exports/events-до-ГГГГ-ММ-ДД.jsonl
// (по строке JSON на событие): если понадобится разобрать давний случай, данные не потеряны.
// Выгрузка и удаление идут в одной транзакции и по одной границе времени: удаляется ровно то, что попало в архив.

declare(strict_types=1);

define('BASE_PATH', dirname(__DIR__));
define('APP_PATH', BASE_PATH . '/app');
require APP_PATH . '/autoload.php';
require APP_PATH . '/helpers.php';

$o = getopt('', ['days::', 'dry-run']);
$days = max(1, (int) ($o['days'] ?? 90));
$pdo = App\Core\Database::connection();

$border = $pdo->query("SELECT to_char(now() - interval '$days days', 'YYYY-MM-DD HH24:MI:SSOF')")->fetchColumn();
$count = $pdo->prepare('SELECT COUNT(*) FROM events WHERE occurred_at < :border');
$count->execute(['border' => $border]);
$total = (int) $count->fetchColumn();
echo "событий старше $days дней (раньше $border): $total\n";
if ($total === 0 || isset($o['dry-run'])) {
    exit(0);
}

$dir = BASE_PATH . '/storage/exports';
if (!is_dir($dir)) {
    mkdir($dir, 0775, true);
}
$file = $dir . '/events-до-' . substr($border, 0, 10) . '.jsonl';

$pdo->beginTransaction();
$pdo->prepare("DECLARE old_events NO SCROLL CURSOR FOR
    SELECT id, occurred_at, type, category, user_id, entity_type, entity_id, description, details, ip, request_id
    FROM events WHERE occurred_at < :border ORDER BY id")->execute(['border' => $border]);
$out = fopen($file, 'a') ?: exit("не удалось открыть $file\n");
$fetch = $pdo->prepare('FETCH 5000 FROM old_events');
$written = 0;
do {
    $fetch->execute();
    $batch = $fetch->fetchAll();
    foreach ($batch as $row) {
        $row['details'] = json_decode($row['details'], true);
        fwrite($out, json_encode($row, JSON_UNESCAPED_UNICODE) . "\n");
    }
    $written += count($batch);
} while ($batch !== []);
fclose($out);
if ($written !== $total) {
    $pdo->rollBack();
    exit("выгружено $written из $total: удаление отменено\n");
}
$delete = $pdo->prepare('DELETE FROM events WHERE occurred_at < :border');
$delete->execute(['border' => $border]);
$pdo->commit();
echo "выгружено в архив: $written (" . str_replace(BASE_PATH . '/', '', $file) . ")\nудалено из журнала: " . $delete->rowCount() . "\n";
