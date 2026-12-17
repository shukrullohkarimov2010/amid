<?php

declare(strict_types=1);

namespace App\Services\Evaluation;

use App\Models\User;
use App\Services\Agent\AgentService;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Throwable;

/**
 * Прогон одного вопроса через приложение потоковым путём — тем, которым ходит браузер.
 *
 * Записывает всё, что нужно судье: текст ответа (события token и replace), вызванные инструменты с аргументами
 * и результатами, виджеты, уточнение, выполненные запросы к витрине (перехват исходящих запросов, по ним
 * проверяются источник, период и отборы), время, число вызовов модели и расход токенов.
 */
final class TurnRunner
{
    /** @var list<string> */
    private array $sql = [];

    private int $tokensIn = 0;

    private int $tokensOut = 0;

    private bool $listening = false;

    public function __construct(
        private readonly AgentService $agent,
        private readonly NoLlmDriver|CountingLlmDriver $driver,
    ) {}

    /**
     * @param  list<array{role: string, content: string}>  $history
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function run(string $question, User $user, array $history = [], array $options = []): array
    {
        $this->listen();
        $this->sql = [];
        $this->tokensIn = 0;
        $this->tokensOut = 0;

        $callsBefore = $this->driver instanceof CountingLlmDriver ? $this->driver->totalCalls() : 0;

        if ($this->driver instanceof NoLlmDriver) {
            $this->driver->resetCounter();
        }

        $parser = new SseParser;
        $error = null;
        $started = microtime(true);

        try {
            $options = $history === [] ? $options : ['history' => $history] + $options;

            foreach ($this->agent->streamQuery($question, $user, $options) as $chunk) {
                $parser->feed((string) $chunk);
            }

            $parser->finish();
        } catch (Throwable $e) {
            $error = get_class($e).': '.mb_substr($e->getMessage(), 0, 300);
        }

        $seconds = round(microtime(true) - $started, 2);
        $done = $parser->done() ?? [];
        $tools = [];

        foreach ((array) ($done['tool_calls'] ?? []) as $call) {
            $result = $call['result'] ?? null;
            $tools[] = [
                'name' => (string) ($call['name'] ?? '?'),
                'arguments' => (array) ($call['arguments'] ?? []),
                'success' => is_array($result) ? ($result['success'] ?? null) : null,
                'code' => is_array($result) ? ($result['code'] ?? null) : null,
                'result' => $result,
            ];
        }

        $errors = $parser->errors();

        return [
            'question' => $question,
            'text' => $parser->text(),
            'events' => $parser->eventCounts(),
            'source' => $done['source'] ?? null,
            'ranking' => $done['ranking'] ?? null,
            'frame' => is_array($done['frame'] ?? null) ? $done['frame'] : null,
            'clarification' => $done['clarification'] ?? null,
            'tools' => $tools,
            'widgets' => (array) ($done['widgets'] ?? []),
            'chart' => $done['chart'] ?? null,
            'suggestions' => (array) ($done['suggestions'] ?? []),
            'sql' => $this->sql,
            'seconds' => $seconds,
            'llm_calls' => $this->driver instanceof CountingLlmDriver ? $this->driver->totalCalls() - $callsBefore : 0,
            'llm_refused' => $this->driver instanceof NoLlmDriver ? $this->driver->refusedCalls() : 0,
            'tokens_in' => $this->tokensIn,
            'tokens_out' => $this->tokensOut,
            'error' => $error ?? ($errors === [] ? null : implode('; ', $errors)),
            'has_done' => $parser->done() !== null,
        ];
    }

    /**
     * Перехват запросов к витрине и расхода токенов — один раз на процесс.
     */
    private function listen(): void
    {
        if ($this->listening) {
            return;
        }

        $this->listening = true;
        $host = (string) config('services.clickhouse.host', 'localhost');
        $port = (string) config('services.clickhouse.port', 8123);

        Event::listen(RequestSending::class, function (RequestSending $event) use ($host, $port): void {
            $url = (string) $event->request->url();

            if (! str_contains($url, $host.':'.$port)) {
                return;
            }

            $body = trim($event->request->body());

            if ($body !== '' && preg_match('/^select\\s+1\\s+as\\s+test\\b/i', $body) !== 1 && ! str_contains(strtolower($body), 'system.')) {
                $this->sql[] = $body;
            }
        });

        Event::listen(MessageLogged::class, function (MessageLogged $event): void {
            if ($event->message === 'OpenAI: расход токенов') {
                $this->tokensIn += (int) ($event->context['input'] ?? 0);
                $this->tokensOut += (int) ($event->context['output'] ?? 0);
            }
        });
    }
}
