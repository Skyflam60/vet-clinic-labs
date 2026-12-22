-- Выполняется один раз при первом запуске контейнера ClickHouse: создаёт базу analytics.
-- (Таблицы создаёт php bin/clickhouse-init.php.) База нужна заранее, чтобы источник данных Grafana сразу показывал «работает».
CREATE DATABASE IF NOT EXISTS analytics;
