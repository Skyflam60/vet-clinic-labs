<?php
// app/Ai/AnthropicClient.php — адаптер Claude API (Anthropic Messages API).
//
// Запрос:  POST {url}/v1/messages
//          заголовки: x-api-key (ключ), anthropic-version (версия API), content-type: application/json
//          тело:      {"model": "...", "max_tokens": 400, "system": "инструкция", "messages": [{"role": "user", "content": "запрос"}]}
// Ответ:   {"content": [{"type": "text", "text": "ответ модели"}], "usage": {"input_tokens": 12, "output_tokens": 30}, ...}
// Ошибка:  код 4xx или 5xx и тело {"type": "error", "error": {"type": "...", "message": "что случилось"}}

declare(strict_types=1);

namespace App\Ai;

final class AnthropicClient implements AiClient
{
    public function __construct(private string $url, private string $key, private string $model, private string $version = '2023-06-01',
                                private int $timeout = 20, private int $connectTimeout = 3)
    {
    }

    public function name(): string
    {
        return 'anthropic';
    }

    public function model(): string
    {
        return $this->model;
    }

    // Отправка запроса (ГОТОВО). Разбор ответа вы пишете в parse() (TODO 1.1).
    public function complete(string $system, string $user, array $options = []): array
    {
        if ($this->key === '') {
            throw new AiException('Не задан ключ API: переменная окружения ANTHROPIC_API_KEY', 401);
        }
        $body = [
            'model'      => $this->model,
            'max_tokens' => $options['max_tokens'] ?? 400,
            'system'     => $system,
            'messages'   => [['role' => 'user', 'content' => $user]],
        ];
        if (isset($options['temperature'])) {
            $body['temperature'] = $options['temperature'];
        }
        $headers = ['x-api-key: ' . $this->key, 'anthropic-version: ' . $this->version, 'content-type: application/json'];
        return $this->parse(AiHttp::post($this->url . '/v1/messages', $headers, $body, $this->timeout, $this->connectTimeout));
    }

    // Разбирает ответ сервиса: $response = ['status' => 200, 'headers' => [...], 'body' => '...'] (заголовки с именами в нижнем регистре).
    // Возвращает ['text' => ..., 'input_tokens' => ..., 'output_tokens' => ...] или бросает AiException.
    public function parse(array $response): array
    {
        $status = $response['status'];
        $data = json_decode($response['body'], true);

        if ($status >= 200 && $status < 300) {
            if (!is_array($data) || !is_array($data['content'] ?? null)) {
                throw new AiException('AI-сервис вернул ответ в неожиданном формате', 502);
            }
            $text = '';
            foreach ($data['content'] as $block) {                       // ответ состоит из блоков; нам нужны текстовые
                if (($block['type'] ?? '') === 'text') {
                    $text .= $block['text'] ?? '';
                }
            }
            return [
                'text'          => $text,
                'input_tokens'  => $data['usage']['input_tokens'] ?? null,
                'output_tokens' => $data['usage']['output_tokens'] ?? null,
            ];
        }

        // Ошибка: повторять имеет смысл только 429 (слишком часто), 5xx и 529 (сервис перегружен)
        $message = is_array($data) ? ($data['error']['message'] ?? 'HTTP ' . $status) : 'HTTP ' . $status;
        $retryable = $status === 429 || $status >= 500;
        $retryAfter = isset($response['headers']['retry-after']) ? (int) $response['headers']['retry-after'] : null;
        throw new AiException($message, $status, $retryable, $retryAfter);
    }
}
