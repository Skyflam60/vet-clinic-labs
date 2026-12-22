# Образ для приложения и воркера (профиль app в docker-compose.yml): PHP 8.2 с расширениями, которые нужны системе.
#   pdo_pgsql — работа с PostgreSQL, redis — работа с Redis (кеш и очередь), pcntl — корректная остановка воркера.
# Сборка занимает несколько минут (расширение redis компилируется), но выполняется один раз.
FROM php:8.2-cli

RUN apt-get update \
 && apt-get install -y --no-install-recommends libpq-dev \
 && docker-php-ext-install pdo_pgsql pcntl \
 && pecl install redis \
 && docker-php-ext-enable redis \
 && rm -rf /var/lib/apt/lists/* /tmp/pear

WORKDIR /app
