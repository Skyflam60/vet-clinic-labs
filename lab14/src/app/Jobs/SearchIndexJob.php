<?php
// app/Jobs/SearchIndexJob.php — фоновая задача «search_index»: приводит поисковую копию приёмов в OpenSearch
// в соответствие с PostgreSQL (лабораторная работа №13).
// Её ставят в очередь контроллеры, когда приём создали, изменили или удалили, а также когда изменили животное,
// владельца или врача (их имена хранятся внутри документов приёмов).
//
// В задаче лежит только НОМЕР (что проверить), а не данные (что изменилось). Воркер сам смотрит в базу, какова запись
// сейчас: есть — кладёт свежую версию, нет — удаляет документ. Поэтому порядок задач не важен, а повтор безопасен.
//   {"appointment_id": 5}                       — один приём
//   {"animal_id": 1} | {"owner_id": 2} | {"doctor_id": 3}   — все приёмы этого животного, владельца или врача

declare(strict_types=1);

namespace App\Jobs;

use App\Core\Search;

final class SearchIndexJob
{
    // Недоступность OpenSearch не считается ошибкой задачи (изменено в ЛР №14): без запущенного OpenSearch воркер не должен
    // заваливать «мёртвую» очередь, а выгрузка событий в ClickHouse, которая идёт в той же очереди, не должна зависеть от поиска.
    // Поисковая копия просто отстаёт; когда OpenSearch заработает, её приводит в порядок php bin/reindex.php.
    public function handle(array $payload, string $jobId, int $attempt): void
    {
        try {
            $this->update($payload);
        } catch (\RuntimeException $e) {
            if ($e->getCode() !== 503) {
                throw $e;                                  // настоящая ошибка: пусть воркер повторит задачу
            }
            error_log('Обновление поиска отложено: ' . $e->getMessage());
        }
    }

    private function update(array $payload): void
    {
        if (isset($payload['appointment_id'])) {
            $id = (int) $payload['appointment_id'];
            $doc = Search::appointmentDocument($id);       // какой приём в базе ПРЯМО СЕЙЧАС
            if ($doc === null) {
                Search::deleteDocument($id);               // приёма нет — нет и документа
            } else {
                Search::indexDocument($doc);               // есть — свежая версия (повтор безопасен)
            }
            return;
        }
        foreach (['animal_id', 'owner_id', 'doctor_id'] as $field) {
            if (isset($payload[$field])) {
                Search::syncAppointments(Search::relatedIds($field, (int) $payload[$field]));
                return;
            }
        }
        throw new \InvalidArgumentException('search_index: в задаче нет appointment_id, animal_id, owner_id или doctor_id', 422);
    }
}
