<?php
// app/Ai/AiClient.php — единый интерфейс «клиент AI-сервиса» (ГОТОВО: менять не нужно).
//
// Приложение работает только с этим интерфейсом и не знает, какой сервис за ним стоит: Claude, OpenAI, Ollama или «ненастоящий» mock.
// Благодаря этому сервис можно заменить, не трогая остальной код: меняется только то, что создаёт Ai::client().

declare(strict_types=1);

namespace App\Ai;

interface AiClient
{
    // Имя адаптера: 'anthropic', 'openai' или 'mock'
    public function name(): string;

    // Название модели, например 'claude-haiku-5-5'
    public function model(): string;

    // Отправляет запрос модели и возвращает ответ.
    //   $system  — инструкция: кто ты и как отвечать (правила, которые не должны меняться от данных пользователя)
    //   $user    — сам запрос с данными пользователя
    //   $options — 'max_tokens' (длина ответа), 'temperature' (0 — строго и повторяемо, 1 — «творчески»), 'feature' (для mock)
    // Возвращает ['text' => 'ответ модели', 'input_tokens' => 120 или null, 'output_tokens' => 45 или null].
    // При ошибке бросает AiException.
    public function complete(string $system, string $user, array $options = []): array;
}
