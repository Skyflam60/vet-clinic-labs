<?php
// app/Core/ClickHouse.php — клиент аналитической базы данных ClickHouse (лабораторная работа №14).
//
// ClickHouse — база данных для анализа больших объёмов событий: она хранит данные по столбцам и очень быстро считает суммы,
// количества и средние по миллионам строк. PostgreSQL остаётся главной базой клиники (владельцы, животные, врачи, приёмы,
// журнал событий), а ClickHouse получает КОПИЮ журнала и отвечает на вопросы вроде «сколько приёмов записала регистратура
// по дням», «в какие часы пик нагрузки», «что ищут чаще всего».
//
// Как приложение разговаривает с ClickHouse: через HTTP, как с обычным сайтом. Запрос — это POST на порт 8123:
//     POST http://localhost:8123/?database=analytics        тело запроса:  SELECT count() FROM events FORMAT JSONEachRow
//     заголовки X-ClickHouse-User и X-ClickHouse-Key — имя и пароль.
// Ответ — текст; в формате JSONEachRow это строки JSON, по одной на каждую строку результата. Отдельная библиотека не нужна: хватает curl.
//
// Если ClickHouse недоступен, методы бросают исключение с кодом 503. Приложение не падает: выгрузка событий (app/Jobs/EventsExportJob.php)
// просто откладывает работу, а запросы пользователей к PostgreSQL продолжают работать.

declare(strict_types=1);

namespace App\Core;

final class ClickHouse
{
    // Включена ли выгрузка в ClickHouse. CLICKHOUSE_ENABLED=0 выключает её целиком.
    public static function enabled(): bool
    {
        return (bool) config('clickhouse')['enabled'];
    }

    // Отправляет запрос в ClickHouse и возвращает ответ как текст.
    //   $sql      — текст запроса;
    //   $body     — данные для вставки (строки JSON); если указаны, запрос уходит в адрес (параметр query), а тело занимают данные;
    //   $settings — настройки запроса (например, ['output_format_json_quote_64bit_integers' => 0]); они передаются в адресе.
    // Ошибки: ClickHouse недоступен — исключение с кодом 503; ClickHouse ответил ошибкой (неверный запрос, нет таблицы) — исключение с её текстом.
    public static function request(string $sql, string $body = '', array $settings = []): string
    {
        $c = config('clickhouse');
        $params = $settings + ['database' => $c['database']];    // база по умолчанию — analytics; настройки могут её заменить (так создают саму базу)
        if ($body !== '') {
            $params['query'] = $sql;                              // данные заняли тело запроса, поэтому сам запрос идёт в адресе
        }
        $ch = curl_init($c['url'] . '/?' . http_build_query($params));
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body !== '' ? $body : $sql,
            CURLOPT_HTTPHEADER     => ['X-ClickHouse-User: ' . $c['user'], 'X-ClickHouse-Key: ' . $c['password']],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => $c['connect_timeout'],
            CURLOPT_TIMEOUT        => $c['timeout'],
        ]);
        $response = curl_exec($ch);
        if ($response === false) {                                // до сервера не достучались (не запущен, не тот порт)
            $error = curl_error($ch);
            curl_close($ch);
            throw new \RuntimeException('ClickHouse недоступен (' . $c['url'] . '): ' . $error, 503);
        }
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($status !== 200) {                                    // сервер ответил, но с ошибкой: в тексте ответа её описание
            throw new \RuntimeException('ClickHouse: ' . trim(explode("\n", $response)[0]));
        }
        return $response;
    }

    // Выполняет запрос на выборку и возвращает строки результата как массивы: [['type' => 'appointment_created', 'total' => 42], ...].
    //   $params — значения для параметров запроса: query('SELECT ... WHERE id = {id:UInt32}', ['id' => 5]).
    //   Параметры подставляет сам ClickHouse, а не склейка строк: так значение не может превратиться в часть запроса (защита от SQL-инъекций).
    public static function query(string $sql, array $params = []): array
    {
        $settings = ['output_format_json_quote_64bit_integers' => 0];    // иначе большие числа (count() и т. п.) придут строками
        foreach ($params as $name => $value) {
            $settings['param_' . $name] = $value;
        }
        $text = self::request(rtrim(trim($sql), ';') . ' FORMAT JSONEachRow', '', $settings);
        $rows = [];
        foreach (explode("\n", $text) as $line) {                        // JSONEachRow: одна строка результата — одна строка текста
            if ($line !== '') {
                $rows[] = json_decode($line, true);
            }
        }
        return $rows;
    }

    // Выполняет запрос без результата (создание таблицы, очистка): CREATE, DROP, TRUNCATE.
    public static function execute(string $sql): void
    {
        self::request($sql);
    }

    // Вставляет строки в таблицу одним запросом и возвращает их число.
    //   $rows — массив строк-массивов с именами столбцов: [['id' => 1, 'type' => 'appointment_created', ...], ...].
    // В ClickHouse данные вставляют ПАЧКАМИ: одна вставка тысяч строк стоит почти как одна вставка одной строки,
    // а тысяча вставок по одной строке завалит сервер служебной работой (каждая вставка создаёт отдельный кусок данных).
    public static function insert(string $table, array $rows): int
    {
        if ($rows === []) {
            return 0;
        }
        if (!preg_match('/^[a-z_]+$/', $table)) {
            throw new \InvalidArgumentException('Недопустимое имя таблицы: ' . $table);   // имя таблицы подставляется в запрос: проверяем его
        }
        $lines = array_map(fn(array $row): string => json_encode($row, JSON_UNESCAPED_UNICODE), $rows);   // каждая строка — одна строка JSON
        self::request('INSERT INTO ' . $table . ' FORMAT JSONEachRow', implode("\n", $lines));
        return count($rows);
    }

    // Отвечает ли ClickHouse: true, если запрос SELECT 1 выполнился.
    public static function ping(): bool
    {
        try {
            return trim(self::request('SELECT 1')) === '1';
        } catch (\Throwable) {
            return false;
        }
    }
}
