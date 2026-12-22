<?php
// app/Ai/AiException.php — ошибка при обращении к AI-сервису (ГОТОВО: менять не нужно).
//
// Кроме текста у ошибки есть три важных поля:
//   getCode()   — код ответа сервиса (401, 429, 500...) или 0, если ответа не было (нет связи, таймаут);
//   retryable   — имеет ли смысл повторить запрос: 429 (слишком часто), 5xx (сбой на стороне сервиса), таймаут — да;
//                 401 (неверный ключ), 400 (плохой запрос) — нет: сколько ни повторяй, получишь то же самое;
//   retryAfter  — через сколько секунд сервис просит повторить запрос (заголовок Retry-After), если сообщил.

declare(strict_types=1);

namespace App\Ai;

final class AiException extends \RuntimeException
{
    public int $attempts = 0;                                    // сколько попыток сделано до этой ошибки (заполняет Ai::callWithRetry)

    public function __construct(string $message, int $status = 0, public readonly bool $retryable = false, public readonly ?int $retryAfter = null, ?\Throwable $previous = null)
    {
        parent::__construct($message, $status, $previous);
    }
}
