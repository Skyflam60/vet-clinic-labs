<?php
// app/Ai/AiHttp.php — отправка запроса к AI-сервису по HTTP (ГОТОВО: менять не нужно).
// Это «транспорт»: он только отправляет JSON и возвращает код ответа, заголовки и тело, а смысл ответа разбирают адаптеры.

declare(strict_types=1);

namespace App\Ai;

final class AiHttp
{
    // POST с телом JSON. Возвращает ['status' => 200, 'headers' => ['retry-after' => '2', ...], 'body' => '{...}'].
    // Если ответа нет вообще (нет связи, таймаут), бросает AiException с кодом 0: такую ошибку имеет смысл повторить.
    public static function post(string $url, array $headers, array $body, int $timeout, int $connectTimeout): array
    {
        $responseHeaders = [];
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode($body, JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $timeout,              // сколько секунд ждать ответа целиком
            CURLOPT_CONNECTTIMEOUT => $connectTimeout,       // сколько секунд ждать подключения
            CURLOPT_HEADERFUNCTION => function ($ch, string $line) use (&$responseHeaders): int {
                if (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $responseHeaders[strtolower(trim($name))] = trim($value);
                }
                return strlen($line);
            },
        ]);
        $text = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($text === false) {
            throw new AiException('Нет связи с AI-сервисом: ' . $error, 0, true);
        }
        return ['status' => $status, 'headers' => $responseHeaders, 'body' => (string) $text];
    }
}
