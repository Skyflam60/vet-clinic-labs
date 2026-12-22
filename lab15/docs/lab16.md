# Подготовка к лабораторной работе №16

Мы выполняли команды из `src`. Для базового запуска нужны PostgreSQL, Redis, PHP и воркер. OpenSearch, ClickHouse и Grafana относятся к дополнительным проверкам и в прогон №15 не входили.

| Компонент | Как проверить | Признак исправности |
|---|---|---|
| Клиент | Открываем /client/ и входим как Анна | Отображаются задачи клиники |
| API | Во вкладке «Сеть» проверяем запрос GET /api/tasks после входа | HTTP 200 и список карточек |
| PostgreSQL | `docker compose exec db pg_isready -U postgres` | Сервер принимает подключения |
| Redis | `php bin/redis-check.php` | Доступны чтение и запись |
| Очередь | `php bin/queue-stats.php` до и после `php bin/worker.php --until-empty` с заявкой на сводку | Очередь обработана, заявка получила результат |
| Журнал | GET /api/events с токеном руководителя после нажатия «Резюме» | Есть событие с операцией и статусом |
| OpenSearch | `php bin/search-check.php`, затем `php bin/reindex.php` на учебной базе | Поиск по слову «форма» находит задачу №2 |
| ClickHouse | `php bin/clickhouse-check.php` | Сервер отвечает на проверочный запрос |
| Grafana | Открываем http://localhost:3000 после загрузки событий в ClickHouse | Панели отображают данные за выбранный период |
| Помощник | Кнопка «К приёму» | Адаптеры проходят проверки. В режиме mock видны три пункта |

Для дополнительных компонентов мы предусмотрели команду `docker compose up -d opensearch clickhouse grafana`. Для инициализации и выгрузки мы подготовили команды `php bin/clickhouse-init.php` и `php bin/export-events.php`. Для поиска через OpenSearch мы предусмотрели запуск PHP с SEARCH_ENABLED=1.
