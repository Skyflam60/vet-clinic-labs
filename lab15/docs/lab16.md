# Подготовка к лабораторной работе №16

Команды выполняются из `src`. Для базового запуска нужны PostgreSQL, Redis, PHP и воркер. OpenSearch, ClickHouse и Grafana относятся к дополнительным проверкам и в прогон №15 не входили.

| Компонент | Как проверить | Признак исправности |
|---|---|---|
| Клиент | Открыть /client/, войти под Анной | Отображаются задачи клиники |
| API | Во вкладке «Сеть» открыть запрос GET /api/tasks после входа | HTTP 200 и список карточек |
| PostgreSQL | `docker compose exec db pg_isready -U postgres` | Сервер принимает подключения |
| Redis | `php bin/redis-check.php` | Доступны чтение и запись |
| Очередь | `php bin/queue-stats.php` до и после `php bin/worker.php --until-empty` с заявкой на сводку | Очередь обработана, заявка получила результат |
| Журнал | GET /api/events?type=ai_request с токеном руководителя после нажатия «Резюме» | Есть событие с моделью и статусом |
| OpenSearch | `php bin/search-check.php`, затем `php bin/reindex.php` на учебной базе | Поиск по слову «форма» находит задачу №2 |
| ClickHouse | `php bin/clickhouse-check.php` | Сервер отвечает на проверочный запрос |
| Grafana | Открыть http://localhost:3000 после загрузки событий в ClickHouse | Панели отображают данные за выбранный период |
| AI | `php bin/ai-check.php --stub` и кнопка «К приёму» | Адаптеры проходят проверки. В режиме mock видны три пункта |

Для дополнительных компонентов выполните `docker compose up -d opensearch clickhouse grafana`. После готовности серверов на отдельной учебной базе выполните `php bin/clickhouse-init.php` и `php bin/export-events.php`. Для поиска через OpenSearch запустите PHP с SEARCH_ENABLED=1.
