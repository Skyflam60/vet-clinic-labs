-- =====================================================================
-- Лабораторная работа №14. Аналитическое хранилище ветеринарной клиники в ClickHouse (база analytics).
-- Выполняется командой php bin/clickhouse-init.php (повторный запуск ничего не ломает; --recreate создаёт всё заново).
--
-- Таблица events — копия журнала событий из PostgreSQL (таблица events, лабораторная работа №12) с одним отличием:
-- имя и роль сотрудника (admin, registrar, doctor) хранятся прямо в строке события. В ClickHouse данные «разворачивают»
-- заранее, чтобы аналитическим запросам не приходилось соединять таблицы (JOIN), а выборки читали только нужные столбцы.
--
-- Типы столбцов:
--   UInt64 / UInt32          целые без знака. Сотрудник неизвестен (неудачный вход, ошибка до входа) — user_id = 0:
--                            в ClickHouse избегают NULL, столбец Nullable хранится и читается медленнее
--   DateTime64(3, 'UTC')     дата и время с точностью до миллисекунды, в UTC (в Москве часы на три больше)
--   LowCardinality(String)   строка из небольшого набора значений (тип события, роль, категория): ClickHouse хранит словарь
--                            значений и номера в нём, поэтому столбец занимает в разы меньше места и считается быстрее
--   String                   обычная строка (описание, JSON с дополнительными данными)
-- Точка с запятой в этом файле ставится только в конце запроса: по ней bin/clickhouse-init.php разбивает файл на запросы.
-- =====================================================================

CREATE TABLE IF NOT EXISTS events
(
    id           UInt64,                          -- номер события в PostgreSQL (по нему выгрузка понимает, что уже перенесено)
    occurred_at  DateTime64(3, 'UTC'),            -- когда произошло
    type         LowCardinality(String),          -- login, appointment_created, appointment_updated, search, server_error ...
    category     LowCardinality(String),          -- auth, data, report, job, system, search
    user_id      UInt32,                          -- 0 — сотрудник неизвестен
    user_name    LowCardinality(String),          -- имя сотрудника на момент выгрузки (пусто, если неизвестен)
    user_role    LowCardinality(String),          -- admin, registrar, doctor
    entity_type  LowCardinality(String),          -- appointment, animal, owner, doctor, user, report (пусто, если нет объекта)
    entity_id    UInt32,                          -- номер объекта (0, если нет)
    description  String,
    details      String,                          -- дополнительные данные: JSON текстом (читаются функциями JSONExtract...)
    ip           String,
    request_id   String
)
ENGINE = MergeTree                                -- основной движок ClickHouse: данные лежат кусками, отсортированными по ключу
PARTITION BY toYYYYMM(occurred_at)                -- один раздел на месяц: запрос за период читает только нужные месяцы, старые легко удалить
ORDER BY (toDate(occurred_at), type, id)          -- порядок хранения: день, тип, номер; запросы «за период» и «по типу» читают мало данных
TTL toDateTime(occurred_at) + INTERVAL 3 YEAR;    -- (дополнительно) события старше трёх лет ClickHouse удаляет сам: журнал не растёт бесконечно

-- ---------------------------------------------------------------------
-- Дополнительное задание: материализованное представление с итогами по дням.
-- Материализованное представление в ClickHouse — это «триггер на вставку»: каждая пачка, вставленная в events, сразу
-- обрабатывается запросом ниже, и результат дописывается в таблицу events_daily. Движок AggregatingMergeTree при слиянии кусков
-- объединяет строки с одинаковым ключом (день, тип, категория, роль): числа total складываются (SimpleAggregateFunction(sum)),
-- а «множества сотрудников» объединяются (AggregateFunction(uniq)). В таблице остаётся по одной строке на ключ.
-- Итог: график «события по дням» за год читает несколько тысяч строк вместо миллионов. При чтении всё равно пишут sum(total):
-- слияние кусков идёт в фоне, и до него одинаковых строк может быть несколько.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS events_daily
(
    day        Date,
    type       LowCardinality(String),
    category   LowCardinality(String),
    user_role  LowCardinality(String),
    total      SimpleAggregateFunction(sum, UInt64),   -- сколько событий
    users      AggregateFunction(uniq, UInt32)         -- сколько разных сотрудников (промежуточное состояние: uniqMerge(users) при чтении)
)
ENGINE = AggregatingMergeTree
PARTITION BY toYYYYMM(day)
ORDER BY (day, type, category, user_role);

CREATE MATERIALIZED VIEW IF NOT EXISTS events_daily_mv TO events_daily AS
SELECT toDate(occurred_at) AS day,
       type,
       category,
       user_role,
       toUInt64(count())   AS total,
       uniqState(user_id)  AS users
FROM events
GROUP BY day, type, category, user_role;
