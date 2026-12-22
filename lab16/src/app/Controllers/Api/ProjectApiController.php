<?php
// app/Controllers/Api/ProjectApiController.php — REST API ресурса «проекты» (/api/projects).
// Читать проекты может любой вошедший участник, создавать, изменять и удалять — только руководитель.

declare(strict_types=1);

namespace App\Controllers\Api;

use App\Core\Events;
use App\Jobs\Jobs;
use App\Models\CachedProjectRepository;
use App\Models\ProjectRepository;
use App\Models\TaskRepository;

final class ProjectApiController
{
    private ProjectRepository $projects;
    private TaskRepository $tasks;

    public function __construct()
    {
        $this->projects = new CachedProjectRepository();    // проекты с кешем (вместо обычного ProjectRepository)
        $this->tasks = new TaskRepository();
    }

    // GET /api/projects
    public function index(): void
    {
        json_response($this->projects->all());
    }

    // GET /api/projects/2
    public function show(string $id): void
    {
        $project = $this->projects->find((int) $id);
        if ($project === null) {
            json_error('Проект не найден', 404);
        }
        json_response($project);
    }

    // GET /api/projects/2/tasks — вложенный ресурс: задачи проекта
    //   Постранично: ?limit=50&offset=100 (по умолчанию 100 задач, не больше 500); общее число задач проекта — в заголовке X-Total-Count.
    public function tasks(string $id): void
    {
        if ($this->projects->find((int) $id) === null) {
            json_error('Проект не найден', 404);
        }
        $limit = is_string($_GET['limit'] ?? null) && ctype_digit($_GET['limit']) ? min(max((int) $_GET['limit'], 1), 500) : 100;
        $offset = is_string($_GET['offset'] ?? null) && ctype_digit($_GET['offset']) ? (int) $_GET['offset'] : 0;
        header('X-Total-Count: ' . $this->tasks->countByProject((int) $id));
        json_response($this->tasks->byProject((int) $id, $limit, $offset));
    }

    // POST /api/projects
    public function store(): void
    {
        require_role('manager');
        $data = json_input();
        $errors = $this->validate($data);
        if ($errors) {
            json_error('Ошибка проверки данных', 422, $errors);
        }

        $project = $this->projects->add($this->clean($data));
        Events::log('project_created', 'Создан проект «' . $project['title'] . '»', ['entity_type' => 'project', 'entity_id' => $project['id'], 'details' => ['title' => $project['title']]]);
        header('Location: /api/projects/' . $project['id']);
        json_response($project, 201);
    }

    // PUT или PATCH /api/projects/2
    public function update(string $id): void
    {
        require_role('manager');
        $project = $this->projects->find((int) $id);
        if ($project === null) {
            json_error('Проект не найден', 404);
        }

        $data = array_merge($project, json_input());
        $errors = $this->validate($data);
        if ($errors) {
            json_error('Ошибка проверки данных', 422, $errors);
        }

        $updated = $this->projects->update($project['id'], $this->clean($data));
        Events::log('project_updated', 'Изменён проект №' . $updated['id'], ['entity_type' => 'project', 'entity_id' => $updated['id'], 'details' => ['title' => $updated['title']]]);
        if ($project['title'] !== $updated['title']) {                  // название проекта хранится в документе каждой его задачи
            Jobs::dispatch('search_index', ['project_id' => $updated['id']]);
        }
        json_response($updated);
    }

    // DELETE /api/projects/2
    public function destroy(string $id): void
    {
        require_role('manager');
        $project = $this->projects->find((int) $id);       // один раз: проект нужен и для проверки, и для журнала (после удаления его уже не найти)
        if ($project === null) {
            json_error('Проект не найден', 404);
        }
        if ($this->tasks->countByProject((int) $id) > 0) {   // считаем задачи, а не загружаем их все: у проекта их могут быть тысячи
            // Нельзя удалить проект, у которого есть задачи: 409 Conflict («конфликт с текущим состоянием»)
            json_error('Нельзя удалить проект: в нём есть задачи', 409);
        }
        $this->projects->delete((int) $id);
        Events::log('project_deleted', 'Удалён проект №' . (int) $id . ' «' . $project['title'] . '»', ['entity_type' => 'project', 'entity_id' => (int) $id, 'details' => ['title' => $project['title']]]);
        no_content();
    }

    private function clean(array $data): array
    {
        return [
            'title'       => trim($data['title']),
            'description' => trim((string) ($data['description'] ?? '')),
        ];
    }

    private function validate(array $data): array
    {
        $errors = [];
        if (!is_string($data['title'] ?? null) || mb_strlen(trim($data['title'])) < 3) {
            $errors['title'] = 'Название — не короче 3 символов';
        }
        if (isset($data['description']) && !is_string($data['description'])) {
            $errors['description'] = 'Описание должно быть строкой';
        }
        return $errors;
    }
}
