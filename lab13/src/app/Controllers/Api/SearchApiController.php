<?php
// app/Controllers/Api/SearchApiController.php — полнотекстовый поиск по приёмам: GET /api/search (лабораторная работа №13)
//
//   GET /api/search?q=вакцинация                    слова для поиска (обязательно)
//   GET /api/search?q=рана&status=done              фильтр по статусу (scheduled, done, cancelled)
//   GET /api/search?q=осмотр&doctor_id=1            фильтр по врачу;  &animal_id=1 — по животному
//   GET /api/search?q=осмотр&species=cat            фильтр по виду животного (dog, cat, bird, rodent, other)
//   GET /api/search?q=осмотр&limit=10&offset=20     страница результатов (по умолчанию 10, не больше 100)
//
// Ищет по причине обращения, кличке, породе, владельцу, врачу и его специальности, жалобам, диагнозу и назначениям.
// Ответ: {"query": "...", "engine": "opensearch", "total": 3, "took_ms": 4, "message": null, "facets": {...}, "results": [...]};
// в каждом результате — поля приёма, score (насколько приём подходит запросу) и highlight (фрагменты с <mark>).
// Заголовки: X-Total-Count (всего найдено) и X-Search-Engine (opensearch или postgres — упрощённый запасной поиск).
// Искать может любой вошедший сотрудник: все сотрудники клиники видят все приёмы. Каждый поиск пишется в журнал (тип search).

declare(strict_types=1);

namespace App\Controllers\Api;

use App\Core\Events;
use App\Core\Search;
use App\Models\AppointmentRepository;

final class SearchApiController
{
    private const STATUSES = ['scheduled', 'done', 'cancelled'];
    private const SPECIES = ['dog', 'cat', 'bird', 'rodent', 'other'];

    public function index(): void
    {
        $q = query_string('q');
        $filters = [
            'status'    => query_string('status'),
            'species'   => query_string('species'),
            'doctor_id' => query_int('doctor_id'),
            'animal_id' => query_int('animal_id'),
        ];
        $limit = min(max(query_int('limit') ?? 10, 1), 100);
        $offset = query_int('offset') ?? 0;

        $errors = [];
        if ($q === '') {
            $errors['q'] = 'Введите поисковый запрос';
        } elseif (mb_strlen($q) > 200) {
            $errors['q'] = 'Слишком длинный запрос (не больше 200 символов)';
        }
        if ($filters['status'] !== '' && !in_array($filters['status'], self::STATUSES, true)) {
            $errors['status'] = 'Статус: scheduled, done или cancelled';
        }
        if ($filters['species'] !== '' && !in_array($filters['species'], self::SPECIES, true)) {
            $errors['species'] = 'Вид: dog, cat, bird, rodent или other';
        }
        if ($errors) {
            json_error('Ошибка проверки данных', 422, $errors);
        }

        $started = microtime(true);
        $found = $this->find($q, $filters, $limit, $offset);
        $ms = (int) round((microtime(true) - $started) * 1000);
        $payload = [
            'query'   => $q,
            'engine'  => $found['engine'],
            'total'   => $found['total'],
            'took_ms' => $ms,
            'message' => $found['total'] === 0
                ? 'По запросу «' . $q . '» приёмов не найдено. Проверьте написание или попробуйте другие слова: кличку, причину, диагноз.'
                : null,
            'facets'  => $found['facets'] ?? null,          // группировка: сколько найдено по статусам и видам (у запасного поиска — null)
            'results' => $found['results'],
        ];

        // Журнал поиска: что ищут, сколько находят, как быстро. Запрос обрезается: в нём могут быть личные данные.
        Events::log('search', 'Поиск: «' . mb_substr($q, 0, 100) . '» (найдено: ' . $found['total'] . ')', [
            'details' => ['q' => mb_substr($q, 0, 200), 'found' => $found['total'], 'took_ms' => $ms, 'engine' => $found['engine']],
        ]);

        header('X-Total-Count: ' . $payload['total']);
        header('X-Search-Engine: ' . $payload['engine']);
        json_response($payload);
    }

    // Поиск в OpenSearch, а если он недоступен (исключение 503) — запасной поиск в PostgreSQL.
    // Другие ошибки (неверный запрос, ошибка в коде) не прячутся: иначе их никто не заметит.
    private function find(string $q, array $filters, int $limit, int $offset): array
    {
        $forced = config('debug') && ($_SERVER['HTTP_X_SEARCH_MODE'] ?? '') === 'postgres';   // принудительный запасной режим (для проверок)
        if (!$forced && config('search')['enabled']) {
            try {
                return ['engine' => 'opensearch'] + Search::search($q, $filters, $limit, $offset);
            } catch (\RuntimeException $e) {
                if ($e->getCode() !== 503) {
                    throw $e;
                }
                error_log('Поиск: OpenSearch недоступен, используется PostgreSQL: ' . $e->getMessage());
            }
        }
        return $this->findInPostgres($q, $filters, $limit, $offset);
    }

    // Запасной поиск в PostgreSQL: ILIKE по причине обращения (тот же, что в GET /api/appointments?q=...),
    // без основ слов, опечаток, оценки и подсветки. Ответ того же вида, поэтому клиент не замечает подмены.
    private function findInPostgres(string $q, array $filters, int $limit, int $offset): array
    {
        // Фильтр по виду животного запасной поиск не умеет (в таблице приёмов вида нет): он только для OpenSearch
        $result = (new AppointmentRepository())->search($filters['status'], $filters['animal_id'], $filters['doctor_id'], $q, '-date', $limit, $offset);
        $results = array_map(fn(array $a): array => [
            'id'        => $a['id'],
            'title'     => $a['title'],
            'date'      => $a['date'],
            'status'    => $a['status'],
            'animal_id' => $a['animal_id'],
            'animal'    => $a['animal'],
            'species'   => null,
            'breed'     => null,
            'owner'     => $a['owner'],
            'doctor_id' => $a['doctor_id'],
            'doctor'    => $a['doctor'],
            'diagnosis' => null,
            'score'     => null,                       // PostgreSQL не оценивает релевантность
            'highlight' => new \stdClass(),
        ], $result['rows']);
        return ['engine' => 'postgres', 'total' => $result['total'], 'results' => $results];
    }
}
