# Система управления ветеринарной клиникой

Екатерина Парфенова, Елена Ярмуш.

- [Лабораторная работа №1](lab1/README.md) — предметная область.
- [Лабораторная работа №2](lab2/README.md) — проектирование системы.
- [Лабораторная работа №3](lab3/README.md) — архитектура.
- [Лабораторная работа №4](lab4/README.md) — макеты страниц.
- [Лабораторная работа №5](lab5/README.md) — клиентская логика.
- [Лабораторная работа №6](lab6/README.md) — серверная часть.
- [Лабораторная работа №7](lab7/README.md) — REST API.
- [Лабораторная работа №8](lab8/README.md) — база данных PostgreSQL.
- [Лабораторная работа №9](lab9/README.md) — интеграция клиента, сервера и базы данных, вход и роли.
- [Лабораторная работа №10](lab10/README.md) — кеширование данных в Redis.
- [Лабораторная работа №11](lab11/README.md) — асинхронная обработка данных: очереди и воркер.
- [Лабораторная работа №12](lab12/README.md) — сбор и обработка событий: журнал событий и его анализ.
- [Лабораторная работа №13](lab13/README.md) — полнотекстовый поиск по приёмам в OpenSearch.
- [Лабораторная работа №14](lab14/README.md) — анализ журнала событий клиники: ClickHouse и Grafana.

## Запуск

ЛР №5: открыть lab5/src/index.html в браузере.

ЛР №6: перейти в lab6/src и выполнить php -S localhost:8000 -t public.

ЛР №7: перейти в lab7/src и выполнить php -S localhost:8000 -t public.

ЛР №8: из lab8 выполнить docker compose up -d, затем docker compose exec db psql -U postgres -d vetdb и по порядку скрипты из lab8/sql (подробно в lab8/README.md).

ЛР №13: в lab13/src выполнить docker compose up -d (PostgreSQL, Redis, OpenSearch), php bin/reset-db.php, затем php -S localhost:8000 -t public и php bin/worker.php (подробно в lab13/README.md).

ЛР №14: в lab14/src выполнить docker compose up -d (PostgreSQL, Redis, OpenSearch, ClickHouse, Grafana), php bin/reset-db.php, php bin/clickhouse-init.php, затем сервер и воркер; Grafana — http://localhost:3000 (подробно в lab14/README.md).

Для ЛР №6–7 нужен PHP 8.2 или новее с mbstring. Работы запускаются отдельно. ЛР №6 возвращает страницы HTML, ЛР №7 — данные JSON.
