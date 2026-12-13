<?php
// app/Core/Search.php — полнотекстовый поиск по приёмам ветеринарной клиники в OpenSearch (лабораторная работа №13).
//
// OpenSearch — отдельный сервер, который умеет искать по тексту: находит «вакцинацию» по запросу «вакцинация», прощает опечатки
// («вакцинацыя»), упорядочивает результаты по релевантности и подсвечивает найденные слова.
// PostgreSQL остаётся главным хранилищем («источником правды»), а OpenSearch хранит только поисковую копию приёмов.
//
// Документ поиска — один приём вместе со всем, по чему его ищут сотрудники клиники:
//   причина обращения (title), кличка, вид и порода животного, имя владельца, врач и его специальность,
//   а для проведённых приёмов — жалобы, диагноз и назначения из медицинской записи.
//
// Как это устроено:
//   • Приложение общается с OpenSearch по HTTP: отправляет JSON, получает JSON (метод request()).
//   • Индекс называется appointments_v<время>, а приложение обращается к нему по ПСЕВДОНИМУ appointments.
//     При полной переиндексации (reindexAll) строится новый индекс, и псевдоним переключается на него одной операцией.
//   • Копия обновляется фоновой задачей search_index (app/Jobs/SearchIndexJob.php) при каждом изменении приёма,
//     а также при изменении животного, владельца или врача: их имена хранятся внутри документов приёмов.

declare(strict_types=1);

namespace App\Core;

final class Search
{
    // Имя псевдонима: приложение всегда обращается к нему
    public static function alias(): string
    {
        return config('search')['index'];
    }

    // ---------------------------------------------------------------------
    // Часть 1. Подключение
    // ---------------------------------------------------------------------

    // Отправляет запрос OpenSearch и возвращает ['status' => код ответа, 'json' => разобранный ответ или null].
    //   $method — 'GET', 'PUT', 'POST', 'DELETE';  $path — адрес внутри OpenSearch, например '/appointments/_search';
    //   $body   — тело: массив превращается в JSON; строка отправляется как есть (так передаётся пакет для _bulk);
    //   $query  — параметры адреса, например ['refresh' => 'wait_for'].
    // Если OpenSearch не отвечает (не запущен, неверный порт), бросает исключение с кодом 503, как Queue::redis().
    public static function request(string $method, string $path, array|string|null $body = null, array $query = []): array
    {
        $c = config('search');
        $url = $c['url'] . $path . ($query ? '?' . http_build_query($query) : '');
        $headers = ['Accept: application/json'];
        if ($body !== null) {
            $headers[] = 'Content-Type: ' . (is_string($body) ? 'application/x-ndjson' : 'application/json');
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_CONNECTTIMEOUT => $c['connect_timeout'],   // недоступный сервер не «вешает» запрос дольше секунды
            CURLOPT_TIMEOUT        => $c['timeout'],
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, is_string($body) ? $body : json_encode($body, JSON_UNESCAPED_UNICODE));
        }
        $text = curl_exec($ch);
        if ($text === false) {
            $error = curl_error($ch);
            curl_close($ch);
            throw new \RuntimeException('Поиск недоступен: OpenSearch не отвечает (' . $c['url'] . '): ' . $error, 503);
        }
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return ['status' => $status, 'json' => json_decode((string) $text, true)];
    }

    // Отвечает ли OpenSearch: true — да, false — нет. Исключение 503 перехватывается: проверка не падает.
    public static function ping(): bool
    {
        try {
            $r = self::request('GET', '/');
            return $r['status'] === 200 && isset($r['json']['version']['number']);
        } catch (\RuntimeException $e) {
            return false;
        }
    }

    // Версия OpenSearch для вывода в скриптах
    public static function version(): string
    {
        try {
            return (string) (self::request('GET', '/')['json']['version']['number'] ?? '?');
        } catch (\RuntimeException $e) {
            return '?';
        }
    }

    // ---------------------------------------------------------------------
    // Часть 2. Индекс и пакетная загрузка
    // ---------------------------------------------------------------------

    // Структура индекса (mapping).
    //   text + russian — поля, по которым ищут слова (анализатор приводит слова к основе: «вакцинация», «вакцинацию» → «вакцинац»);
    //   keyword        — значения целиком: по ним фильтруют и группируют (статус, вид животного);
    //   integer, date  — номера и время приёма.
    // Синонимы клиники (повышенная сложность): сотрудник пишет «прививка», а в причине — «Вакцинация».
    // Правила проходят ту же обработку, что и текст (нижний регистр, основа слова), поэтому работают для любых форм слов.
    public const SYNONYMS = [
        'прививка, вакцинация, вакцина',
        'кот, кошка',
        'пёс, пес, собака',
        'ухо, уши',
        'коготь, когти',
        'клещ, клещи, паразиты',
        'рана, порез, ранение',
        'зуб, зубы',
    ];

    public static function mapping(): array
    {
        // Документы индексируются стандартным анализатором russian; при ПОИСКЕ к нему добавляются синонимы (search_analyzer).
        // Синонимы только на этапе поиска: чтобы изменить список, не нужно переиндексировать данные.
        $text = ['type' => 'text', 'analyzer' => 'russian', 'search_analyzer' => 'russian_synonyms'];
        return [
            'settings' => [
                'number_of_shards'   => 1,              // один узел: один «осколок», без копий
                'number_of_replicas' => 0,
                'analysis' => [
                    'filter'   => [
                        'ru_stop'     => ['type' => 'stop', 'stopwords' => '_russian_'],
                        'ru_stemmer'  => ['type' => 'stemmer', 'language' => 'russian'],
                        'vet_synonyms' => ['type' => 'synonym_graph', 'synonyms' => self::SYNONYMS],
                    ],
                    'analyzer' => [
                        // то же, что встроенный russian (lowercase → стоп-слова → основа слова), плюс синонимы после основы
                        'russian_synonyms' => ['type' => 'custom', 'tokenizer' => 'standard',
                                               'filter' => ['lowercase', 'ru_stop', 'ru_stemmer', 'vet_synonyms']],
                    ],
                ],
            ],
            'mappings' => [
                'dynamic'    => 'strict',     // документ с неизвестным полем — ошибка, а не молча угаданная структура
                'properties' => [
                    'id'            => ['type' => 'integer'],
                    'title'         => $text + ['fields' => ['raw' => ['type' => 'keyword', 'ignore_above' => 256]]],   // причина обращения
                    'animal'        => $text,                  // кличка
                    'species'       => ['type' => 'keyword'],  // dog, cat, bird, rodent, other — для фильтра
                    'breed'         => $text,                  // порода
                    'owner'         => $text,                  // имя владельца
                    'doctor'        => $text,                  // фамилия врача
                    'specialty'     => $text,                  // специальность врача: «хирург», «дерматолог»
                    'complaints'    => $text,                  // жалобы (медицинская запись)
                    'diagnosis'     => $text,                  // диагноз
                    'prescriptions' => $text,                  // назначения
                    'animal_id'     => ['type' => 'integer'],
                    'owner_id'      => ['type' => 'integer'],
                    'doctor_id'     => ['type' => 'integer'],
                    'status'        => ['type' => 'keyword'],  // scheduled, done, cancelled — фильтр, а не поиск
                    'date'          => ['type' => 'date', 'format' => "yyyy-MM-dd'T'HH:mm"],
                ],
            ],
        ];
    }

    // Создаёт новый пустой индекс с нашей структурой
    public static function createIndex(string $name): void
    {
        $r = self::request('PUT', '/' . $name, self::mapping());
        if ($r['status'] !== 200) {
            throw new \RuntimeException('Не удалось создать индекс «' . $name . '»: ' . ($r['json']['error']['reason'] ?? 'код ' . $r['status']), 502);
        }
    }

    // Загружает пачку документов одним запросом _bulk (NDJSON: две строки на документ, перевод строки в конце).
    public static function bulk(array $docs, string $index): void
    {
        if (!$docs) {
            return;
        }
        $lines = [];
        foreach ($docs as $doc) {
            $lines[] = json_encode(['index' => ['_id' => $doc['id']]]);
            $lines[] = json_encode($doc, JSON_UNESCAPED_UNICODE);
        }
        $params = $index === self::alias() ? ['require_alias' => 'true'] : [];
        $r = self::request('POST', '/' . $index . '/_bulk', implode("\n", $lines) . "\n", $params);
        if ($r['status'] !== 200) {
            throw new \RuntimeException('Пакетная загрузка не удалась: ' . ($r['json']['error']['reason'] ?? 'код ' . $r['status']), 502);
        }
        if (!empty($r['json']['errors'])) {
            foreach ($r['json']['items'] as $item) {
                if (isset($item['index']['error'])) {
                    throw new \RuntimeException('Пакетная загрузка: документ №' . $item['index']['_id'] . ' не принят: '
                        . ($item['index']['error']['reason'] ?? 'ошибка'), 502);
                }
            }
            throw new \RuntimeException('Пакетная загрузка: часть документов не принята', 502);
        }
    }

    // Полная переиндексация: строит НОВЫЙ индекс из PostgreSQL пачками и переключает на него псевдоним, старые индексы удаляет.
    // Возвращает ['index' => имя нового индекса, 'count' => сколько приёмов, 'seconds' => время, 'removed' => удалённые индексы].
    public static function reindexAll(int $batchSize = 1000): array
    {
        $started = microtime(true);
        $new = self::alias() . '_v' . (int) (microtime(true) * 1000);   // например appointments_v1731500000000
        self::createIndex($new);

        try {
            // На время загрузки отключаем автоматическое обновление индекса: так быстрее и меньше памяти
            self::request('PUT', '/' . $new . '/_settings', ['index' => ['refresh_interval' => '-1']]);
            $count = 0;
            $lastId = 0;
            $stmt = Database::connection()->prepare(self::SELECT . ' WHERE a.id > :last ORDER BY a.id LIMIT ' . $batchSize);
            do {
                $stmt->execute(['last' => $lastId]);
                $rows = $stmt->fetchAll();                               // следующая пачка: приёмы с номером больше последнего
                if ($rows) {
                    self::bulk(array_map([self::class, 'document'], $rows), $new);
                    $lastId = (int) end($rows)['id'];
                    $count += count($rows);
                }
            } while (count($rows) === $batchSize);
            self::request('PUT', '/' . $new . '/_settings', ['index' => ['refresh_interval' => '1s']]);
            self::request('POST', '/' . $new . '/_refresh');

            $old = [];
            $removed = [];
            $r = self::request('GET', '/_alias/' . self::alias());
            if ($r['status'] === 200) {
                $old = array_keys($r['json']);
            }
            $actions = [['add' => ['index' => $new, 'alias' => self::alias()]]];
            foreach ($old as $name) {
                $actions[] = ['remove' => ['index' => $name, 'alias' => self::alias()]];
            }
            $r = self::request('POST', '/_aliases', ['actions' => $actions]);   // одна неделимая операция
            if ($r['status'] !== 200) {
                throw new \RuntimeException('Не удалось переключить псевдоним: ' . ($r['json']['error']['reason'] ?? 'код ' . $r['status']), 502);
            }
            // Старые индексы: и те, на которые указывал псевдоним, и «осиротевшие» после сбоев
            $r = self::request('GET', '/_cat/indices/' . self::alias() . '_v*?format=json');
            $leftovers = $r['status'] === 200 ? array_column($r['json'], 'index') : [];
            foreach (array_unique(array_merge($old, $leftovers)) as $name) {
                if ($name !== $new) {
                    self::request('DELETE', '/' . $name);
                    $removed[] = $name;
                }
            }
        } catch (\Throwable $e) {
            try {
                self::request('DELETE', '/' . $new);                     // недостроенный индекс убираем
            } catch (\Throwable $ignored) {
            }
            throw $e;
        }
        return ['index' => $new, 'count' => $count, 'seconds' => microtime(true) - $started, 'removed' => $removed];
    }

    // ---------------------------------------------------------------------
    // Часть 3. Индексация: перенос данных из PostgreSQL в OpenSearch
    // ---------------------------------------------------------------------

    // Один запрос собирает приём со всем, по чему его ищут. Врача и медицинской записи может не быть (LEFT JOIN).
    private const SELECT = "SELECT a.id, a.title, a.status, to_char(a.scheduled_at, 'YYYY-MM-DD\"T\"HH24:MI') AS date,
                                   a.animal_id, an.name AS animal, an.species, an.breed,
                                   an.owner_id, o.name AS owner,
                                   a.doctor_id, d.name AS doctor, d.specialty,
                                   mr.complaints, mr.diagnosis, mr.prescriptions
                            FROM appointments a
                            JOIN animals an ON an.id = a.animal_id
                            JOIN owners o ON o.id = an.owner_id
                            LEFT JOIN doctors d ON d.id = a.doctor_id
                            LEFT JOIN medical_records mr ON mr.appointment_id = a.id";

    // Документ для OpenSearch из строки базы
    public static function document(array $row): array
    {
        $int = fn($v): ?int => $v === null ? null : (int) $v;
        return [
            'id'            => (int) $row['id'],
            'title'         => $row['title'],
            'animal'        => $row['animal'],
            'species'       => $row['species'],
            'breed'         => $row['breed'],
            'owner'         => $row['owner'],
            'doctor'        => $row['doctor'],
            'specialty'     => $row['specialty'],
            'complaints'    => $row['complaints'],
            'diagnosis'     => $row['diagnosis'],
            'prescriptions' => $row['prescriptions'],
            'animal_id'     => (int) $row['animal_id'],
            'owner_id'      => (int) $row['owner_id'],
            'doctor_id'     => $int($row['doctor_id']),
            'status'        => $row['status'],
            'date'          => $row['date'],
        ];
    }

    // Документ одного приёма: данные берутся из PostgreSQL ПРЯМО СЕЙЧАС. null, если приёма уже нет.
    public static function appointmentDocument(int $id): ?array
    {
        $stmt = Database::connection()->prepare(self::SELECT . ' WHERE a.id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();
        return $row ? self::document($row) : null;
    }

    // Номера приёмов, связанных с животным, владельцем или врачом ($field: animal_id, owner_id, doctor_id).
    // Берутся из базы (где связь есть сейчас) И из индекса (где она была): после удаления врача у его приёмов в базе
    // doctor_id = NULL, а в индексе ещё старый номер — такие документы тоже нужно обновить.
    public static function relatedIds(string $field, int $value): array
    {
        $column = ['animal_id' => 'a.animal_id', 'owner_id' => 'an.owner_id', 'doctor_id' => 'a.doctor_id'][$field]
            ?? throw new \InvalidArgumentException('Неизвестное поле связи: ' . $field);
        $stmt = Database::connection()->prepare(
            "SELECT a.id FROM appointments a JOIN animals an ON an.id = a.animal_id WHERE $column = :v ORDER BY a.id"
        );
        $stmt->execute(['v' => $value]);
        $ids = array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));

        $r = self::request('POST', '/' . self::alias() . '/_search', [
            'size' => 10000, '_source' => false, 'query' => ['term' => [$field => $value]],
        ]);
        if ($r['status'] !== 200) {
            throw new \RuntimeException('Не удалось найти документы по ' . $field . ': ' . ($r['json']['error']['reason'] ?? 'код ' . $r['status']), 502);
        }
        foreach ($r['json']['hits']['hits'] as $hit) {
            $ids[] = (int) $hit['_id'];
        }
        return array_values(array_unique($ids));
    }

    // Приводит документы приёмов с этими номерами в соответствие с базой: есть в базе — свежая версия (bulk), нет — удаление.
    // Возвращает ['indexed' => сколько обновлено, 'deleted' => сколько удалено].
    public static function syncAppointments(array $ids): array
    {
        $indexed = $deleted = 0;
        foreach (array_chunk($ids, 500) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = Database::connection()->prepare(self::SELECT . " WHERE a.id IN ($marks) ORDER BY a.id");
            $stmt->execute($chunk);
            $docs = array_map([self::class, 'document'], $stmt->fetchAll());
            self::bulk($docs, self::alias());
            $indexed += count($docs);
            foreach (array_diff($chunk, array_column($docs, 'id')) as $gone) {
                self::deleteDocument((int) $gone);
                $deleted++;
            }
        }
        self::request('POST', '/' . self::alias() . '/_refresh');       // сделать изменения видимыми поиску
        return ['indexed' => $indexed, 'deleted' => $deleted];
    }

    // Кладёт в индекс один документ (или заменяет): повтор безопасен (идемпотентность).
    //   refresh=wait_for — ответ, когда документ уже виден поиску; require_alias — без индекса это ошибка, а не новый индекс со случайной структурой.
    public static function indexDocument(array $doc): void
    {
        $r = self::request('PUT', '/' . self::alias() . '/_doc/' . $doc['id'], $doc,
            ['refresh' => 'wait_for', 'require_alias' => 'true']);
        if (!in_array($r['status'], [200, 201], true)) {
            throw new \RuntimeException('Не удалось проиндексировать приём №' . $doc['id'] . ': '
                . ($r['json']['error']['reason'] ?? 'код ' . $r['status']), 502);
        }
    }

    // Удаляет документ приёма. 404 (документа уже нет) — не ошибка: цель «в индексе этого приёма нет» достигнута.
    public static function deleteDocument(int $id): void
    {
        $r = self::request('DELETE', '/' . self::alias() . '/_doc/' . $id, null, ['refresh' => 'wait_for']);
        if (!in_array($r['status'], [200, 404], true)) {
            throw new \RuntimeException('Не удалось удалить приём №' . $id . ' из поиска: '
                . ($r['json']['error']['reason'] ?? 'код ' . $r['status']), 502);
        }
    }

    // ---------------------------------------------------------------------
    // Часть 4. Поиск
    // ---------------------------------------------------------------------

    // Поля поиска и их веса: причина обращения и кличка важнее всего, затем диагноз и жалобы, затем остальное.
    public const FIELDS = ['title^3', 'animal^3', 'diagnosis^2', 'complaints^2', 'breed^1.5', 'owner^1.5', 'doctor', 'specialty', 'prescriptions'];

    // Ищет приёмы. Возвращает ['total' => сколько найдено, 'took' => миллисекунды OpenSearch, 'results' => [...],
    //   'facets' => ['status' => ['done' => 2, ...], 'species' => ['cat' => 2, ...]]] — сколько найдено в каждой группе (агрегации terms).
    //   $filters — необязательные: status, species (строки), doctor_id, animal_id (числа).
    public static function search(string $q, array $filters = [], int $limit = 10, int $offset = 0): array
    {
        $filter = [];
        foreach (['status', 'species', 'doctor_id', 'animal_id'] as $field) {
            if (isset($filters[$field]) && $filters[$field] !== '') {
                $filter[] = ['term' => [$field => $filters[$field]]];
            }
        }
        $short = ['number_of_fragments' => 0];                            // короткое поле — целиком
        $long = ['number_of_fragments' => 1, 'fragment_size' => 150];    // длинное — один фрагмент вокруг найденного
        $body = [
            'from'             => $offset,
            'size'             => $limit,
            'track_total_hits' => true,
            'query'            => ['bool' => [
                'must'   => [['multi_match' => [
                    'query'     => $q,
                    'fields'    => self::FIELDS,
                    'fuzziness' => 'AUTO',                               // прощать 1–2 опечатки в слове
                ]]],
                'filter' => $filter,                                     // фильтры не влияют на оценку
            ]],
            'sort'      => [['_score' => 'desc'], ['date' => 'desc'], ['id' => 'asc']],   // при равной оценке — сначала новые приёмы
            // Группировка найденного (повышенная сложность): число приёмов по статусам и видам животных — для подсказок в клиенте
            'aggs'      => [
                'status'  => ['terms' => ['field' => 'status', 'size' => 10]],
                'species' => ['terms' => ['field' => 'species', 'size' => 10]],
            ],
            'highlight' => [
                'encoder'   => 'html',                                   // HTML из текста экранируется: только <mark> настоящий
                'pre_tags'  => ['<mark>'],
                'post_tags' => ['</mark>'],
                'fields'    => [
                    'title' => $short, 'animal' => $short, 'breed' => $short, 'owner' => $short, 'doctor' => $short, 'specialty' => $short,
                    'complaints' => $long, 'diagnosis' => $long, 'prescriptions' => $long,
                ],
            ],
        ];
        $r = self::request('POST', '/' . self::alias() . '/_search', $body);
        if ($r['status'] !== 200) {
            throw new \RuntimeException('Ошибка поиска: ' . ($r['json']['error']['reason'] ?? 'код ' . $r['status']), 502);
        }
        return [
            'total'   => (int) $r['json']['hits']['total']['value'],
            'took'    => (int) $r['json']['took'],
            'results' => array_map([self::class, 'formatHit'], $r['json']['hits']['hits']),
            'facets'  => array_map(
                fn(array $agg): object => (object) array_column($agg['buckets'], 'doc_count', 'key'),
                $r['json']['aggregations'] ?? []
            ),
        ];
    }

    // Один найденный документ в виде, удобном клиенту: поля приёма, оценка релевантности и подсвеченные фрагменты.
    public static function formatHit(array $hit): array
    {
        $doc = $hit['_source'];
        return [
            'id'        => $doc['id'],
            'title'     => $doc['title'],
            'date'      => $doc['date'],
            'status'    => $doc['status'],
            'animal_id' => $doc['animal_id'],
            'animal'    => $doc['animal'],
            'species'   => $doc['species'],
            'breed'     => $doc['breed'],
            'owner'     => $doc['owner'],
            'doctor_id' => $doc['doctor_id'],
            'doctor'    => $doc['doctor'],
            'diagnosis' => $doc['diagnosis'],
            'score'     => isset($hit['_score']) ? round((float) $hit['_score'], 3) : null,
            'highlight' => (object) array_map(fn(array $parts): string => implode(' … ', $parts), $hit['highlight'] ?? []),
        ];
    }
}
