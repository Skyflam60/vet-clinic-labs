<?php
// app/Jobs/AiSummaryJob.php — фоновая задача «составить резюме проекта с помощью AI».
//
// Почему в фоне: запрос к модели занимает секунды, а резюме проекта ещё и собирает данные всех его задач. Пользователь не должен ждать:
// обработчик запроса (AiApiController::createProjectSummary) создаёт запись в ai_jobs и отвечает кодом 202, а воркер выполняет эту задачу.
// Данные задачи (payload): job_id — номер записи в таблице ai_jobs.

declare(strict_types=1);

namespace App\Jobs;

use App\Ai\AiException;
use App\Ai\AiFeatures;
use App\Ai\AiService;
use App\Models\AiJobRepository;
use App\Models\ProjectRepository;
use App\Models\TaskRepository;

final class AiSummaryJob
{
    public function handle(array $payload, string $jobId, int $attempt): void
    {
        $id = (int) $payload['job_id'];
        $jobs = new AiJobRepository();
        $job = $jobs->find($id);
        if ($job === null) {
            return;                                                      // запись удалили (например, вместе с участником): делать нечего
        }

        $jobs->markProcessing($id);                                      // статус processing: клиент видит, что работа началась
        try {
            $project = (new ProjectRepository())->find((int) $job['entity_id']);
            if ($project === null) {
                throw new \RuntimeException('Проект не найден');
            }
            $tasks = (new TaskRepository())->list('', (int) $project['id'], '', 'id', 100, 0)['rows'];
            $answer = AiService::ask('project_summary', AiFeatures::projectSummaryPrompt($project, $tasks), [
                'user_id' => $job['user_id'], 'entity_type' => 'project', 'entity_id' => (int) $project['id'],
            ]);
            $jobs->markDone($id, $answer['text']);                       // статус done: ответ модели лежит в result
        } catch (AiException $e) {
            // AiService уже сделал все повторы. Повторять задачу в очереди ещё раз не нужно: сообщаем причину и заканчиваем.
            $jobs->markFailed($id, 'AI-сервис: ' . $e->getMessage());
        } catch (\Throwable $e) {
            $jobs->markFailed($id, $e->getMessage());
            throw $e;                                                    // непредвиденная ошибка: пусть воркер решит, повторять ли
        }
    }
}
