<?php
// config/app.php — настройки приложения. Файл возвращает массив.

return [
    'name'         => 'Ветклиника · Задачи сотрудников',   // название системы
    'debug'        => getenv('APP_DEBUG') !== '0',   // true — в ответе 500 показывается текст ошибки, а в ответах есть X-DB-Queries (только при разработке! APP_DEBUG=0 выключает)
    'slow_ms'      => (int) (getenv('SLOW_MS') ?: 300),   // запросы API медленнее этого числа миллисекунд пишутся в журнал ошибок PHP (лабораторная работа №16)
    'token_ttl'    => 7200,               // срок жизни токена входа, секунд (2 часа)
    'cors_origins' => [],                 // адреса клиентов с ДРУГОГО origin, которым разрешён доступ к API
                                          // (пример: ['http://localhost:5500']); для клиента с того же адреса не нужно

    // Подключение к PostgreSQL. Значения можно переопределить переменными окружения, например:
    //   DB_PORT=5433 php -S localhost:8000 -t public
    // (в рабочей системе пароль хранится не в коде, а в переменных окружения или в файле .env вне репозитория)
    'db' => [
        'host'     => getenv('DB_HOST') ?: '127.0.0.1',
        'port'     => (int) (getenv('DB_PORT') ?: 5432),
        'name'     => getenv('DB_NAME') ?: 'taskapp',
        'user'     => getenv('DB_USER') ?: 'postgres',
        'password' => getenv('DB_PASSWORD') ?: 'secret',
    ],

    // Кеш в Redis. CACHE_ENABLED=0 выключает кеш целиком (приложение работает как в лабораторной работе №9).
    'cache' => [
        'enabled' => getenv('CACHE_ENABLED') !== '0',
        'host'    => getenv('REDIS_HOST') ?: '127.0.0.1',
        'port'    => (int) (getenv('REDIS_PORT') ?: 6379),
        'prefix'  => 'taskapp:',          // все ключи приложения начинаются с этого префикса
        'timeout' => 0.5,                 // секунд на подключение: недоступный Redis не должен «вешать» приложение
    ],

    // Очередь фоновых задач в Redis (лабораторная работа №11). Redis тот же, что и для кеша, но очередь не зависит от кеша:
    // CACHE_ENABLED=0 очередь не выключает. Значения можно переопределить переменными окружения.
    'queue' => [
        'mode'           => getenv('QUEUE_MODE') ?: 'async',            // async — через очередь; sync — выполнить сразу в запросе (для сравнения)
        'host'           => getenv('REDIS_HOST') ?: '127.0.0.1',
        'port'           => (int) (getenv('REDIS_PORT') ?: 6379),
        'prefix'         => 'taskapp:',                                 // ключи очереди: taskapp:queue:default и т. д.
        'timeout'        => 0.5,                                        // секунд на подключение
        'read_timeout'   => 10,                                         // секунд ожидания ответа Redis (должно быть больше времени ожидания задачи в reserve)
        'max_attempts'   => (int) (getenv('QUEUE_MAX_ATTEMPTS') ?: 3),  // сколько раз пробовать выполнить задачу, прежде чем отказаться
        'backoff'        => (int) (getenv('QUEUE_BACKOFF') ?: 2),       // пауза перед повтором: 2 с, 4 с, 8 с... (0 — повторять сразу)
        'notify_seconds' => (int) (getenv('NOTIFY_SECONDS') ?: 2),      // «отправка письма» занимает столько секунд (имитация медленной операции)
        'report_seconds' => (int) (getenv('REPORT_SECONDS') ?: 2),      // «построение отчёта» занимает столько секунд
    ],

    // Полнотекстовый поиск в OpenSearch (лабораторная работа №13). SEARCH_ENABLED=0 выключает OpenSearch целиком:
    // поиск продолжит работать через PostgreSQL (упрощённо). Адрес и порт можно переопределить переменными окружения.
    'search' => [
        'enabled'         => getenv('SEARCH_ENABLED') !== '0',
        'url'             => rtrim(getenv('OPENSEARCH_URL') ?: 'http://127.0.0.1:' . (getenv('OPENSEARCH_PORT') ?: '9200'), '/'),
        'index'           => 'tasks',     // имя ПСЕВДОНИМА (alias): приложение всегда обращается к нему, а сами индексы называются tasks_v<время>
        'connect_timeout' => 1,           // секунд на подключение: недоступный OpenSearch не должен «вешать» запрос
        'timeout'         => 10,          // секунд на выполнение запроса
    ],

    // Аналитическое хранилище ClickHouse (лабораторная работа №14). CLICKHOUSE_ENABLED=0 отключает выгрузку событий:
    // приложение работает как раньше, журнал остаётся только в PostgreSQL. Адрес и порт можно переопределить переменными окружения.
    'clickhouse' => [
        'enabled'         => getenv('CLICKHOUSE_ENABLED') !== '0',
        'url'             => rtrim(getenv('CLICKHOUSE_URL') ?: 'http://127.0.0.1:' . (getenv('CLICKHOUSE_PORT') ?: '8123'), '/'),
        'database'        => 'analytics',
        'user'            => getenv('CLICKHOUSE_USER') ?: 'app',
        'password'        => getenv('CLICKHOUSE_PASSWORD') ?: 'secret',
        'connect_timeout' => 1,           // секунд на подключение: недоступный ClickHouse не должен «вешать» запрос
        'timeout'         => 60,          // секунд на выполнение запроса (аналитические запросы бывают долгими)
        'export_batch'    => 5000,        // сколько событий переносится за один раз (одна вставка в ClickHouse)
    ],

    // AI-сервис (лабораторная работа №15). Режим выбирается переменной AI_MODE:
    //   mock       — «ненастоящий» AI: готовые ответы без сети и без ключа (по умолчанию: работает у всех, удобно для тестов);
    //   anthropic  — Claude API (нужен ANTHROPIC_API_KEY);
    //   openai     — любой OpenAI-совместимый API: OpenAI, OpenRouter, Ollama и другие (нужен OPENAI_API_KEY, у Ollama ключ не нужен).
    // Ключи берутся ТОЛЬКО из переменных окружения: в коде, в Git и в журнале ключа быть не должно.
    'ai' => [
        'mode'            => getenv('AI_MODE') ?: 'mock',
        'timeout'         => (int) (getenv('AI_TIMEOUT') ?: 20),           // секунд на ответ модели
        'connect_timeout' => 3,                                            // секунд на подключение
        'max_attempts'    => (int) (getenv('AI_MAX_ATTEMPTS') ?: 3),       // сколько раз пробовать, если сервис отвечает ошибкой, которую имеет смысл повторить
        'backoff_ms'      => (int) (getenv('AI_BACKOFF_MS') ?: 500),       // пауза перед повтором: 500 мс, 1000 мс, 2000 мс...
        'max_tokens'      => 400,                                          // верхняя граница длины ответа (токен — примерно 3–4 буквы)
        'max_text_chars'  => 2000,                                         // сколько символов текста пользователя отправляем модели (остальное отбрасывается)
        'cache_ttl'       => (int) (getenv('AI_CACHE_TTL') ?: 3600),       // сколько секунд хранить готовый ответ в Redis
        'rate_limit'      => (int) (getenv('AI_RATE_LIMIT') ?: 20),        // сколько AI-запросов в минуту разрешено одному участнику
        'rate_window'     => 60,                                           // длина «окна» подсчёта, секунд
        'anthropic' => [
            'url'     => rtrim(getenv('ANTHROPIC_URL') ?: 'https://api.anthropic.com', '/'),
            'key'     => getenv('ANTHROPIC_API_KEY') ?: '',
            'model'   => getenv('ANTHROPIC_MODEL') ?: 'claude-haiku-5-5',  // модель можно сменить без правки кода
            'version' => '2023-06-01',                                     // версия API: обязательный заголовок anthropic-version
        ],
        'openai' => [
            'url'   => rtrim(getenv('OPENAI_BASE_URL') ?: 'https://api.openai.com/v1', '/'),   // для Ollama: http://localhost:11434/v1
            'key'   => getenv('OPENAI_API_KEY') ?: '',
            'model' => getenv('OPENAI_MODEL') ?: 'gpt-4o-mini',
        ],
    ],
];
