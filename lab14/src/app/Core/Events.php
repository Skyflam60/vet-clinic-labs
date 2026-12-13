<?php
// app/Core/Events.php — журнал событий ветеринарной клиники (таблица events; ЛР №12, в ЛР №14 добавлена выгрузка в ClickHouse).
//
// Событие — запись о том, что уже произошло: «регистратор записала Рекса на приём», «врач отметил приём проведённым»,
// «неудачная попытка входа», «сервер вернул ошибку». Журнал только дополняется: записи не изменяют и не удаляют.
// Правила:
//   1) журнал не ломает приложение: ошибка записи уходит в error_log, а запрос пользователя продолжается;
//   2) секретов в журнале нет: пароли и токены удаляются из details, в том числе во вложенных массивах;
//   3) событие пишется только после успешного действия (404, 409, 422 — не события).

declare(strict_types=1);

namespace App\Core;

use App\Jobs\Jobs;

final class Events
{
    // Типы событий и их категории:
    //   auth   — вход и выход
    //   data   — изменение данных клиники
    //   report — заказ и скачивание отчётов
    //   job    — фоновые задачи воркера (ЛР №11)
    //   system — ошибки и сбои приложения
    public const TYPES = [
        'login'               => 'auth',
        'logout'              => 'auth',
        'login_failed'        => 'auth',
        'appointment_created' => 'data',
        'appointment_updated' => 'data',
        'appointment_deleted' => 'data',
        'animal_created'      => 'data',
        'animal_updated'      => 'data',
        'animal_deleted'      => 'data',
        'owner_created'       => 'data',
        'owner_updated'       => 'data',
        'owner_deleted'       => 'data',
        'doctor_created'      => 'data',
        'doctor_updated'      => 'data',
        'doctor_deleted'      => 'data',
        'user_created'        => 'data',
        'user_updated'        => 'data',
        'user_deleted'        => 'data',
        'report_requested'    => 'report',
        'report_downloaded'   => 'report',
        'notification_sent'   => 'job',
        'report_built'        => 'job',
        'job_failed'          => 'job',
        'server_error'        => 'system',
        'search'              => 'search',   // поисковый запрос (лабораторная работа №13)
    ];

    // Ключи, значения которых нельзя записывать в журнал (сравниваются без учёта регистра)
    public const SECRET_KEYS = ['password', 'password_hash', 'token', 'authorization', 'secret'];

    // Номер запроса: одинаковый у всех событий одного запроса, клиент получает его в заголовке X-Request-Id
    public static function requestId(): string
    {
        static $id = null;
        return $id ??= bin2hex(random_bytes(8));
    }

    // Записывает событие. $options (всё необязательно):
    //   'user_id'     — кто выполнил действие; не указан — вошедший участник по токену запроса (у воркера — никто)
    //   'entity_type' — над чем: appointment, animal, owner, doctor, user, report
    //   'entity_id'   — номер объекта
    //   'details'     — дополнительные данные (массив, хранится как JSONB; секретные ключи удаляются)
    public static function log(string $type, string $description, array $options = []): void
    {
        try {
            if (!isset(self::TYPES[$type])) {
                error_log('Журнал событий: неизвестный тип «' . $type . '»');
                return;
            }
            $userId = array_key_exists('user_id', $options) ? $options['user_id'] : (PHP_SAPI === 'cli' ? null : (current_user()['id'] ?? null));
            $details = self::clean($options['details'] ?? []);
            $stmt = Database::connection()->prepare(
                'INSERT INTO events (type, category, user_id, entity_type, entity_id, description, details, ip, request_id)
                 VALUES (:type, :category, :user_id, :entity_type, :entity_id, :description, :details, :ip, :request_id)'
            );
            $stmt->execute([
                'type'        => $type,
                'category'    => self::TYPES[$type],
                'user_id'     => $userId,
                'entity_type' => $options['entity_type'] ?? null,
                'entity_id'   => $options['entity_id'] ?? null,
                'description' => $description,
                'details'     => json_encode($details === [] ? new \stdClass() : $details, JSON_UNESCAPED_UNICODE),
                'ip'          => $_SERVER['REMOTE_ADDR'] ?? null,
                'request_id'  => self::requestId(),
            ]);
        } catch (\Throwable $e) {
            error_log('Журнал событий: не удалось записать «' . $type . '»: ' . $e->getMessage());
            return;
        }
        self::scheduleExport();                                          // событие записано: просим воркера перенести его в ClickHouse
    }

    // Просит воркера перенести новые события в ClickHouse (лабораторная работа №14, задание 3.2).
    // Задача ставится НЕ на каждое событие: в час пик регистратура создаёт сотни событий, и тысячи одинаковых задач только
    // забили бы очередь. Достаточно одной ожидающей: когда воркер до неё дойдёт, он перенесёт всё накопившееся («склейка» задач).
    //   SET export:scheduled 1 NX EX 60 — записать ключ, только если его ещё нет (NX), и пусть он сам исчезнет через 60 секунд (EX):
    //   если задача потерялась (Redis перезапустили, воркер упал), через минуту можно поставить новую.
    // Команда возвращает true только тому, кто записал ключ первым: он и ставит задачу. Воркер удаляет ключ, когда берётся за дело.
    public static function scheduleExport(): void
    {
        if (!config('clickhouse')['enabled']) {
            return;                                                      // выгрузка выключена (CLICKHOUSE_ENABLED=0)
        }
        try {
            if (Queue::redis()->set('export:scheduled', '1', ['nx', 'ex' => 60])) {
                Jobs::dispatch('events_export', []);
            }
        } catch (\Throwable $e) {
            error_log('Журнал событий: выгрузка не поставлена в очередь: ' . $e->getMessage());   // запрос пользователя продолжается
        }
    }

    // Копия $details без секретных ключей, в том числе во вложенных массивах
    public static function clean(array $details): array
    {
        $clean = [];
        foreach ($details as $key => $value) {
            if (is_string($key) && in_array(strtolower($key), self::SECRET_KEYS, true)) {
                continue;
            }
            $clean[$key] = is_array($value) ? self::clean($value) : $value;
        }
        return $clean;
    }

    // Какие поля изменились: сравнение записи до и после изменения
    public static function changed(array $before, array $after, array $fields): array
    {
        return array_values(array_filter($fields, fn(string $f): bool => ($before[$f] ?? null) != ($after[$f] ?? null)));
    }
}
