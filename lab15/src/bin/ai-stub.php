<?php
// bin/ai-stub.php — учебная заглушка AI-сервиса (ГОТОВО: менять не нужно).
//
// Притворяется настоящими API, чтобы проверить адаптеры и обработку ошибок без ключа, без сети и без денег:
//   POST /v1/messages           как Claude API (нужен заголовок x-api-key: test-key)
//   POST /v1/chat/completions   как OpenAI-совместимый API (нужен заголовок Authorization: Bearer test-key)
// Запуск:  php -S localhost:8099 bin/ai-stub.php
// Подключить приложение к заглушке:
//   AI_MODE=anthropic ANTHROPIC_URL=http://localhost:8099 ANTHROPIC_API_KEY=test-key php -S localhost:8000 -t public
//   AI_MODE=openai OPENAI_BASE_URL=http://localhost:8099/v1 OPENAI_API_KEY=test-key php -S localhost:8000 -t public
// Поведение задаётся меткой в тексте запроса (метки можно вписать в название задачи):
//   [[stub:429=2]]  первые 2 запроса с такой меткой получают 429 (слишком много запросов), третий проходит;
//   [[stub:fail=2]] первые 2 запроса получают 500 (сбой сервиса), третий проходит;
//                   счётчик общий для всех запросов с одинаковой меткой; чтобы начать счёт заново, добавьте имя: [[stub:fail=2:моя-проверка]];
//   [[stub:500]]    всегда 500;       [[stub:400]]  всегда 400 (плохой запрос);
//   [[stub:garbage]] ответ 200, но тело не JSON;     [[stub:slow]]  ответ через 4 секунды (проверка таймаута).
// Служебные адреса: GET /__calls (сколько запросов получено), POST /__reset (сбросить счётчики).

declare(strict_types=1);

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$dir = sys_get_temp_dir() . '/ai-stub-' . ($_SERVER['SERVER_PORT'] ?? '0');
@mkdir($dir);

function out(int $status, array|string $body, array $headers = []): never
{
    http_response_code($status);
    foreach ($headers as $h) {
        header($h);
    }
    if (is_array($body)) {
        header('Content-Type: application/json');
        $body = json_encode($body, JSON_UNESCAPED_UNICODE);
    }
    echo $body;
    exit;
}

// Счётчик (в файле: каждый запрос к встроенному серверу PHP — отдельный процесс)
function counter(string $name, int $add = 0): int
{
    global $dir;
    $file = $dir . '/' . md5($name);
    $n = (int) @file_get_contents($file) + $add;
    if ($add !== 0) {
        file_put_contents($file, (string) $n, LOCK_EX);
    }
    return $n;
}

if ($path === '/__calls') {
    out(200, ['calls' => counter('calls')]);
}
if ($path === '/__reset') {
    foreach (glob($dir . '/*') ?: [] as $f) {
        unlink($f);
    }
    out(200, ['ok' => true]);
}

$anthropic = $path === '/v1/messages';
$openai = $path === '/v1/chat/completions';
if (!($anthropic || $openai) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
    out(404, ['error' => ['message' => 'Неизвестный адрес заглушки: ' . $path]]);
}
counter('calls', 1);

$request = json_decode((string) file_get_contents('php://input'), true) ?: [];
$key = $anthropic ? ($_SERVER['HTTP_X_API_KEY'] ?? '') : preg_replace('/^Bearer\s+/i', '', $_SERVER['HTTP_AUTHORIZATION'] ?? '');
if ($key !== 'test-key') {
    // Настоящие сервисы в тексте ошибки иногда повторяют присланный ключ: поэтому ошибки перед записью в журнал маскируются (AiGuard::redact).
    $message = 'Incorrect API key provided: ' . $key;
    out(401, $anthropic ? ['type' => 'error', 'error' => ['type' => 'authentication_error', 'message' => $message]]
                        : ['error' => ['message' => $message, 'type' => 'invalid_request_error']]);
}

// Весь текст запроса одной строкой: ищем в нём метки
$text = ($request['system'] ?? '') . ' ';
foreach ($request['messages'] ?? [] as $m) {
    $text .= (is_string($m['content'] ?? null) ? $m['content'] : '') . ' ';
}
$error = static fn(int $status, string $type, string $message, array $headers = []) => out($status,
    $anthropic ? ['type' => 'error', 'error' => ['type' => $type, 'message' => $message]] : ['error' => ['message' => $message, 'type' => $type]], $headers);

if (preg_match('/\[\[stub:(429|fail)=(\d+)(?::[\w-]+)?\]\]/', $text, $m)) {
    if (counter('flaky:' . $m[0], 1) <= (int) $m[2]) {
        $m[1] === '429' ? $error(429, 'rate_limit_error', 'Too many requests', ['Retry-After: 0']) : $error(500, 'api_error', 'Internal error');
    }
}
if (str_contains($text, '[[stub:500]]')) {
    $error(500, 'api_error', 'Internal error');
}
if (str_contains($text, '[[stub:400]]')) {
    $error(400, 'invalid_request_error', 'messages: плохой запрос');
}
if (str_contains($text, '[[stub:garbage]]')) {
    out(200, 'это вообще не JSON', ['Content-Type: text/plain']);
}
if (str_contains($text, '[[stub:slow]]')) {
    sleep(4);
}

$user = '';
foreach ($request['messages'] ?? [] as $m) {
    if (($m['role'] ?? '') === 'user') {
        $user = (string) $m['content'];
    }
}
$answer = 'Ответ заглушки: ' . mb_substr(trim(preg_replace('/\s+/u', ' ', preg_replace('/\[\[stub:[^\]]*\]\]/', '', $user))), 0, 60);
$in = intdiv(strlen($text), 4);
$outTokens = intdiv(strlen($answer), 4);
if ($anthropic) {
    out(200, ['id' => 'msg_stub', 'type' => 'message', 'role' => 'assistant', 'model' => $request['model'] ?? 'stub',
              'content' => [['type' => 'text', 'text' => $answer]], 'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => $in, 'output_tokens' => $outTokens]]);
}
out(200, ['id' => 'chatcmpl-stub', 'object' => 'chat.completion', 'model' => $request['model'] ?? 'stub',
          'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => $answer], 'finish_reason' => 'stop']],
          'usage' => ['prompt_tokens' => $in, 'completion_tokens' => $outTokens, 'total_tokens' => $in + $outTokens]]);
