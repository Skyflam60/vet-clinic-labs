-- =====================================================================
-- Лабораторная работа №12. Структура базы данных ветеринарной клиники (PostgreSQL)
-- Таблицы из лабораторных работ №8–11 плюс журнал событий (events).
-- Выполняется командой php bin/reset-db.php. Старые таблицы удаляются и создаются заново:
-- не запускайте этот файл на базе с данными, которые жалко потерять.
-- =====================================================================

SET client_min_messages = warning;   -- не показывать сообщения «таблицы ещё нет»
DROP TABLE IF EXISTS events_big, events, notifications, report_requests, auth_tokens, users, appointment_services, services, medical_records,
                     appointments, doctors, animals, owners CASCADE;

-- ---------------------------------------------------------------------
-- Владельцы животных (ресурс /api/owners из ЛР №7)
-- Почта необязательна: в API пустая строка, в базе NULL.
-- UNIQUE разрешает несколько NULL, поэтому владельцы без почты не мешают друг другу.
-- ---------------------------------------------------------------------
CREATE TABLE owners (
    id          SERIAL PRIMARY KEY,
    name        VARCHAR(150) NOT NULL CHECK (char_length(name) >= 3),
    phone       VARCHAR(20)  NOT NULL UNIQUE,
    email       VARCHAR(255) UNIQUE CHECK (email LIKE '%_@_%'),
    created_at  TIMESTAMP    NOT NULL DEFAULT NOW()
);

-- ---------------------------------------------------------------------
-- Животные (ресурс /api/animals). Связь 1:N с owners.
-- Владельца с животными удалить нельзя (RESTRICT, в API — ответ 409).
-- Вид по умолчанию 'other': API ЛР №7 передаёт только кличку и владельца.
-- ---------------------------------------------------------------------
CREATE TABLE animals (
    id          SERIAL PRIMARY KEY,
    owner_id    INTEGER      NOT NULL REFERENCES owners (id) ON DELETE RESTRICT,
    name        VARCHAR(100) NOT NULL CHECK (char_length(name) >= 3),
    species     VARCHAR(20)  NOT NULL DEFAULT 'other'
                CHECK (species IN ('dog', 'cat', 'bird', 'rodent', 'other')),
    breed       VARCHAR(100),
    sex         CHAR(1)      CHECK (sex IN ('m', 'f')),
    birth_date  DATE,
    weight_kg   NUMERIC(5, 2) CHECK (weight_kg > 0),
    created_at  TIMESTAMP    NOT NULL DEFAULT NOW()
);

-- ---------------------------------------------------------------------
-- Врачи. В ЛР №7 врач хранился строкой в каждом приёме; по правилу
-- нормализации имя врача вынесено в отдельную таблицу, в приёме — только номер.
-- ---------------------------------------------------------------------
CREATE TABLE doctors (
    id          SERIAL PRIMARY KEY,
    name        VARCHAR(150) NOT NULL CHECK (char_length(name) >= 3),
    specialty   VARCHAR(100) NOT NULL DEFAULT 'терапевт',
    phone       VARCHAR(20)  UNIQUE,
    is_active   BOOLEAN      NOT NULL DEFAULT TRUE
);

-- ---------------------------------------------------------------------
-- Приёмы — основная сущность (ресурс /api/appointments).
-- 1:N с animals: животное с приёмами удалить нельзя (RESTRICT, как 409 в API).
-- 1:N с doctors: врач уволен и удалён — приём остаётся без врача (SET NULL).
-- UNIQUE (doctor_id, scheduled_at): у врача не может быть двух приёмов в одно время.
-- ---------------------------------------------------------------------
CREATE TABLE appointments (
    id           SERIAL PRIMARY KEY,
    animal_id    INTEGER      NOT NULL REFERENCES animals (id) ON DELETE RESTRICT,
    doctor_id    INTEGER      REFERENCES doctors (id) ON DELETE SET NULL,
    title        VARCHAR(200) NOT NULL CHECK (char_length(title) >= 3),
    scheduled_at TIMESTAMP    NOT NULL,
    status       VARCHAR(20)  NOT NULL DEFAULT 'scheduled'
                 CHECK (status IN ('scheduled', 'done', 'cancelled')),
    created_at   TIMESTAMP    NOT NULL DEFAULT NOW(),
    CONSTRAINT appointments_doctor_time_key UNIQUE (doctor_id, scheduled_at)
);

-- ---------------------------------------------------------------------
-- Медицинская запись — результат приёма. Связь 1:1 с appointments:
-- первичный ключ одновременно является внешним, поэтому у приёма не больше одной записи.
-- Удалили приём — удалилась и запись (CASCADE).
-- ---------------------------------------------------------------------
CREATE TABLE medical_records (
    appointment_id INTEGER PRIMARY KEY REFERENCES appointments (id) ON DELETE CASCADE,
    complaints     TEXT,
    diagnosis      TEXT      NOT NULL CHECK (char_length(diagnosis) >= 3),
    prescriptions  TEXT,
    created_at     TIMESTAMP NOT NULL DEFAULT NOW()
);

-- ---------------------------------------------------------------------
-- Услуги клиники (прайс-лист). Деньги — NUMERIC, не REAL/FLOAT.
-- ---------------------------------------------------------------------
CREATE TABLE services (
    id          SERIAL PRIMARY KEY,
    name        VARCHAR(100)   NOT NULL UNIQUE,
    price       NUMERIC(10, 2) NOT NULL CHECK (price >= 0)
);

-- ---------------------------------------------------------------------
-- Связь N:M «приём — услуга». На приёме несколько услуг, услуга бывает на многих приёмах.
-- Составной первичный ключ не даёт добавить одну услугу в приём дважды
-- (для повтора увеличивается quantity).
-- price — цена на момент приёма: прайс может измениться, а счёт — нет.
-- Удалили приём — строки удалились (CASCADE); услугу, которая уже оказывалась,
-- удалить нельзя (RESTRICT), чтобы не потерять историю счетов.
-- ---------------------------------------------------------------------
CREATE TABLE appointment_services (
    appointment_id INTEGER        NOT NULL REFERENCES appointments (id) ON DELETE CASCADE,
    service_id     INTEGER        NOT NULL REFERENCES services (id)     ON DELETE RESTRICT,
    quantity       INTEGER        NOT NULL DEFAULT 1 CHECK (quantity > 0),
    price          NUMERIC(10, 2) NOT NULL CHECK (price >= 0),
    PRIMARY KEY (appointment_id, service_id)
);

-- ---------------------------------------------------------------------
-- Пользователи системы (сотрудники клиники, которые входят в программу).
-- Пароль хранится только в виде хеша (password_hash из PHP), открытого пароля в базе нет.
-- Роли: admin — администратор клиники, registrar — регистратор, doctor — врач.
-- ---------------------------------------------------------------------
CREATE TABLE users (
    id             SERIAL PRIMARY KEY,
    name           VARCHAR(100) NOT NULL CHECK (char_length(name) >= 2),
    email          VARCHAR(255) NOT NULL UNIQUE,
    role           VARCHAR(20)  NOT NULL DEFAULT 'registrar'
                   CHECK (role IN ('admin', 'registrar', 'doctor')),
    password_hash  VARCHAR(255) NOT NULL,
    created_at     TIMESTAMP    NOT NULL DEFAULT NOW()
);

-- ---------------------------------------------------------------------
-- Токены входа. Хранится не сам токен, а его хеш (SHA-256): утечка таблицы не даёт войти в систему.
-- При удалении пользователя его токены удаляются вместе с ним (CASCADE).
-- ---------------------------------------------------------------------
CREATE TABLE auth_tokens (
    token_hash  CHAR(64) PRIMARY KEY,
    user_id     INTEGER NOT NULL REFERENCES users (id) ON DELETE CASCADE,
    expires_at  TIMESTAMPTZ NOT NULL
);

-- ---------------------------------------------------------------------
-- Журнал писем владельцам. Строку пишет воркер (NotificationJob), когда «отправил» письмо.
-- UNIQUE (job_id, recipient): повтор той же задачи после сбоя не создаёт второго письма (идемпотентность).
-- ---------------------------------------------------------------------
CREATE TABLE notifications (
    id              SERIAL PRIMARY KEY,
    job_id          VARCHAR(32)  NOT NULL,
    appointment_id  INTEGER      REFERENCES appointments (id) ON DELETE SET NULL,
    recipient       VARCHAR(255) NOT NULL,
    subject         VARCHAR(200) NOT NULL,
    message         TEXT         NOT NULL,
    created_at      TIMESTAMP    NOT NULL DEFAULT NOW(),
    UNIQUE (job_id, recipient)
);

-- ---------------------------------------------------------------------
-- Заявки на отчёт по приёмам. Строку создаёт обработчик запроса (queued), заполняет воркер: processing, затем done или failed.
-- Параметры отчёта (период, статус) хранятся в заявке, а в задачу очереди кладётся только номер заявки.
-- ---------------------------------------------------------------------
CREATE TABLE report_requests (
    id           SERIAL PRIMARY KEY,
    user_id      INTEGER     NOT NULL REFERENCES users (id) ON DELETE CASCADE,
    date_from    DATE,
    date_to      DATE,
    status_filter VARCHAR(20) CHECK (status_filter IN ('scheduled', 'done', 'cancelled')),
    status       VARCHAR(20) NOT NULL DEFAULT 'queued' CHECK (status IN ('queued', 'processing', 'done', 'failed')),
    file_name    VARCHAR(100),
    rows_count   INTEGER,
    total_revenue NUMERIC(12, 2),
    error        TEXT,
    created_at   TIMESTAMP   NOT NULL DEFAULT NOW(),
    finished_at  TIMESTAMP
);

-- ---------------------------------------------------------------------
-- Журнал событий: кто, когда и что сделал в системе. Журнал только дополняется: записи не изменяют и не удаляют
-- (исключение — очистка по сроку хранения, bin/events-purge.php).
--   occurred_at  когда (TIMESTAMPTZ: время с часовым поясом)
--   type         что произошло: login, appointment_created, server_error... (список — App\Core\Events::TYPES)
--   category     группа типов: auth, data, report, job, system
--   user_id      кто (NULL: неудачный вход с неизвестной почтой, ошибка до входа, событие воркера)
--   entity_type, entity_id  над чем: appointment 15, animal 3...
--   description  описание словами для человека
--   details      подробности (JSONB), у каждого типа свои; секретов в них нет
--   ip, request_id  адрес клиента и номер запроса (совпадает с заголовком ответа X-Request-Id)
-- ---------------------------------------------------------------------
CREATE TABLE events (
    id           BIGSERIAL PRIMARY KEY,
    occurred_at  TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    type         VARCHAR(40) NOT NULL,
    category     VARCHAR(20) NOT NULL CHECK (category IN ('auth', 'data', 'report', 'job', 'system', 'search')),
    user_id      INTEGER REFERENCES users (id) ON DELETE SET NULL,
    entity_type  VARCHAR(30),
    entity_id    INTEGER,
    description  TEXT NOT NULL,
    details      JSONB NOT NULL DEFAULT '{}',
    ip           VARCHAR(45),
    request_id   VARCHAR(16)
);

-- Индексы на внешние ключи и частые условия запросов API (лабораторная работа №8)
CREATE INDEX idx_animals_owner_id          ON animals (owner_id);
CREATE INDEX idx_appointments_animal_id    ON appointments (animal_id);
CREATE INDEX idx_appointments_scheduled_at ON appointments (scheduled_at);
CREATE INDEX idx_auth_tokens_user_id       ON auth_tokens (user_id);
CREATE INDEX idx_notifications_appointment_id ON notifications (appointment_id);
-- Журнал читают по времени, по типу за период и по участнику
CREATE INDEX idx_events_occurred_at ON events (occurred_at);
CREATE INDEX idx_events_type_time ON events (type, occurred_at);
CREATE INDEX idx_events_user_id ON events (user_id);
