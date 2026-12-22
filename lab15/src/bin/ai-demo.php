<?php
// bin/ai-demo.php — попробовать «умные функции» из консоли, без сервера и без клиента (ГОТОВО: менять не нужно).
//
// Запуск (нужна база: php bin/reset-db.php):
//     php bin/ai-demo.php summary 2                          резюме задачи № 2
//     php bin/ai-demo.php describe "Подключить оплату"       описание по названию
//     php bin/ai-demo.php classify 3                         приоритет и теги в виде JSON
//     php bin/ai-demo.php ask "что с формой записи на вакцинацию"  вопрос по задачам (поиск + модель)
//     php bin/ai-demo.php redact                             пример маскировки секретов
// Скрипт показывает, ЧТО именно отправляется модели (инструкция и данные), и что она ответила. Какой AI используется, зависит от AI_MODE.

declare(strict_types=1);

define('BASE_PATH', dirname(__DIR__));
define('APP_PATH', BASE_PATH . '/app');
require APP_PATH . '/autoload.php';
require APP_PATH . '/helpers.php';

use App\Ai\AiException;
use App\Ai\AiFeatures;
use App\Ai\AiGuard;
use App\Ai\AiService;
use App\Models\ProjectRepository;
use App\Models\TaskRepository;

$what = $argv[1] ?? '';
$arg = $argv[2] ?? '';

if ($what === 'redact') {
    $sample = 'Пишите на anna@example.com. Заголовок: Bearer 40980f966c33d1fb53575b3737ffa16ea55f996401ec3e42eb9f065227405c0d. Ключ sk-test12345678abcd.';
    echo "было:  $sample\nстало: " . AiGuard::redact($sample) . "\n";
    exit(0);
}

$task = fn() => (new TaskRepository())->find((int) $arg) ?? exit("Задача № $arg не найдена (php bin/reset-db.php)\n");
switch ($what) {
    case 'summary':
        $t = $task();
        $prompt = AiFeatures::summaryPrompt($t, (new ProjectRepository())->find($t['project_id'])['title'] ?? '');
        break;
    case 'describe':
        $prompt = AiFeatures::describePrompt($arg !== '' ? $arg : 'Подключить оплату');
        break;
    case 'classify':
        $prompt = AiFeatures::classifyPrompt($task());
        break;
    case 'ask':
        $found = AiFeatures::retrieve($arg !== '' ? $arg : 'форма обратной связи');
        echo 'найдено задач: ' . count($found) . "\n";
        $prompt = AiFeatures::askPrompt($arg !== '' ? $arg : 'форма обратной связи', $found);
        break;
    default:
        exit("Использование: php bin/ai-demo.php summary|describe|classify|ask|redact [аргумент]\n");
}

echo "--- инструкция (system) ---\n{$prompt[0]}\n--- данные (user) ---\n{$prompt[1]}\n";
try {
    $answer = AiService::ask($what === 'ask' ? 'ask' : $what, $prompt);
} catch (AiException $e) {
    echo "--- ОШИБКА (код " . $e->getCode() . ") ---\n" . AiGuard::redact($e->getMessage()) . "\n";
    exit(1);
}
echo "--- ответ (" . $answer['adapter'] . ', ' . $answer['model'] . ($answer['cached'] ? ', из кеша' : '') . ") ---\n" . $answer['text'] . "\n";
if ($what === 'classify') {
    try {
        echo "--- после проверки ---\n" . json_encode(AiFeatures::parseClassification($answer['text']), JSON_UNESCAPED_UNICODE) . "\n";
    } catch (AiException $e) {
        echo "--- ОШИБКА проверки (код " . $e->getCode() . ") ---\n" . $e->getMessage() . "\n";
        exit(1);
    }
}
