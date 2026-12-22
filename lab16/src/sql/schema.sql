-- =====================================================================
-- Лабораторная работа №15. Структура базы данных PostgreSQL
-- Схема из лабораторной работы №12 (журнал событий events); добавлена категория событий search (лаба №13) и ai (лаба №15); таблица ai_jobs хранит фоновые AI-задачи.
-- Выполняется командой php bin/reset-db.php (или в psql: \i /sql/schema.sql). Старые таблицы удаляются.
-- =====================================================================

SET client_min_messages = warning;   -- не показывать сообщения «таблицы ещё нет»
DROP TABLE IF EXISTS ai_jobs, events_big, events, notifications, report_requests, auth_tokens, tasks, projects, users CASCADE;   -- events_big: большая таблица для сравнения скорости (bin/load-bigevents.php)

-- Участники команды. Пароль хранится только в виде хеша (password_hash из PHP).
CREATE TABLE users (
    id             SERIAL PRIMARY KEY,
    name           VARCHAR(100) NOT NULL,
    email          VARCHAR(255) NOT NULL UNIQUE,
    role           VARCHAR(20)  NOT NULL DEFAULT 'developer'
                   CHECK (role IN ('manager', 'developer', 'tester')),
    password_hash  VARCHAR(255) NOT NULL,
    created_at     TIMESTAMP    NOT NULL DEFAULT NOW()
);

CREATE TABLE projects (
    id           SERIAL PRIMARY KEY,
    title        VARCHAR(150) NOT NULL,
    description  TEXT NOT NULL DEFAULT '',
    created_at   TIMESTAMP NOT NULL DEFAULT NOW()
);

-- Задачи. Проект с задачами удалить нельзя (RESTRICT): в API это ответ 409.
CREATE TABLE tasks (
    id           SERIAL PRIMARY KEY,
    project_id   INTEGER NOT NULL REFERENCES projects (id) ON DELETE RESTRICT,
    title        VARCHAR(200) NOT NULL CHECK (char_length(title) >= 3),
    description  TEXT NOT NULL DEFAULT '',
    status       VARCHAR(20) NOT NULL DEFAULT 'new' CHECK (status IN ('new', 'in_progress', 'done')),
    priority     VARCHAR(10) NOT NULL DEFAULT 'medium' CHECK (priority IN ('low', 'medium', 'high')),
    due_date     DATE,
    created_at   TIMESTAMP NOT NULL DEFAULT NOW()
);

-- Токены входа. Хранится не сам токен, а его хеш (SHA-256): утечка таблицы не даёт войти в систему.
-- При удалении участника его токены удаляются вместе с ним (CASCADE).
CREATE TABLE auth_tokens (
    token_hash  CHAR(64) PRIMARY KEY,
    user_id     INTEGER NOT NULL REFERENCES users (id) ON DELETE CASCADE,
    expires_at  TIMESTAMPTZ NOT NULL
);

-- Уведомления участникам. Их создаёт фоновая задача (воркер), а не обработчик запроса.
-- job_id — номер задачи в очереди. Пара (job_id, user_id) уникальна: если воркер упал после записи и задачу выполнили повторно,
-- второго такого же уведомления не появится (идемпотентность: повтор безопасен).
CREATE TABLE notifications (
    id          SERIAL PRIMARY KEY,
    job_id      VARCHAR(32) NOT NULL,
    user_id     INTEGER NOT NULL REFERENCES users (id) ON DELETE CASCADE,
    task_id     INTEGER REFERENCES tasks (id) ON DELETE SET NULL,
    message     TEXT NOT NULL,
    created_at  TIMESTAMP NOT NULL DEFAULT NOW(),
    UNIQUE (job_id, user_id)
);

-- Заявки на отчёт. Строку создаёт обработчик запроса (статус queued), а заполняет воркер: processing, затем done или failed.
CREATE TABLE report_requests (
    id           SERIAL PRIMARY KEY,
    user_id      INTEGER NOT NULL REFERENCES users (id) ON DELETE CASCADE,
    status       VARCHAR(20) NOT NULL DEFAULT 'queued' CHECK (status IN ('queued', 'processing', 'done', 'failed')),
    file_name    VARCHAR(100),
    rows_count   INTEGER,
    error        TEXT,
    created_at   TIMESTAMP NOT NULL DEFAULT NOW(),
    finished_at  TIMESTAMP
);

-- Журнал событий (лабораторная работа №12). Одна строка — одно событие: что произошло, когда, кто и над чем.
--   type, category  что произошло: 'login', 'task_created'...; категория: auth (вход и выход), data (изменение данных), system (ошибки), search (поисковые запросы)
--   user_id         кто выполнил действие; NULL, если неизвестно (вход с неизвестным email, ошибка до входа); при удалении участника записи остаются (SET NULL)
--   entity_type/id  над чем выполнено действие: задача №5, проект №2
--   details         дополнительные данные в формате JSONB (изменённые поля, адрес запроса...); секретов здесь быть не должно
--   request_id      номер запроса: совпадает с заголовком ответа X-Request-Id
-- Записи журнала не изменяют и не удаляют: журнал только дополняется.
CREATE TABLE events (
    id           BIGSERIAL PRIMARY KEY,
    occurred_at  TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    type         VARCHAR(40) NOT NULL,
    category     VARCHAR(20) NOT NULL CHECK (category IN ('auth', 'data', 'system', 'search', 'ai')),
    user_id      INTEGER REFERENCES users (id) ON DELETE SET NULL,
    entity_type  VARCHAR(30),
    entity_id    INTEGER,
    description  TEXT NOT NULL,
    details      JSONB NOT NULL DEFAULT '{}',
    ip           VARCHAR(45),
    request_id   VARCHAR(16)
);

-- Фоновые AI-задачи (лабораторная работа №15). Строку создаёт обработчик запроса (статус queued), а заполняет воркер:
-- processing, затем done (в result лежит ответ модели) или failed (в error причина). Устроена так же, как report_requests.
CREATE TABLE ai_jobs (
    id           SERIAL PRIMARY KEY,
    user_id      INTEGER NOT NULL REFERENCES users (id) ON DELETE CASCADE,
    kind         VARCHAR(30) NOT NULL,
    entity_id    INTEGER,
    status       VARCHAR(20) NOT NULL DEFAULT 'queued' CHECK (status IN ('queued', 'processing', 'done', 'failed')),
    result       TEXT,
    error        TEXT,
    created_at   TIMESTAMP NOT NULL DEFAULT NOW(),
    finished_at  TIMESTAMP
);

-- Индексы на внешние ключи и столбцы поиска (лекция 2.2, лабораторная работа №8)
CREATE INDEX idx_tasks_project_id ON tasks (project_id);
CREATE INDEX idx_auth_tokens_user_id ON auth_tokens (user_id);
CREATE INDEX idx_notifications_user_id ON notifications (user_id);
-- Журнал читают по времени, по типу и по участнику (лабораторная работа №8: индекс нужен столбцам, по которым ищут и сортируют)
CREATE INDEX idx_events_occurred_at ON events (occurred_at);
CREATE INDEX idx_events_type_time ON events (type, occurred_at);
CREATE INDEX idx_events_user_id ON events (user_id);

-- Индексы, найденные при профилировании (лабораторная работа №16):
--   поиск по части названия (ILIKE '%слово%') не использует обычный индекс; расширение pg_trgm и GIN-индекс по триграммам ускоряют его
--   в сотни раз (на 500 тысячах задач: с 300 мс до нескольких миллисекунд);
--   сортировка по сроку (ORDER BY due_date, id) без индекса сортирует всю таблицу;
--   удаление просроченных токенов (WHERE expires_at < now()) при каждом входе просматривает всю таблицу токенов;
--   внешние ключи user_id в report_requests и ai_jobs: без индекса удаление участника сканирует эти таблицы целиком.
CREATE EXTENSION IF NOT EXISTS pg_trgm;
CREATE INDEX idx_tasks_title_trgm ON tasks USING gin (title gin_trgm_ops);
CREATE INDEX idx_tasks_due_date ON tasks (due_date, id);
CREATE INDEX idx_auth_tokens_expires_at ON auth_tokens (expires_at);
CREATE INDEX idx_report_requests_user_id ON report_requests (user_id);
CREATE INDEX idx_ai_jobs_user_id ON ai_jobs (user_id);

