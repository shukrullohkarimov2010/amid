<?php

declare(strict_types=1);

namespace App\Services\Evaluation;

use App\Models\User;
use Illuminate\Support\Facades\Cache;

/**
 * Прогон набора сценариев: каждый шаг цепочки идёт в приложение с историей предыдущих шагов, затем судья.
 */
final class EvalRunner
{
    private ?string $lastRole = null;

    public function __construct(
        private readonly TurnRunner $turns,
        private readonly Judge $judge,
        private readonly UserDirectory $users,
    ) {}

    /**
     * @param  list<Scenario>  $scenarios
     * @param  callable(int, int, array<string, mixed>): void|null  $progress
     * @return list<array<string, mixed>>
     */
    public function run(array $scenarios, string $level, ?callable $progress = null): array
    {
        $results = [];
        $total = count($scenarios);

        foreach (array_values($scenarios) as $index => $scenario) {
            $user = $this->users->userFor($scenario->role) ?? $this->users->userFor('admin');

            if (! $user instanceof User) {
                $results[] = $this->skipped($scenario, 'нет QA-пользователя для роли '.$scenario->role);

                continue;
            }

            $result = $this->runScenario($scenario, $user, $level);
            $results[] = $result;

            if ($progress !== null) {
                $progress($index + 1, $total, $result);
            }
        }

        return $results;
    }

    /**
     * @return array<string, mixed>
     */
    public function runScenario(Scenario $scenario, User $user, string $level): array
    {
        // Кэш приложения не должен переносить ответ одной роли другой: при смене роли — чистый старт (кэш в памяти процесса).
        if ($this->lastRole !== $scenario->role) {
            Cache::flush();
            $this->lastRole = $scenario->role;
        }

        $history = [];
        $ranking = null;
        $frame = null;
        $turnResults = [];
        $worst = 'pass';

        foreach ($scenario->turns as $position => $turn) {
            $question = (string) $turn['question'];
            $expect = (array) $turn['expect'];

            // Кадр прошлой реплики переносится так же, как это делает контроллер чата (`chat.dialogue_state`): без него
            // замер продолжений не проходит через состояние диалога вообще.
            $observation = $this->turns->run($question, $user, $history, ['previous_ranking' => $ranking] + ($frame === null ? [] : ['frame' => $frame]));
            $ranking = $observation['ranking'];
            $frame = $observation['frame'] ?? $frame;
            $judged = $this->judge->judge($expect, $observation, $level, $question);

            $turnResults[] = [
                'position' => $position,
                'question' => $question,
                'verdict' => $judged['verdict'],
                'observed' => $judged['observed'],
                'expected_kind' => $expect['kind'],
                'expected_behavior' => $expect['behavior'],
                'expected_items' => array_slice((array) $expect['items'], 0, 12),
                'expected_items_total' => count((array) $expect['items']),
                'notes' => $expect['notes'],
                'reasons' => $judged['reasons'],
                'checks' => $judged['checks'],
                'false_no_data' => $judged['false_no_data'],
                'unneeded_clarification' => $judged['unneeded_clarification'],
                'rights_leak' => $judged['rights_leak'],
                'substitution' => $judged['substitution'],
                'tech_error' => $judged['tech_error'],
                'unsupported_numbers' => $judged['unsupported_numbers'],
                'seconds' => $observation['seconds'],
                'llm_calls' => $observation['llm_calls'],
                'llm_refused' => $observation['llm_refused'],
                'tokens_in' => $observation['tokens_in'],
                'tokens_out' => $observation['tokens_out'],
                'tools' => array_map(static fn (array $t): array => ['name' => $t['name'], 'arguments' => $t['arguments'], 'success' => $t['success'], 'code' => $t['code']], $observation['tools']),
                'widget_types' => array_values(array_map(static fn (array $w): string => (string) ($w['type'] ?? '?'), $observation['widgets'])),
                'sql_excerpt' => array_map(static fn (string $s): string => mb_substr(preg_replace('/\s+/u', ' ', $s) ?? '', 0, 400), array_slice($observation['sql'], 0, 3)),
                'answer_excerpt' => mb_substr($observation['text'], 0, 700),
                'error' => $observation['error'],
                'source' => $observation['source'],
            ];

            $worst = $this->worse($worst, $judged['verdict']);
            $history[] = ['role' => 'user', 'content' => $question];
            $history[] = ['role' => 'assistant', 'content' => $observation['text']];
        }

        return [
            'id' => $scenario->id,
            'class' => $scenario->class,
            'template' => $scenario->template,
            'language' => $scenario->language,
            'role' => $scenario->role,
            'verdict' => $worst,
            'turns' => $turnResults,
        ];
    }

    private function worse(string $a, string $b): string
    {
        $order = ['pass' => 0, 'partial' => 1, 'fail' => 2];

        return ($order[$b] ?? 2) > ($order[$a] ?? 2) ? $b : $a;
    }

    /**
     * @return array<string, mixed>
     */
    private function skipped(Scenario $scenario, string $reason): array
    {
        return ['id' => $scenario->id, 'class' => $scenario->class, 'template' => $scenario->template, 'language' => $scenario->language, 'role' => $scenario->role, 'verdict' => 'skipped', 'reason' => $reason, 'turns' => []];
    }
}
