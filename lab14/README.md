# Лабораторная работа №14
Выполнили - Парфенова Екатерина и Елена Ярмуш
## Анализ пользовательских данных

### Цель работы

Научиться собирать и анализировать данные о работе пользователей. Для этого журнал событий системы «Ветеринарная клиника» нужно перенести в аналитическую базу ClickHouse, написать по нему аналитические запросы и построить панель мониторинга в Grafana. Также нужно сравнить ClickHouse и PostgreSQL на одних и тех же данных.

## Краткое описание выполненного задания

Журнал событий из ЛР №12 (таблица `events` в PostgreSQL) теперь копируется в ClickHouse:
- каждое событие (вход, запись на приём, перенос, поиск, ошибка сервера и т. д.) пишется в PostgreSQL, как и раньше;
- после записи ставится одна задача `events_export` в очередь Redis из ЛР №11. Задачи «склеиваются»: пока одна ждёт в очереди, новые не ставятся;
- воркер переносит в ClickHouse все новые события пачками по 5 000 строк;
- по копии в ClickHouse считаются 10 аналитических запросов, а Grafana показывает панель «Ветклиника: журнал событий» из 13 визуализаций.

| Часть | Где | Что сделано |
|---|---|---|
| 1. Клиент ClickHouse | `app/Core/ClickHouse.php` | `request` (HTTP 8123, заголовки `X-ClickHouse-User/Key`, 503 при недоступности), `query` (`FORMAT JSONEachRow`, параметры `param_*`), `insert` (пачка строк одним запросом) |
| 2. Схема | `sql/clickhouse-schema.sql`, `bin/clickhouse-init.php` | таблица `events`: `MergeTree`, разделы по месяцам, `ORDER BY (toDate(occurred_at), type, id)`, `LowCardinality`, TTL 3 года |
| 3. Выгрузка | `app/Jobs/EventsExportJob.php`, `Events::scheduleExport`, `bin/export-events.php` | отметка прогресса `max(id)` в ClickHouse; `SET export:scheduled NX EX 60`; блокировка `export:lock`; ClickHouse недоступен — задача откладывается |
| 4. Аналитика | `sql/clickhouse-analytics.sql`, `bin/analytics-ch.php` | запросы 1–5 по заданию, 0 и 6 — примеры, 7–9 — свои |
| 5. Grafana | `grafana/provisioning/*`, `grafana/dashboards/events.json` | источник данных и панель подключаются автоматически; есть столбчатая, линейная, круговая диаграммы и таблицы |
| 6. Тесты | `tests/api-tests.php`, разделы 20–24 | 61 новая проверка (в разделе 24 — свои) |
| Сравнение | `bin/seed-clickhouse.php`, `bin/load-bigevents.php`, `bin/benchmark-ch.php` | 5 000 000 событий в обеих базах, 6 одинаковых запросов |
| Дополнительно | `events_daily` + `events_daily_mv`, TTL, запросы 7–9, 2 панели | материализованное представление с дневными итогами |

Также изменены:
- `docker-compose.yml` — добавлены ClickHouse 25.8.4 и Grafana 11.3.0;
- `config/app.php` — блок `clickhouse`;
- `bin/reset-db.php` — очищает копию в ClickHouse и ключи выгрузки;
- `app/Jobs/SearchIndexJob.php` — недоступный OpenSearch больше не уводит задачу в «мёртвые», чтобы не мешать выгрузке в той же очереди;
- `bin/seed-search-events.php` — правдоподобные поисковые запросы клиники;
- `tests/api-tests.php` — флаги `--skip-search` и `--skip-analytics`.

SQL-файлы ClickHouse скопированы в [`sql/`](sql/).

![Как событие попадает в аналитику](images/13-clickhouse-flow.png)

## Предметная область

В ветеринарной клинике работают три роли:
- **регистратор** — записывает животных на приём, переносит и отменяет записи, заводит владельцев и животных, ищет приёмы по кличке и фамилии;
- **врач** — отмечает приёмы проведёнными, ищет по диагнозам и жалобам, заказывает отчёты;
- **администратор** — управляет врачами и пользователями, удаляет записи, строит отчёты.

Фоновые события пишет воркер: письмо владельцу (`notification_sent`), построенный отчёт (`report_built`), сбой задачи (`job_failed`).

| Категория | Типы событий |
|---|---|
| `auth` | `login`, `logout`, `login_failed` |
| `data` | `appointment_created/updated/deleted`, `animal_*`, `owner_*`, `doctor_*`, `user_*` |
| `report` | `report_requested`, `report_downloaded` |
| `job` | `notification_sent`, `report_built`, `job_failed` |
| `system` | `server_error` |
| `search` | `search` (в `details`: запрос `q`, `found`, `took_ms`, `engine`) |

Анализ отвечает на вопросы клиники:
- чем заняты сотрудники;
- когда пик нагрузки на регистратуру;
- в какие дни приходят реже;
- были ли сбои и попытки взлома;
- что ищут и что не находят.

Тестовый журнал создают `php bin/seed-events.php` (20 000 событий за 30 дней, 6 сотрудников, день «аварии», ночной подбор пароля) и `php bin/seed-search-events.php` (2 000 поисков).

## Описание структуры данных в ClickHouse

```sql
CREATE TABLE IF NOT EXISTS events
(
    id UInt64, occurred_at DateTime64(3, 'UTC'),
    type LowCardinality(String), category LowCardinality(String),
    user_id UInt32, user_name LowCardinality(String), user_role LowCardinality(String),
    entity_type LowCardinality(String), entity_id UInt32,
    description String, details String, ip String, request_id String
)
ENGINE = MergeTree
PARTITION BY toYYYYMM(occurred_at)
ORDER BY (toDate(occurred_at), type, id)
TTL toDateTime(occurred_at) + INTERVAL 3 YEAR;
```

Почему так:
- **Денормализация.** Имя и роль сотрудника хранятся прямо в событии, поэтому JOIN с `users` не нужен. Роль на момент события сохраняется, даже если её потом поменяли.
- **Без NULL.** Неизвестный сотрудник (неудачный вход, событие воркера) — `user_id = 0` и пустая строка. Столбцы `Nullable` в ClickHouse медленнее.
- **`LowCardinality(String)`** для типа, категории, роли и объекта. В них десятки значений, ClickHouse хранит словарь и номера.
- **`PARTITION BY toYYYYMM`.** Запрос за период читает только нужные месяцы. Месяц удаляется целиком (`DROP PARTITION`), а TTL делает это сам через 3 года.
- **`ORDER BY (день, тип, id)`.** Типичные запросы «за период» и «события типа X» читают узкий диапазон. `id` делает ключ уникальным.
- **`details` — JSON-текст.** Читается функциями `JSONExtract*`: `JSONExtractString(details, 'q')`.

![Таблицы в ClickHouse](images/02-table.png)

**Дополнительно: дневные итоги.** Материализованное представление `events_daily_mv` срабатывает на каждую вставку в `events` и пишет итоги в `events_daily`. Ключ таблицы `events_daily` — (день, тип, категория, роль). Её движок `AggregatingMergeTree` при слиянии складывает `total` (`SimpleAggregateFunction(sum)`) и объединяет множества сотрудников (`AggregateFunction(uniq)`, при чтении — `uniqMerge`). На журнале в 200 004 события в `events_daily` 3 269 строк. Запрос «события по дням» читает 3 269 строк вместо 200 004 (в 61 раз меньше), на диске 33 КБ против 10 МБ. На `events_daily` построены запросы 7–8 и две панели Grafana.

![Проверка подключения](images/01-clickhouse-check.png)

## Описание загрузки событий

Обработчик запроса только пишет событие в PostgreSQL. Переносом в ClickHouse занимается воркер.

1. `Events::log()` записывает событие и вызывает `Events::scheduleExport()`.
2. `scheduleExport()` выполняет `SET vetclinic:export:scheduled 1 NX EX 60` (префикс `vetclinic:` добавляет Redis-клиент приложения). Ключ записывает только первый, и только он ставит задачу `events_export`. Сколько бы событий ни создала регистратура, в очереди одна задача выгрузки. TTL 60 с — страховка: если задача потерялась, через минуту можно поставить новую.
3. `EventsExportJob::handle()`:
   - удаляет `export:scheduled`, чтобы новые события поставили следующую задачу;
   - берёт блокировку `export:lock` (`NX EX 300`), чтобы два воркера не переносили одно и то же; блокировка занята — исключение, и воркер повторит позже.
4. `exportBatch()`:
   - узнаёт отметку прогресса: `SELECT max(id) FROM events` **в ClickHouse**;
   - выбирает из PostgreSQL следующие 5 000 событий вместе с именем и ролью сотрудника; время переводится в UTC (`to_char(... AT TIME ZONE 'UTC')`);
   - вставляет их одним `INSERT ... FORMAT JSONEachRow`. Повторяет, пока есть что переносить.
5. ClickHouse недоступен (исключение 503) — задача не падает, а пишет «Выгрузка событий отложена». Ничего не теряется: следующая задача или `php bin/export-events.php --all` продолжит с той же отметки.

Отметка хранится в самой копии. Поэтому повторный запуск ничего не дублирует, упавшая задача продолжает с места остановки, а после потери копии (`TRUNCATE`) всё переносится заново (это проверяет тест).

Скорость: 22 003 события — 0,3 с, 200 004 события — 2,0 с (около 98 000 событий в секунду).

![Перенос накопленного журнала](images/03-export-all.png)

Сквозная проверка: регистратор вошла, записала Рекса и перенесла запись.
- В очереди одна задача `events_export`, несмотря на несколько событий.
- TTL ключа — 60 с.
- После воркера ClickHouse и PostgreSQL совпадают.
- Вторая выгрузка нужна для `notification_sent`: это событие пишет сам воркер.

![Выгрузка через очередь](images/04-export-worker.png)

## Описание аналитических запросов

Все запросы лежат в [`sql/clickhouse-analytics.sql`](sql/clickhouse-analytics.sql). Запуск: `php bin/analytics-ch.php` (или `--only=N`, `--json`). Результаты ниже получены на журнале в 22 003 события за 30 дней.

**1. Количество событий каждого типа**
```sql
SELECT type, count() AS total FROM events GROUP BY type ORDER BY total DESC, type;
```
Больше всего событий у `notification_sent` (5 680) и `appointment_updated` (5 495). Дальше идут `appointment_created` (2 385), `login` (2 147) и `search` (2 000).

**2. Динамика по дням (14 дней)**
```sql
SELECT toDate(occurred_at) AS day, count() AS total FROM events
WHERE occurred_at >= now() - INTERVAL 14 DAY GROUP BY day ORDER BY day;
```
В будни 840–1 040 событий в день, в субботу около 650, в воскресенье 370.

**3. Пять самых активных сотрудников**
```sql
SELECT user_name AS name, user_role AS role, count() AS actions FROM events WHERE user_id != 0
GROUP BY user_id, user_name, user_role ORDER BY actions DESC, name LIMIT 5;
```
Первые две — регистраторы: Светлана (4 725) и Марина (3 489). За ними три врача (2 630, 2 195, 1 804).

**4. Категории за 7 дней с долями**
```sql
SELECT category, count() AS total,
       round(100 * total / (SELECT count() FROM events WHERE occurred_at >= now() - INTERVAL 7 DAY), 1) AS percent
FROM events WHERE occurred_at >= now() - INTERVAL 7 DAY GROUP BY category ORDER BY total DESC;
```
Распределение: data 41,7 %, job 26,8 %, auth 19,1 %, search 9 %, report 2,5 %, system 1 %.

**5. Часы пик (по Москве)**
```sql
SELECT toHour(toTimeZone(occurred_at, 'Europe/Moscow')) AS hour, count() AS total FROM events GROUP BY hour ORDER BY hour;
```
Два пика: 10–11 ч (2 373 и 2 393) и 17–18 ч (2 222 и 2 032). Время хранится в UTC, поэтому для клиники оно переводится в московское.

**0, 6. Примеры** — доля ошибок по дням; частые поисковые запросы со средним временем и числом «не найдено».

![Запросы 0–4](images/05-analytics-1.png)

**Свои запросы:**
- **7. Приёмы по дням недели** (из `events_daily`): записи, изменения, отмены; записей в среднем за день. В будни 88–101 запись в день, в субботу 68, в воскресенье 32.
- **8. Роли** (из `events_daily`, `uniqMerge`): действий и сколько разных сотрудников. 2 регистратора делают 8 214 действий, 3 врача — 6 629. На одного регистратора нагрузка почти вдвое выше, чем на врача.
- **9. Безопасность**: адреса с неудачными входами и часы попыток. Внешний адрес `198.51.100.23` дал 60 попыток за 40 минут ночью (2 ч), сразу по двум адресам почты.

![Запросы 5–9](images/06-analytics-2.png)

## Описание панели мониторинга Grafana

Grafana поднимается в `docker compose` вместе с источником данных и панелью (provisioning):
- `grafana/provisioning/datasources/clickhouse.yml` — источник `ClickHouse` (uid `clickhouse-events`, `http://clickhouse:8123`, пользователь `app`, база `analytics`);
- `grafana/provisioning/dashboards/dashboards.yml` — загружать панели из `grafana/dashboards/`;
- `grafana/dashboards/events.json` — панель «Ветклиника: журнал событий» (uid `vet-events`). Все 13 запросов фильтруются по периоду панели через `$__timeFilter(occurred_at)` или `$__timeFilter(day)`.

| Визуализация | Тип | Что показывает |
|---|---|---|
| Всего событий / Записей на приём / Поисков без результата / Неудачных входов | Stat | ключевые числа за период |
| События по типам | **Bar chart** | что происходит чаще всего |
| События по категориям | **Pie chart** | доли auth / data / job / search / report / system |
| Приёмы по дням: записи, изменения, отмены | **Time series** | динамика работы регистратуры (из `events_daily`) |
| Сбои: ошибки сервера и неудачные входы по часам | **Time series** | видны «авария» 10.12 и ночной подбор пароля 07.12 |
| Самые активные сотрудники | **Table** | действия и записи на приём по сотрудникам |
| Часы пик (по Москве) | Bar chart | нагрузка по часам суток |
| Самые частые поисковые запросы | Table | запрос, количество, среднее время, «не найдено» |
| Действия по ролям сотрудников | Pie chart | регистраторы / врачи / администратор / воркер (из `events_daily`) |
| Подозрительные адреса | Table | неудачные входы по IP |

![Панель Grafana](images/07-grafana-dashboard.png)

![Редактор панели: SQL-запрос](images/08-grafana-editor.png)

![Источник данных](images/09-grafana-datasource.png)

Как построить визуализацию руками и сохранить её в файл — в [docs/grafana.md](docs/grafana.md).

## Результаты сравнения скорости ClickHouse и PostgreSQL

Для сравнения в обеих базах создана таблица `events_big` одинаковой формы: 5 000 000 событий сети клиник за 90 дней, 500 сотрудников, 11 типов. В ClickHouse данные создаёт `INSERT ... SELECT FROM numbers()` (1,3 с), в PostgreSQL — `generate_series` (9,5 с). В PostgreSQL есть первичный ключ и индекс по времени. Каждый запрос выполнен 3 раза после прогрева, в таблице среднее. Время ClickHouse включает HTTP и разбор JSON в PHP.

| Запрос | PostgreSQL, мс | ClickHouse, мс | ClickHouse быстрее |
|--------|---------------:|---------------:|-------------------:|
| События по типам | 221 | 12 | ×18 |
| События по дням (90 дней) | 887 | 18 | ×50 |
| Десять самых активных сотрудников | 179 | 22 | ×8 |
| Среднее время по типам | 233 | 28 | ×8 |
| Часы суток за последние 7 дней | 252 | 4,9 | ×51 |
| Разных сотрудников среди поисков | 342 | 22 | ×16 |

Место на диске: PostgreSQL — 548 МБ (с индексами), ClickHouse — 69 МБ. ClickHouse компактнее в 8 раз.

![Сравнение](images/10-benchmark.png)

![График сравнения](images/11-chart-compare.png)

Почему ClickHouse быстрее:
- он читает только нужные столбцы (для «по типам» — один словарный столбец);
- столбцы сжаты;
- обработка идёт векторами и во всех ядрах.

Больше всего выигрыш на «по дням» и «за 7 дней». Сортировка по дню позволяет ClickHouse пропускать куски данных, а PostgreSQL вычисляет `occurred_at::date` для каждой строки. Меньше всего выигрыш там, где группировка по 500 сотрудникам и среднее по числу: работы с данными больше, а доля накладных расходов HTTP выше.

На маленьких данных разницы нет: 22 тысячи событий PostgreSQL группирует по дням за 42 мс. ClickHouse нужен, когда журнал растёт до миллионов строк.

## Анализ активности

Подробный анализ — в [docs/analysis.md](docs/analysis.md). Главное:
- Нагрузка ложится на регистратуру: на одного регистратора 4 108 действий за месяц, на одного врача — 2 210. Пики в 10–11 и 17–18 ч по Москве: в эти часы стоит держать двух регистраторов.
- В воскресенье записей на приём втрое меньше, чем в будни (32 против 88–101 в день).
- 10.12 с 14 до 16 ч был сбой: 28 ошибок 503 (Redis недоступен), доля ошибок за день 3,5 % вместо обычных 0,5 %.
- 07.12 в 02:13–02:52 был подбор пароля с внешнего адреса `198.51.100.23`: 60 попыток на `admin@` и несуществующий `director@`. Нужна блокировка по числу попыток.
- В поиске 49 раз набрали «вокцинация» с опечаткой (каждый девятый поиск про вакцинацию), и нечёткий поиск такие запросы находит. Без результата остаются «паспорт», «чипирование», «клещ» (по 23–24 раза): это кандидаты в синонимы или новые поля приёма. Запасной поиск в PostgreSQL (6 % запросов) медленнее втрое: в среднем 110 мс против 33 мс.

## Тестирование

```
php tests/api-tests.php                       # 364 проверки, все проходят
php tests/api-tests.php --skip-search --skip-analytics   # 232 проверки — без OpenSearch, ClickHouse и Grafana
```

Новые разделы:
- **20.** Подключение к ClickHouse, параметры и защита от инъекции, 503 при недоступности, структура `events` (MergeTree, разделы, ключ, TTL, типы), `events_daily` и представление, `insert` с кавычками и переводами строк.
- **21.** Выгрузка через очередь:
  - одна задача на несколько событий, TTL ключа, до воркера ClickHouse пуст, после — совпадает с PostgreSQL;
  - роль и объект события, неудачный вход без сотрудника, пароль не попал в копию, время в UTC;
  - повторный перенос, 12 000 событий пачками, нет дублей, дневные итоги совпадают;
  - блокировка, недоступный ClickHouse.
- **22.** Все 10 аналитических запросов сверяются с PostgreSQL.
- **23.** Файл панели (4 вида визуализаций, источник, `$__timeFilter`). Живая проверка: источник работает, панель загружена, все 13 запросов возвращают данные.
- **24. Свои проверки:**
  - сквозной путь «приём в API → очередь → ClickHouse»;
  - поиск доезжает с движком;
  - представление на вставке воркера;
  - `CLICKHOUSE_ENABLED=0`;
  - восстановление после потери копии;
  - `events_big` и `benchmark-ch.php`.

![Тесты](images/12-tests.png)

## Запуск

```sh
cd lab14/src
docker compose up -d                 # PostgreSQL, Redis, OpenSearch, ClickHouse, Grafana (нужно около 4 ГБ для Docker)
php bin/reset-db.php
php bin/clickhouse-init.php
php bin/clickhouse-check.php
PHP_CLI_SERVER_WORKERS=4 php -S localhost:8000 -t public
php bin/worker.php                   # в другом окне: выгружает события в ClickHouse
php bin/seed-events.php && php bin/seed-search-events.php && php bin/export-events.php --all
php bin/analytics-ch.php
php tests/api-tests.php              # воркер на время тестов остановить
```

Grafana: http://localhost:3000 (admin / admin), панель «Ветклиника: журнал событий». Сравнение скорости:

```sh
php bin/seed-clickhouse.php
php bin/load-bigevents.php
php bin/benchmark-ch.php
```

Без OpenSearch можно запустить `docker compose up -d db redis clickhouse grafana`, `SEARCH_ENABLED=0 php -S ...` и `php tests/api-tests.php --skip-search`.

## Вывод

ClickHouse решает другую задачу, чем PostgreSQL:
- **PostgreSQL** — рабочая база клиники: точечные чтения и изменения, транзакции, связи между таблицами;
- **ClickHouse** — копия журнала для вопросов «сколько, когда, кто» по всему журналу.

На 5 млн событий ClickHouse отвечает за 5–28 мс вместо 180–890 мс и занимает в 8 раз меньше места. Материализованное представление сокращает чтение дневной статистики ещё в 60 раз.

Связка «PostgreSQL → очередь → ClickHouse» надёжна:
- пользовательский запрос не ждёт аналитику;
- задачи склеиваются;
- отметка прогресса в самой копии делает перенос идемпотентным;
- недоступный ClickHouse ничего не ломает.

Цена — ещё один сервис и задержка копии на время очереди (секунды), что для аналитики допустимо.

Grafana превращает запросы в панель, где сразу видны пики нагрузки на регистратуру, сбой 10.12 и ночной подбор пароля. По этим событиям стоит настроить оповещения: доля `server_error` за час больше 2 %, больше 10 неудачных входов с одного адреса за 10 минут.

## Структура

```
lab14/
├── README.md
├── docs/analysis.md                               анализ активности сотрудников клиники
├── docs/grafana.md                                как устроена панель и как построить её руками
├── sql/clickhouse-schema.sql, clickhouse-analytics.sql   копии SQL
├── images/                                        скриншоты
└── src/
    ├── docker-compose.yml                         + ClickHouse 25.8.4 и Grafana 11.3.0
    ├── clickhouse/low-memory.xml, init.sql        настройки «для ноутбука», база analytics
    ├── grafana/provisioning/, grafana/dashboards/events.json   источник данных и панель
    ├── config/app.php                             блок clickhouse
    ├── app/Core/ClickHouse.php                    клиент ClickHouse (HTTP)
    ├── app/Core/Events.php                        scheduleExport(): SET NX EX + задача events_export
    ├── app/Jobs/EventsExportJob.php               перенос событий пачками
    ├── sql/clickhouse-schema.sql                  events, events_daily, events_daily_mv
    ├── sql/clickhouse-analytics.sql               запросы 0–9
    ├── bin/                                       clickhouse-check, clickhouse-init, export-events, analytics-ch,
    │                                              seed-search-events, seed-clickhouse, load-bigevents, benchmark-ch
    └── tests/api-tests.php                        разделы 20–24
```
