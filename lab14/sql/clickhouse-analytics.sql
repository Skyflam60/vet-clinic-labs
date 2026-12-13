-- =====================================================================
-- Лабораторная работа №14. Анализ журнала событий ветеринарной клиники в ClickHouse (база analytics, таблица events).
-- Запуск всех запросов: php bin/analytics-ch.php   (один запрос: php bin/analytics-ch.php --only=3;
--   вручную: docker compose exec clickhouse clickhouse-client --user app --password secret --database analytics).
-- Перед запуском наполните журнал и перенесите его в ClickHouse:
--   php bin/seed-events.php && php bin/seed-search-events.php && php bin/export-events.php --all
-- Каждый запрос начинается строкой «-- @query название» и заканчивается точкой с запятой.
-- Отличия SQL ClickHouse от PostgreSQL, которые здесь используются:
--   count(), countIf(условие)        число строк / число строк, где условие верно
--   toDate(t), toHour(t)             день без времени; час суток (0–23)
--   toTimeZone(t, 'Europe/Moscow')   то же время в другом часовом поясе (в таблице время в UTC, клиника работает по Москве)
--   псевдоним из SELECT (total, errors) можно использовать дальше в SELECT, в GROUP BY и в ORDER BY
--   JSONExtractString(details, 'q')  значение из JSON в столбце details
-- =====================================================================

-- @query 0. Пример: сколько событий и какая доля ошибок сервера по дням (последние 7 дней)
SELECT toDate(occurred_at)                    AS day,
       count()                                AS total,
       countIf(type = 'server_error')         AS errors,
       round(100 * errors / total, 2)         AS error_percent
FROM events
WHERE occurred_at >= now() - INTERVAL 7 DAY
GROUP BY day
ORDER BY day;

-- @query 1. Количество событий каждого типа (от самых частых): что в клинике происходит чаще всего
SELECT type, count() AS total
FROM events
GROUP BY type
ORDER BY total DESC, type;

-- @query 2. Динамика: количество событий по дням за последние 14 дней
SELECT toDate(occurred_at) AS day, count() AS total
FROM events
WHERE occurred_at >= now() - INTERVAL 14 DAY
GROUP BY day
ORDER BY day;

-- @query 3. Пять самых активных сотрудников клиники (сколько действий выполнил каждый)
SELECT user_name AS name, user_role AS role, count() AS actions
FROM events
WHERE user_id != 0
GROUP BY user_id, user_name, user_role
ORDER BY actions DESC, name
LIMIT 5;

-- @query 4. Распределение событий по категориям за последние 7 дней (число и доля в процентах)
SELECT category,
       count() AS total,
       round(100 * total / (SELECT count() FROM events WHERE occurred_at >= now() - INTERVAL 7 DAY), 1) AS percent
FROM events
WHERE occurred_at >= now() - INTERVAL 7 DAY
GROUP BY category
ORDER BY total DESC;

-- @query 5. Часы пик: сколько событий приходится на каждый час суток по московскому времени
SELECT toHour(toTimeZone(occurred_at, 'Europe/Moscow')) AS hour, count() AS total
FROM events
GROUP BY hour
ORDER BY hour;

-- @query 6. Пример: самые частые поисковые запросы, их среднее время и сколько раз ничего не нашлось
SELECT JSONExtractString(details, 'q')                            AS query,
       count()                                                    AS searches,
       round(avg(JSONExtractUInt(details, 'took_ms')), 1)         AS avg_ms,
       countIf(JSONExtractUInt(details, 'found') = 0)             AS not_found
FROM events
WHERE type = 'search'
GROUP BY query
ORDER BY searches DESC, query
LIMIT 10;

-- @query 7. (дополнительно) Работа с приёмами по дням недели из дневных итогов events_daily (материализованное представление):
--           записи, изменения и отмены. Таблица events_daily в сотни раз меньше events, поэтому запрос читает мало данных.
SELECT toDayOfWeek(day)                                      AS weekday,
       sumIf(total, type = 'appointment_created')            AS created,
       sumIf(total, type = 'appointment_updated')            AS updated,
       sumIf(total, type = 'appointment_deleted')            AS deleted,
       round(created / uniqExact(day), 1)                    AS created_per_day
FROM events_daily
WHERE type LIKE 'appointment_%'
GROUP BY weekday
ORDER BY weekday;

-- @query 8. (дополнительно) Роли сотрудников: сколько действий и сколько разных сотрудников каждой роли (из events_daily)
SELECT if(user_role = '', '(воркер или не вошёл)', user_role)           AS role,
       sum(total)                                            AS actions,
       uniqMerge(users)                                      AS staff
FROM events_daily
GROUP BY role
ORDER BY actions DESC;

-- @query 9. (дополнительно) Безопасность: адреса, с которых чаще всего не удаётся войти, и в какие часы (по Москве)
SELECT ip,
       count()                                                                         AS failed,
       uniqExact(JSONExtractString(details, 'email'))                                  AS emails,
       arrayStringConcat(arraySort(groupUniqArray(toHour(toTimeZone(occurred_at, 'Europe/Moscow')))), ',') AS hours
FROM events
WHERE type = 'login_failed'
GROUP BY ip
ORDER BY failed DESC
LIMIT 5;
