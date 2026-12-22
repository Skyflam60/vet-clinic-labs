<?php
// app/Ai/OpenAiClient.php — адаптер OpenAI-совместимого API (OpenAI, OpenRouter, Ollama, многие другие сервисы).
//
// Запрос:  POST {url}/chat/completions
//          заголовки: Authorization: Bearer <ключ> (у локальной Ollama ключа нет), content-type: application/json
//          тело:      {"model": "...", "max_tokens": 400, "messages": [{"role": "system", "content": "инструкция"}, {"role": "user", "content": "запрос"}]}
// Ответ:   {"choices": [{"message": {"role": "assistant", "content": "ответ модели"}}], "usage": {"prompt_tokens": 12, "completion_tokens": 30}}
// Ошибка:  код 4xx или 5xx и тело {"error": {"message": "что случилось", "type": "..."}}
// Для Ollama: OPENAI_BASE_URL=http://localhost:11434/v1, OPENAI_MODEL=<имя скачанной модели>, ключ можно не задавать.

declare(strict_types=1);

namespace App\Ai;

final class OpenAiClient implements AiClient
{
    public function __construct(private string $url, private string $key, private string $model,
                                private int $timeout = 20, private int $connectTimeout = 3)
    {
    }

    public function name(): string
    {
        return 'openai';
    }

    public function model(): string
    {
        return $this->model;
    }

    // Отправка запроса (ГОТОВО). Разбор ответа вы пишете в parse() (TODO 1.2), по образцу Claude.
    public function complete(string $system, string $user, array $options = []): array
    {
        $body = [
            'model'      => $this->model,
            'max_tokens' => $options['max_tokens'] ?? 400,
            'messages'   => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user]],
        ];
        if (isset($options['temperature'])) {
            $body['temperature'] = $options['temperature'];
        }
        $headers = ['content-type: application/json'];
        if ($this->key !== '') {
            $headers[] = 'Authorization: Bearer ' . $this->key;
        }
        return $this->parse(AiHttp::post($this->url . '/chat/completions', $headers, $body, $this->timeout, $this->connectTimeout));
    }

    // Разбирает ответ сервиса так же, как AnthropicClient::parse, но с другой формой JSON.
    public function parse(array $response): array
    {
        $status = $response['status'];
        $data = json_decode($response['body'], true);

        if ($status >= 200 && $status < 300) {
            $text = is_array($data) ? ($data['choices'][0]['message']['content'] ?? null) : null;
            if (!is_string($text)) {
                throw new AiException('AI-сервис вернул ответ в неожиданном формате', 502);
            }
            return [
                'text'          => $text,
                'input_tokens'  => $data['usage']['prompt_tokens'] ?? null,        // здесь токены называются иначе
                'output_tokens' => $data['usage']['completion_tokens'] ?? null,
            ];
        }

        $message = is_array($data) ? ($data['error']['message'] ?? 'HTTP ' . $status) : 'HTTP ' . $status;
        $retryable = $status === 429 || $status >= 500;
        $retryAfter = isset($response['headers']['retry-after']) ? (int) $response['headers']['retry-after'] : null;
        throw new AiException($message, $status, $retryable, $retryAfter);
    }
}
