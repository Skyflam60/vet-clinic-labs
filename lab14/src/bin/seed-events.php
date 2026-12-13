<?php
// bin/seed-events.php — наполняет журнал правдоподобными тестовыми событиями ветклиники.
//
// Пока сотрудники нажимают кнопки руками, событий десятки, а для анализа нужны тысячи. Скрипт создаёт события
// за последние дни так, как они выглядели бы в работающей клинике:
//   • клиника работает каждый день, но в субботу приходят реже, в воскресенье ещё реже;
//     приём с 8 до 21, пики в конце утра (10–11) и вечером после работы владельцев (17–18);
//   • больше всех работают регистраторы (запись, перенос, новые владельцы и животные), врачи отмечают приёмы
//     проведёнными и заказывают отчёты, администратор управляет врачами и пользователями;
//   • за записью, переносом и отменой приёма следует письмо владельцу (событие воркера), за заказом отчёта — его построение;
//   • в один из будних дней — «авария»: Redis недоступен два часа, сыплются ошибки 503;
//   • однажды ночью кто-то подбирает пароль администратора с чужого адреса.
// Для правдоподобия скрипт добавляет в клинику ещё трёх сотрудников (второй регистратор и два врача), если их нет.
// Все тестовые события помечены details.synthetic = true: их легко отличить от настоящих и удалить (--clear).
//
//     php bin/seed-events.php                    # 20 000 событий за 30 дней
//     php bin/seed-events.php --count=200000 --days=90
//     php bin/seed-events.php --clear            # сначала удалить прежние тестовые события
// Случайность управляемая (--seed=12): в тот же час повторный запуск даёт тот же набор.

declare(strict_types=1);

define('BASE_PATH', dirname(__DIR__));
define('APP_PATH', BASE_PATH . '/app');
require APP_PATH . '/autoload.php';
require APP_PATH . '/helpers.php';

use App\Core\Events;

date_default_timezone_set('Europe/Moscow');                                     // клиника работает по московскому времени
$o = getopt('', ['count::', 'days::', 'seed::', 'clear']);
$count = max(1, (int) ($o['count'] ?? 20000));
$days = max(8, (int) ($o['days'] ?? 30));
mt_srand((int) ($o['seed'] ?? 12));
$pdo = App\Core\Database::connection();

if (isset($o['clear'])) {
    $removed = $pdo->exec("DELETE FROM events WHERE details->>'synthetic' = 'true'");
    echo "удалено прежних тестовых событий: $removed\n";
}

// ----- сотрудники -----
$hash = '$2y$10$QQCYE2EkGZO0/e5.FgKRnuXPnKdbU6BLcx0THfS8pls6fuO17H4MS';           // пароль 123456, как у остальных
$add = $pdo->prepare('INSERT INTO users (name, email, role, password_hash) VALUES (:name, :email, :role, :hash) ON CONFLICT (email) DO NOTHING');
$added = 0;
foreach ([['Марина Регистратор', 'registrar2@vet.example', 'registrar'], ['Петров (врач)', 'doctor2@vet.example', 'doctor'],
          ['Сидорова (врач)', 'doctor3@vet.example', 'doctor']] as [$name, $email, $role]) {
    $add->execute(['name' => $name, 'email' => $email, 'role' => $role, 'hash' => $hash]);
    $added += $add->rowCount();
}
if ($added > 0) {
    echo "добавлено сотрудников для тестовых событий: $added\n";
}
$users = $pdo->query("SELECT id, name, email, role FROM users WHERE email LIKE '%@vet.example' ORDER BY id")->fetchAll();
$byEmail = array_column($users, null, 'email');
$staff = [                                                                     // кто какую долю работы делает
    'registrar@vet.example'  => 0.30,
    'registrar2@vet.example' => 0.22,
    'doctor@vet.example'     => 0.17,
    'doctor2@vet.example'    => 0.13,
    'doctor3@vet.example'    => 0.10,
    'admin@vet.example'      => 0.08,
];
$staff = array_filter($staff, fn($email) => isset($byEmail[$email]), ARRAY_FILTER_USE_KEY);
if (!$staff) {
    fwrite(STDERR, "В базе нет сотрудников: сначала php bin/reset-db.php\n");
    exit(1);
}
$ips = [];
$n = 0;
foreach (array_keys($staff) as $email) {
    $ips[$email] = '192.168.10.' . (11 + $n++);                                // у каждого свой компьютер в клинике
}

// Выбор по весам: weighted(['a' => 3, 'b' => 1]) вернёт 'a' в три раза чаще, чем 'b'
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

function chance(float $p): bool
{
    return mt_rand() / mt_getrandmax() < $p;
}

// ----- дни и часы -----
$today = new DateTimeImmutable('today');
$cutoff = new DateTimeImmutable(date('Y-m-d H:00:00'));                       // «сейчас», округлённое до часа
$dayWeights = [];
for ($d = 0; $d < $days; $d++) {
    $dow = (int) $today->modify("-$d days")->format('N');
    $dayWeights[$d] = ($dow === 7 ? 0.35 : ($dow === 6 ? 0.7 : 1.0)) * (1.0 + 0.01 * ($days - $d));   // клиника понемногу растёт
}
$hourWeights = [0 => 0.03, 1 => 0.02, 2 => 0.02, 3 => 0.02, 4 => 0.02, 5 => 0.03, 6 => 0.1, 7 => 0.6, 8 => 3, 9 => 7, 10 => 10, 11 => 10,
                12 => 8, 13 => 6, 14 => 6, 15 => 7, 16 => 8, 17 => 9.5, 18 => 9, 19 => 6, 20 => 3, 21 => 1, 22 => 0.2, 23 => 0.05];
$passed = 0.0;
foreach ($hourWeights as $hour => $w) {
    $passed += $hour <= (int) date('G') ? $w : 0;
}
$dayWeights[0] *= max(0.05, $passed / array_sum($hourWeights));               // сегодняшний день ещё не закончился

// День «аварии» — ближайший будний день не позже недели назад; ночь подбора пароля — за 6 дней до сегодня
$incidentDay = 3;
while ((int) $today->modify("-$incidentDay days")->format('N') >= 6) {
    $incidentDay++;
}
$bruteDay = $incidentDay === 6 ? 7 : 6;

$mix = [
    'registrar' => ['login' => 10, 'logout' => 7, 'login_failed' => 2.5, 'appointment_created' => 28, 'appointment_updated' => 22,
                    'owner_created' => 4, 'owner_updated' => 2, 'animal_created' => 6, 'animal_updated' => 3],
    'doctor'    => ['login' => 10, 'logout' => 7, 'login_failed' => 2, 'appointment_updated' => 40, 'report_requested' => 1.5, 'report_downloaded' => 1.2],
    'admin'     => ['login' => 10, 'logout' => 7, 'login_failed' => 1, 'appointment_deleted' => 2, 'doctor_created' => 0.5, 'doctor_updated' => 2,
                    'doctor_deleted' => 0.2, 'user_created' => 0.6, 'user_updated' => 1, 'user_deleted' => 0.2, 'owner_deleted' => 0.6,
                    'animal_deleted' => 0.6, 'report_requested' => 4, 'report_downloaded' => 3.5],
];
$animals = ['Рекс', 'Мурка', 'Бобик', 'Кеша', 'Барсик', 'Луна', 'Тиша', 'Граф', 'Соня', 'Чарли', 'Пушок', 'Ричи'];
$reasons = ['Плановый осмотр', 'Вакцинация', 'Повторный осмотр', 'Обработка раны', 'Стрижка когтей', 'Чистка ушей', 'УЗИ', 'Анализ крови'];
$owners = ['Иванов И.И.', 'Петрова А.А.', 'Сидоров С.С.', 'Кузнецова М.В.', 'Смирнов П.Р.', 'Орлова Е.Н.'];

// ----- генерация -----
$rows = [];
$add = function (DateTimeImmutable $at, string $type, ?array $user, ?string $entityType, ?int $entityId, string $description, array $details, ?string $ip)
    use (&$rows): void {
    $rows[] = [$at->format('Y-m-d H:i:sP'), $type, Events::TYPES[$type], $user['id'] ?? null, $entityType, $entityId, $description,
               json_encode(['synthetic' => true] + $details, JSON_UNESCAPED_UNICODE), $ip, bin2hex(random_bytes(8))];
};

// Подбор пароля: 60 попыток за 40 минут с одного чужого адреса, ночью
$bruteStart = $today->modify("-$bruteDay days")->setTime(2, 13, 0);
for ($i = 0; $i < 60 && $bruteStart <= $cutoff; $i++) {
    $email = $i % 3 === 0 ? 'director@vet.example' : 'admin@vet.example';
    $user = $byEmail[$email] ?? null;
    $add($bruteStart->modify('+' . (int) ($i * 40 + mt_rand(0, 30)) . ' seconds'), 'login_failed', $user, 'user', $user['id'] ?? null,
        'Неудачная попытка входа: ' . $email, ['email' => $email, 'reason' => $user ? 'wrong_password' : 'unknown_email'], '198.51.100.23');
}

while (count($rows) < $count) {
    do {
        $d = (int) weighted($dayWeights);
        $h = (int) weighted($hourWeights);
        $at = $today->modify("-$d days")->setTime($h, mt_rand(0, 59), mt_rand(0, 59));
    } while ($at > $cutoff);

    $email = (string) weighted($staff);
    $user = $byEmail[$email];
    $ip = $ips[$email];

    // Ошибки сервера: обычно редкие, в день аварии с 14 до 16 — Redis недоступен
    $outage = $d === $incidentDay && $h >= 14 && $h < 16;
    if (chance($outage ? 0.35 : 0.006)) {
        $path = ['/api/appointments', '/api/appointments/' . mt_rand(1, 500), '/api/reports', '/api/animals', '/api/doctors'][mt_rand(0, 4)];
        [$msg, $class, $code] = $outage
            ? ['Очередь недоступна: Redis не отвечает (127.0.0.1:6379)', 'RuntimeException', 503]
            : [['Таймаут запроса к базе данных', 'PDOException', 500], ['Недопустимые данные в отчёте', 'RuntimeException', 500],
               ['Undefined array key "doctor"', 'ErrorException', 500]][mt_rand(0, 2)];
        $add($at, 'server_error', chance(0.85) ? $user : null, null, null, 'Ошибка сервера: ' . $msg,
            ['class' => $class, 'method' => $path === '/api/doctors' || $path === '/api/animals' ? 'GET' : ['GET', 'POST', 'PATCH'][mt_rand(0, 2)],
             'path' => $path, 'code' => $code], $ip);
        continue;
    }

    $type = (string) weighted($mix[$user['role']]);
    $aid = mt_rand(1, 5000);
    $animal = $animals[mt_rand(0, count($animals) - 1)];
    $reason = $reasons[mt_rand(0, count($reasons) - 1)];
    switch ($type) {
        case 'login':
            $add($at, $type, $user, 'user', $user['id'], 'Вход в систему: ' . $user['name'], ['email' => $user['email'], 'role' => $user['role']], $ip);
            break;
        case 'logout':
            $add($at, $type, $user, 'user', $user['id'], 'Выход из системы: ' . $user['name'], [], $ip);
            break;
        case 'login_failed':
            $add($at, $type, $user, 'user', $user['id'], 'Неудачная попытка входа: ' . $user['email'], ['email' => $user['email'], 'reason' => 'wrong_password'], $ip);
            break;
        case 'appointment_created':
            $date = $at->modify('+' . mt_rand(0, 14) . ' days')->setTime(mt_rand(9, 19), [0, 30][mt_rand(0, 1)])->format('Y-m-d\TH:i');
            $add($at, $type, $user, 'appointment', $aid, "Запись на приём №$aid: $animal, «{$reason}»",
                ['animal_id' => mt_rand(1, 5000), 'doctor_id' => mt_rand(1, 50), 'date' => $date, 'title' => $reason], $ip);
            if (chance(0.8)) {                                                 // у владельца есть почта — воркер отправит письмо
                $add($at->modify('+' . mt_rand(1, 4) . ' seconds'), 'notification_sent', null, 'appointment', $aid,
                    "Отправлено письмо «Вы записаны на приём» по приёму №$aid", ['job_id' => bin2hex(random_bytes(8)), 'event' => 'created', 'attempt' => 1], null);
            }
            break;
        case 'appointment_updated':
            if ($user['role'] === 'doctor') {
                $change = chance(0.9) ? ['status', 'done'] : ['title', null];
            } else {
                $c = (string) weighted(['date' => 6, 'cancelled' => 3, 'doctor_id' => 1.5, 'title' => 1]);   // перенос, отмена, другой врач, причина
                $change = $c === 'cancelled' ? ['status', 'cancelled'] : [$c, null];
            }
            $details = ['changed' => [$change[0]]];
            if ($change[0] === 'status') {
                $details['status'] = ['scheduled', $change[1]];
            }
            $add($at, $type, $user, 'appointment', $aid, "Изменён приём №$aid ({$change[0]})", $details, $ip);
            if (($change[0] === 'status' || $change[0] === 'date') && chance(0.8)) {
                $event = $change[0] === 'date' ? 'rescheduled' : $change[1];
                $subject = ['rescheduled' => 'Приём перенесён', 'cancelled' => 'Приём отменён', 'done' => 'Приём проведён'][$event];
                $add($at->modify('+' . mt_rand(1, 4) . ' seconds'), 'notification_sent', null, 'appointment', $aid,
                    "Отправлено письмо «{$subject}» по приёму №$aid", ['job_id' => bin2hex(random_bytes(8)), 'event' => $event, 'attempt' => 1], null);
            }
            break;
        case 'appointment_deleted':
            $add($at, $type, $user, 'appointment', $aid, "Удалён приём №$aid", ['title' => $reason, 'animal' => $animal], $ip);
            break;
        case 'report_requested':
            $rid = mt_rand(1, 900);
            $add($at, $type, $user, 'report', $rid, "Заказан отчёт по приёмам №$rid", ['date_from' => null, 'date_to' => null, 'status' => chance(0.5) ? 'done' : null], $ip);
            $seconds = round(3 + mt_rand(0, 150) / 100, 2);
            $add($at->modify('+' . (int) ceil($seconds) . ' seconds'), 'report_built', $user, 'report', $rid, "Построен отчёт №$rid",
                ['job_id' => bin2hex(random_bytes(8)), 'rows_count' => mt_rand(150000, 500008), 'seconds' => $seconds, 'attempt' => 1], null);
            break;
        case 'report_downloaded':
            $rid = mt_rand(1, 900);
            $add($at, $type, $user, 'report', $rid, "Скачан отчёт №$rid", ['rows_count' => mt_rand(150000, 500008), 'own' => chance(0.85)], $ip);
            break;
        default:                                                               // владельцы, животные, врачи, пользователи
            [$entity, $action] = explode('_', $type);
            $id = mt_rand(1, $entity === 'doctor' ? 50 : ($entity === 'user' ? 12 : 5000));
            $what = ['owner' => 'владелец', 'animal' => 'животное', 'doctor' => 'врач', 'user' => 'пользователь'][$entity];
            $verb = ['created' => 'Новый', 'updated' => 'Изменён', 'deleted' => 'Удалён'][$action];
            $name = $entity === 'animal' ? $animal : ($entity === 'owner' ? $owners[mt_rand(0, 5)] : "№$id");
            $details = $action === 'updated' ? ['changed' => [['owner' => 'phone', 'animal' => 'breed', 'doctor' => 'is_active', 'user' => 'role'][$entity]]] : ['name' => $name];
            $add($at, $type, $user, $entity, $id, "$verb $what: $name", $details, $ip);
    }
}

// Пара задач, которые воркер так и не выполнил: в день аварии письма не уходили
for ($i = 0; $i < 3; $i++) {
    $at = $today->modify("-$incidentDay days")->setTime(14, 20 + $i * 9, mt_rand(0, 59));
    if ($at <= $cutoff) {
        $add($at, 'job_failed', null, null, null, 'Задача «notification» ушла в «мёртвую» очередь default',
            ['job_id' => bin2hex(random_bytes(8)), 'type' => 'notification', 'queue' => 'default', 'attempts' => 3, 'error' => 'Redis не отвечает'], null);
    }
}

usort($rows, fn($a, $b) => strcmp($a[0], $b[0]));                               // номера событий растут вместе со временем

$pdo->beginTransaction();
foreach (array_chunk($rows, 500) as $chunk) {
    $sql = 'INSERT INTO events (occurred_at, type, category, user_id, entity_type, entity_id, description, details, ip, request_id) VALUES '
         . implode(', ', array_fill(0, count($chunk), '(?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'));
    $pdo->prepare($sql)->execute(array_merge(...$chunk));
}
$pdo->commit();
$pdo->exec('ANALYZE events');

echo 'создано событий: ' . count($rows) . " за $days дней (авария: " . $today->modify("-$incidentDay days")->format('Y-m-d')
    . ', подбор пароля: ' . $today->modify("-$bruteDay days")->format('Y-m-d') . ")\n";
foreach ($pdo->query("SELECT type, COUNT(*) AS n FROM events WHERE details->>'synthetic' = 'true' GROUP BY type ORDER BY n DESC") as $r) {
    printf("  %-20s %7d\n", $r['type'], $r['n']);
}
