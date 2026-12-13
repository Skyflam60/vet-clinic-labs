-- =====================================================================
-- Лабораторная работа №12. SQL-запросы для анализа журнала событий ветклиники (таблица events).
-- Запуск всех запросов: php bin/analytics.php  (или по одному в psql: docker compose exec db psql -U postgres -d vetdb).
-- Перед запуском наполните журнал: php bin/seed-events.php (20 000 событий за 30 дней).
-- Каждый запрос начинается со строки «-- @query название» и заканчивается точкой с запятой.
-- Время хранится как TIMESTAMPTZ (момент времени). Дни и часы считаются по времени клиники: occurred_at AT TIME ZONE 'Europe/Moscow',
-- поэтому результат не зависит от часового пояса сервера базы (в Docker это UTC).
-- =====================================================================

-- @query 0. Доля ошибок по дням за последние 7 дней
SELECT (occurred_at AT TIME ZONE 'Europe/Moscow')::date               AS day,
       COUNT(*)                                                       AS total,
       COUNT(*) FILTER (WHERE type = 'server_error')                  AS errors,
       ROUND(100.0 * COUNT(*) FILTER (WHERE type = 'server_error') / COUNT(*), 2) AS error_percent
FROM events
WHERE occurred_at >= now() - interval '7 days'
GROUP BY day
ORDER BY day;

-- @query 1. Количество событий каждого типа (от самых частых)
SELECT type, category, COUNT(*) AS total
FROM events
GROUP BY type, category
ORDER BY total DESC;

-- @query 2. Пять самых активных сотрудников
-- События без участника (письма воркера, ошибки до входа, неудачный вход с неизвестной почтой) не учитываются: JOIN их отбрасывает.
SELECT u.name, u.role, COUNT(*) AS actions,
       COUNT(*) FILTER (WHERE e.category = 'data') AS data_changes
FROM events e
JOIN users u ON u.id = e.user_id
GROUP BY u.id, u.name, u.role
ORDER BY actions DESC
LIMIT 5;

-- @query 3. Количество событий по дням за последние 14 дней
SELECT (occurred_at AT TIME ZONE 'Europe/Moscow')::date AS day,
       (ARRAY['пн', 'вт', 'ср', 'чт', 'пт', 'сб', 'вс'])[EXTRACT(ISODOW FROM occurred_at AT TIME ZONE 'Europe/Moscow')] AS weekday,
       COUNT(*) AS total
FROM events
WHERE occurred_at >= now() - interval '14 days'
GROUP BY day, weekday
ORDER BY day;

-- @query 4. Распределение событий по категориям (число и доля в процентах)
SELECT category, COUNT(*) AS total, ROUND(100.0 * COUNT(*) / SUM(COUNT(*)) OVER (), 1) AS percent
FROM events
GROUP BY category
ORDER BY total DESC;

-- @query 5. Свой запрос: в какие часы суток клиника загружена больше всего (действия сотрудников)
SELECT EXTRACT(HOUR FROM occurred_at AT TIME ZONE 'Europe/Moscow')::int AS hour,
       COUNT(*) AS total,
       ROUND(100.0 * COUNT(*) / SUM(COUNT(*)) OVER (), 1) AS percent,
       repeat('█', (50.0 * COUNT(*) / MAX(COUNT(*)) OVER ())::int) AS chart
FROM events
WHERE user_id IS NOT NULL
GROUP BY hour
ORDER BY hour;

-- @query 6. Подозрительная активность: адреса с пятью и более неудачными входами за час
SELECT ip,
       to_char(date_trunc('hour', occurred_at AT TIME ZONE 'Europe/Moscow'), 'YYYY-MM-DD HH24:MI') AS hour,
       COUNT(*) AS failed,
       COUNT(DISTINCT details->>'email') AS emails,
       string_agg(DISTINCT details->>'email', ', ') AS tried
FROM events
WHERE type = 'login_failed'
GROUP BY ip, hour
HAVING COUNT(*) >= 5
ORDER BY failed DESC;

-- Вместо операторов ? и ?| для JSONB здесь функции jsonb_exists и jsonb_exists_any: PDO принимает знак ? за место параметра.
-- @query 7. Что происходит с записями: переносы, отмены, проведённые приёмы и кто это делает
SELECT u.role,
       COUNT(*) FILTER (WHERE jsonb_exists(e.details->'changed', 'date'))                    AS rescheduled,
       COUNT(*) FILTER (WHERE e.details->'status'->>1 = 'cancelled')           AS cancelled,
       COUNT(*) FILTER (WHERE e.details->'status'->>1 = 'done')                AS done,
       COUNT(*) FILTER (WHERE jsonb_exists_any(e.details->'changed', array['doctor_id', 'title'])) AS other
FROM events e
JOIN users u ON u.id = e.user_id
WHERE e.type = 'appointment_updated'
GROUP BY u.role
ORDER BY u.role;

-- @query 8. День с наибольшим числом ошибок: ошибки по часам и что сломалось
WITH worst AS (
    SELECT (occurred_at AT TIME ZONE 'Europe/Moscow')::date AS day
    FROM events
    WHERE type = 'server_error'
    GROUP BY day
    ORDER BY COUNT(*) DESC
    LIMIT 1
)
SELECT (e.occurred_at AT TIME ZONE 'Europe/Moscow')::date AS day,
       EXTRACT(HOUR FROM e.occurred_at AT TIME ZONE 'Europe/Moscow')::int AS hour,
       COUNT(*) FILTER (WHERE e.type = 'server_error') AS errors,
       COUNT(*) AS total,
       ROUND(100.0 * COUNT(*) FILTER (WHERE e.type = 'server_error') / COUNT(*), 1) AS error_percent,
       MAX(e.details->>'code') FILTER (WHERE e.type = 'server_error') AS code
FROM events e
JOIN worst w ON (e.occurred_at AT TIME ZONE 'Europe/Moscow')::date = w.day
GROUP BY (e.occurred_at AT TIME ZONE 'Europe/Moscow')::date, hour
HAVING COUNT(*) FILTER (WHERE e.type = 'server_error') > 0
ORDER BY hour;

-- @query 9. Фоновые задачи: сколько писем и отчётов выполнил воркер и сколько длится построение отчёта
SELECT type,
       COUNT(*) AS total,
       ROUND(AVG((details->>'seconds')::numeric), 2) AS avg_seconds,
       MAX((details->>'seconds')::numeric) AS max_seconds
FROM events
WHERE category = 'job'
GROUP BY type
ORDER BY total DESC;

-- ---------------------------------------------------------------------
-- Лабораторная работа №13: журнал поиска (события search). Что ищут сотрудники и чего не находят.
-- ---------------------------------------------------------------------

-- @query 10. Поиск: самые частые запросы (без учёта регистра и пробелов по краям)
SELECT lower(trim(details->>'q')) AS query,
       COUNT(*) AS searches,
       ROUND(AVG((details->>'found')::int), 1) AS avg_found,
       ROUND(AVG((details->>'took_ms')::int)) AS avg_ms
FROM events
WHERE type = 'search'
GROUP BY query
ORDER BY searches DESC, query
LIMIT 10;

-- @query 11. Поиск: запросы без результата (found = 0) — чего не хватает в базе или в поиске (синонимы, опечатки)
SELECT lower(trim(details->>'q')) AS query,
       COUNT(*) AS searches,
       MAX(occurred_at AT TIME ZONE 'Europe/Moscow') AS last_time
FROM events
WHERE type = 'search' AND (details->>'found')::int = 0
GROUP BY query
ORDER BY searches DESC, last_time DESC
LIMIT 10;

-- @query 12. Поиск: доля запросов, выполненных запасным поиском в PostgreSQL (OpenSearch был недоступен), по дням
SELECT (occurred_at AT TIME ZONE 'Europe/Moscow')::date AS day,
       COUNT(*) AS searches,
       COUNT(*) FILTER (WHERE details->>'engine' = 'postgres') AS fallback,
       ROUND(100.0 * COUNT(*) FILTER (WHERE details->>'engine' = 'postgres') / COUNT(*), 1) AS fallback_percent
FROM events
WHERE type = 'search'
GROUP BY day
ORDER BY day;
