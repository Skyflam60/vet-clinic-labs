-- =====================================================================
-- Лабораторная работа №14. SQL-запросы для анализа событий в ClickHouse (таблица events в базе analytics).
-- Запуск всех запросов: php bin/analytics-ch.php  (или по одному: docker compose exec clickhouse clickhouse-client --user app --password secret
--   --database analytics, затем вставить текст запроса).
-- Перед запуском наполните журнал и перенесите его в ClickHouse:
--   php bin/seed-events.php && php bin/seed-search-events.php && php bin/export-events.php --all
-- Каждый запрос начинается со строки «-- @query название» и заканчивается точкой с запятой.
-- SQL в ClickHouse очень похож на PostgreSQL. Отличия, которые пригодятся здесь:
--   count()                          считает строки (то же, что COUNT(*)); countIf(условие) считает строки, где условие верно
--   toDate(occurred_at)              дата без времени («день»);   toHour(occurred_at) — час суток (0–23)
--   now() - INTERVAL 7 DAY           момент семь дней назад
--   в SELECT можно использовать псевдоним, объявленный выше (например, errors / total), и в GROUP BY, и в ORDER BY
-- Время в таблице хранится в UTC: «день» и «час» считаются по UTC (в Москве часы на три больше).
-- =====================================================================

-- @query 0. Пример (ГОТОВО): сколько событий и какая доля ошибок по дням (последние 7 дней)
SELECT toDate(occurred_at)                    AS day,
       count()                                AS total,
       countIf(type = 'server_error')         AS errors,
       round(100 * errors / total, 2)         AS error_percent
FROM events
WHERE occurred_at >= now() - INTERVAL 7 DAY
GROUP BY day
ORDER BY day;

-- @query 1. Количество событий каждого типа (от самых частых)
SELECT type, count() AS total
FROM events
GROUP BY type
ORDER BY total DESC;

-- @query 2. Динамика: количество событий по дням за последние 14 дней
SELECT toDate(occurred_at) AS day, count() AS total
FROM events
WHERE occurred_at >= now() - INTERVAL 14 DAY
GROUP BY day
ORDER BY day;

-- @query 3. Пять самых активных участников (сколько действий выполнил каждый)
SELECT user_name AS name, user_role AS role, count() AS actions
FROM events
WHERE user_id != 0
GROUP BY user_id, user_name, user_role
ORDER BY actions DESC
LIMIT 5;

-- @query 4. Распределение событий по категориям за последние 7 дней (число и доля в процентах)
SELECT category,
       count() AS total,
       round(100 * total / (SELECT count() FROM events WHERE occurred_at >= now() - INTERVAL 7 DAY), 1) AS percent
FROM events
WHERE occurred_at >= now() - INTERVAL 7 DAY
GROUP BY category
ORDER BY total DESC;

-- @query 5. Часы пик: сколько событий приходится на каждый час суток (по UTC)
SELECT toHour(occurred_at) AS hour, count() AS total
FROM events
GROUP BY hour
ORDER BY hour;

-- @query 6. Пример (ГОТОВО): самые частые поисковые запросы, их среднее время и сколько раз ничего не нашлось
SELECT JSONExtractString(details, 'q')                            AS query,
       count()                                                    AS searches,
       round(avg(JSONExtractUInt(details, 'took_ms')), 1)         AS avg_ms,
       countIf(JSONExtractUInt(details, 'found') = 0)             AS not_found
FROM events
WHERE type = 'search'
GROUP BY query
ORDER BY searches DESC, query
LIMIT 10;
