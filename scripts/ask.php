<?php

/**
 * Задать чату один или несколько вопросов потоковым путём, как это делает браузер.
 *
 *   php scripts/ask.php "вопрос 1" "вопрос 2"
 *
 * Пользователь — несохранённая копия админа (см. sweep260.php): у настоящего админа
 * активен загруженный файл, и вопросы ушли бы в него, а не в витрину.
 */

require __DIR__.'/../vendor/autoload.php';

use App\Models\User;
use App\Services\Agent\AgentService;
use Illuminate\Contracts\Console\Kernel;

$app = require_once __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$admin = User::query()->whereHas('roles', static fn ($q) => $q->where('name', 'admin'))->firstOrFail();
$user = $admin->replicate();
$user->id = 999999;
$user->exists = false;
$user->setRelation('roles', $admin->roles);

$agent = app(AgentService::class);

foreach (array_slice($argv, 1) as $question) {
    $text = '';
    $tools = [];
    $clarification = null;
    $started = microtime(true);

    foreach ($agent->streamQuery($question, $user) as $chunk) {
        if (preg_match('/event: token\ndata: (.*)/', $chunk, $m)) {
            $text .= (json_decode($m[1], true)['token'] ?? '');
        }

        if (preg_match('/event: replace\ndata: (.*)/', $chunk, $m)) {
            $text = json_decode($m[1], true)['replace'] ?? $text;
        }

        if (preg_match('/event: verification_failed\ndata: (.*)/', $chunk, $m)) {
            $text = 'ОТКАЗ ПРОВЕРКИ: '.(json_decode($m[1], true)['error'] ?? '');
        }

        if (preg_match('/event: done\ndata: (.*)/', $chunk, $m)) {
            $done = json_decode($m[1], true);
            $clarification = $done['clarification'] ?? null;

            foreach ($done['tool_calls'] ?? [] as $call) {
                $tools[] = $call['name'] ?? '?';
            }
        }
    }

    $text = (string) preg_replace('/\s*---\s*\*Источник данных:\*.*$/su', '', $text);

    echo '== '.$question.' ['.implode(',', array_unique($tools)).'] '.round(microtime(true) - $started, 1)."с\n";
    echo str_replace("\n", ' ', mb_substr($text, 0, 700))."\n";

    foreach ($clarification['options'] ?? [] as $option) {
        echo "   [кнопка] {$option}\n";
    }
}
