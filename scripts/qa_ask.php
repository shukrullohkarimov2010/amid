<?php

/**
 * QA: задать вопрос чату потоковым путём и записать полный протокол.
 *
 *   . scripts/qa_env.sh && php scripts/qa_ask.php [--user=qa-admin@example.test] [--out=файл.jsonl] "вопрос" ...
 *
 * Печатает вопрос, вызванные инструменты с аргументами, ответ и время. Протокол
 * (JSON-строка на вопрос) дописывается в --out. Без --chain каждый вопрос независим; с --chain
 * предыдущие вопросы и ответы передаются как история диалога.
 * Работает только на QA-схеме.
 */

require __DIR__.'/../vendor/autoload.php';

use App\Models\User;
use App\Services\Agent\AgentService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

$app = require_once __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (DB::connection()->getDatabaseName() !== 'amid_ai_qa') {
    fwrite(STDERR, "Отказ: только на amid_ai_qa (. scripts/qa_env.sh).\n");
    exit(1);
}

$email = 'qa-admin@example.test';
$out = null;
$chain = false;
$periodOverride = null;
$history = [];
$questions = [];

foreach (array_slice($argv, 1) as $argument) {
    if (str_starts_with($argument, '--user=')) {
        $email = substr($argument, 7);
    } elseif ($argument === '--chain') {
        $chain = true;
    } elseif (str_starts_with($argument, '--out=')) {
        $out = substr($argument, 6);
    } elseif (str_starts_with($argument, '--period=')) {
        // --period=2026-11-05..2026-11-12: точный период, как выбранный на панели виджетов.
        [$periodStart, $periodEnd] = array_pad(explode('..', substr($argument, 9), 2), 2, '');
        $periodOverride = ['start' => $periodStart, 'end' => $periodEnd];
    } else {
        $questions[] = $argument;
    }
}

$llmCalls = 0;
Event::listen(ResponseReceived::class, static function ($event) use (&$llmCalls): void {
    if (str_contains((string) $event->request->url(), 'openai.com')) {
        $llmCalls++;
    }
});

$user = User::query()->where('email', $email)->firstOrFail();
$agent = app(AgentService::class);

foreach ($questions as $question) {
    $text = '';
    $tools = [];
    $done = [];
    $error = null;
    $started = microtime(true);
    $callsBefore = $llmCalls;

    try {
        foreach ($agent->streamQuery($question, $user, ($chain ? ['history' => $history] : []) + ($periodOverride !== null ? ['period_override' => $periodOverride] : [])) as $chunk) {
            if (preg_match('/event: token\r?\ndata: (.*)/', $chunk, $m)) {
                $text .= (json_decode($m[1], true)['token'] ?? '');
            }

            if (preg_match('/event: replace\r?\ndata: (.*)/', $chunk, $m)) {
                $text = json_decode($m[1], true)['replace'] ?? $text;
            }

            if (preg_match('/event: (error|verification_failed)\r?\ndata: (.*)/', $chunk, $m)) {
                $error = $m[1].': '.(json_decode($m[2], true)['error'] ?? $m[2]);
            }

            if (preg_match('/event: done\r?\ndata: (.*)/', $chunk, $m)) {
                $done = json_decode($m[1], true) ?? [];

                foreach ($done['tool_calls'] ?? [] as $call) {
                    $tools[] = ['name' => $call['name'] ?? '?', 'arguments' => $call['arguments'] ?? [], 'success' => $call['result']['success'] ?? null, 'result' => mb_substr(json_encode($call['result'] ?? null, JSON_UNESCAPED_UNICODE), 0, 1500)];
                }
            }
        }
    } catch (Throwable $e) {
        $error = get_class($e).': '.$e->getMessage();
    }

    if ($chain) {
        $history[] = ['role' => 'user', 'content' => $question];
        $history[] = ['role' => 'assistant', 'content' => $text];
    }

    $record = [
        'question' => $question,
        'user' => $email,
        'seconds' => round(microtime(true) - $started, 1),
        'llm_calls' => $llmCalls - $callsBefore,
        'tools' => $tools,
        'answer' => $text,
        'error' => $error,
        'clarification' => $done['clarification'] ?? null,
        'widgets_currency' => array_map(static fn ($w) => ['type' => $w['type'] ?? null, 'currency' => $w['currency'] ?? '(нет ключа)', 'unit' => $w['unit'] ?? null], $done['widgets'] ?? []),
        'widgets_period' => ['count' => count($done['widgets'] ?? []), 'periods' => array_values(array_unique(array_map(static fn ($w) => json_encode($w['period'] ?? null, JSON_UNESCAPED_UNICODE), $done['widgets'] ?? [])))],
    ];

    echo '== '.$question.' ['.implode(',', array_map(static fn ($t) => $t['name'], $tools)).'] '.$record['seconds'].'с, LLM-вызовов: '.$record['llm_calls']."\n";
    echo $text !== '' ? $text : '(пусто)', "\n";

    if ($error !== null) {
        echo "ERROR: {$error}\n";
    }

    if ($out !== null) {
        file_put_contents($out, json_encode($record, JSON_UNESCAPED_UNICODE)."\n", FILE_APPEND);
    }
}
