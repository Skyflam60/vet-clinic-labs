# Панель Grafana: как устроена и как построить её руками

Grafana рисует графики по данным из ClickHouse, но сама их не хранит: каждая визуализация — это SQL-запрос, который выполняется при открытии панели. Источник данных и панель подключаются автоматически из папки `src/grafana/`.

## 1. Подключение к ClickHouse (provisioning)

| Папка проекта | Куда подключена в контейнере | Что в ней |
|---|---|---|
| `grafana/provisioning` | `/etc/grafana/provisioning` | `datasources/clickhouse.yml` — источник данных; `dashboards/dashboards.yml` — откуда брать панели |
| `grafana/dashboards` | `/var/lib/grafana/dashboards` | панель `events.json` |

Источник данных `ClickHouse` (uid `clickhouse-events`) описан так:
- адрес `clickhouse:8123` — имя сервиса из `docker-compose.yml`, контейнеры видят друг друга по именам;
- протокол HTTP, пользователь `app`, база `analytics`.

Проверка: **Connections → Data sources → ClickHouse → Test** — «Data source is working».

![Источник данных](../images/09-grafana-datasource.png)

Вход: http://localhost:3000, `admin` / `admin`. Смотреть панель можно и без входа.

Первый запуск скачивает плагин `grafana-clickhouse-datasource 4.23.5` с grafana.com (переменная `GF_INSTALL_PLUGINS`). Если grafana.com недоступен:
1. Скачайте архив `grafana-clickhouse-datasource-4.23.5.linux_amd64.zip` вручную.
2. Распакуйте его в папку и подключите её в контейнер как `/var/lib/grafana/plugins`.
3. Задайте `GF_INSTALL_PLUGINS: ""`.

## 2. Панель «Ветклиника: журнал событий»

Файл `grafana/dashboards/events.json`, uid `vet-events`, период по умолчанию — 30 дней, часовой пояс — Europe/Moscow.

| Визуализация | Тип | Запрос (кратко) |
|---|---|---|
| Всего событий / Записей на приём / Поисков без результата / Неудачных входов | Stat | `count()`, `countIf(type = 'appointment_created')`, `countIf(type = 'search' AND found = 0)`, `countIf(type = 'login_failed')` |
| События по типам | Bar chart | `GROUP BY type` |
| События по категориям | Pie chart | `GROUP BY category` |
| Приёмы по дням: записи, изменения, отмены | Time series | `events_daily`: `toDateTime(day) AS time`, три `sumIf(total, type = ...)` |
| Сбои: ошибки сервера и неудачные входы по часам | Time series | `toStartOfHour(occurred_at) AS time`, `countIf(...)`, `WITH FILL STEP 3600` |
| Самые активные сотрудники | Table | `GROUP BY user_id, user_name, user_role` |
| Часы пик (по Москве) | Bar chart | `toHour(toTimeZone(occurred_at, 'Europe/Moscow'))` |
| Самые частые поисковые запросы | Table | `JSONExtractString(details, 'q')` |
| Действия по ролям сотрудников | Pie chart | `events_daily`: `sum(total)` по `user_role` |
| Подозрительные адреса: неудачные входы | Table | `type = 'login_failed'`, `GROUP BY ip` |

![Панель](../images/07-grafana-dashboard.png)

## 3. Как построить визуализацию руками

На примере «События по типам»:

1. Откройте панель, нажмите **Edit → Add → Visualization**.
2. Выберите **Data source → ClickHouse**.
3. Переключитесь на **SQL Editor**, **Query Type → Table**, вставьте запрос:
   ```sql
   SELECT type, count() AS total
   FROM events
   WHERE $__timeFilter(occurred_at)
   GROUP BY type
   ORDER BY total DESC
   ```
   Макрос `$__timeFilter(occurred_at)` превращается в условие по периоду, выбранному вверху справа. Для таблицы `events_daily` пишут `$__timeFilter(day)`.
4. Тип визуализации — **Bar chart**, заголовок — «События по типам». Нажмите **Back to dashboard**.

Для графика по времени выбирают **Query Type → Time series**, и в запросе обязателен столбец `time`. Каждый следующий числовой столбец становится отдельной линией: `created`, `updated`, `deleted`.

![Редактор](../images/08-grafana-editor.png)

## 4. Как сохранить панель в репозиторий

1. **Save dashboard**.
2. **Export → Export as JSON**, галочку «Export for sharing externally» не ставить.
3. Скопировать JSON в `grafana/dashboards/events.json`.

Grafana перечитывает файл каждые 10 секунд.

Если сменить `uid` панели, а том `gfdata14` уже хранит панель из того же файла под старым uid, Grafana напишет в журнал «could not resolve dashboards:uid». Тогда удалите том Grafana: `docker compose rm -sf grafana`, `docker volume rm src_gfdata14`, затем `docker compose up -d grafana`.

Автотесты (раздел 23) проверяют:
- в файле есть столбчатая, линейная, круговая диаграммы и таблица;
- у каждой визуализации свой запрос к `events` или `events_daily` с `$__timeFilter`;
- через API Grafana источник данных работает, а все 13 запросов возвращают данные.
