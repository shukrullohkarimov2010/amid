<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Contracts\LLMDriver;
use App\DTO\ToolCallDefinition;
use App\Enums\FinishReason;
use Illuminate\Console\Command;

/**
 * Проверка языковой модели после настройки .env.
 *
 * Прогоняет то, на чём держится чат, а не «привет»: простой ответ, полный круг
 * с вызовом инструмента (запрос → вызов → результат → ответ) и потоковый режим.
 * Круг с инструментом — самое хрупкое место при смене модели: именно его
 * формат (роли, идентификаторы вызовов, результаты) различается у провайдеров.
 *
 * Данные магазина не используются: модели уходит выдуманное число, которого нет
 * нигде, кроме результата инструмента, — так видно, что ответ взят из результата.
 */
final class CheckLlmCommand extends Command
{
    protected $signature = 'llm:check';

    protected $description = 'Проверить языковую модель: ответ, вызов инструмента и поток (после настройки LLM_DRIVER и ключа)';

    private const SECRET_NUMBER = '73914';

    public function handle(LLMDriver $llm): int
    {
        $driver = (string) config('services.llm.driver', 'ollama');
        $model = match ($driver) {
            'anthropic' => config('services.anthropic.model'),
            'openai' => config('services.openai.model'),
            default => config('services.ollama.model'),
        };

        $this->line("Драйвер: {$driver}, модель: {$model}");

        $keyNames = ['anthropic' => 'ANTHROPIC_API_KEY', 'openai' => 'OPENAI_API_KEY'];

        if (isset($keyNames[$driver]) && (string) config("services.{$driver}.api_key") === '') {
            $this->error($keyNames[$driver].' не задан в .env.');

            return self::FAILURE;
        }

        $results = [];

        $results[] = $this->step('Простой ответ', function () use ($llm): bool {
            $response = $llm->chat([['role' => 'user', 'content' => 'Ответь одним словом: готов?']]);
            $this->line('   ответ: '.trim($response->content));

            return $response->finishReason !== FinishReason::Error && trim($response->content) !== '';
        });

        $results[] = $this->step('Вызов инструмента и ответ по его результату', fn (): bool => $this->toolRoundTrip($llm));

        $results[] = $this->step('Потоковый режим', function () use ($llm): bool {
            $text = '';

            foreach ($llm->stream([['role' => 'user', 'content' => 'Напиши слово «поток».']]) as $chunk) {
                $text .= $chunk;
            }

            $this->line('   получено: '.trim($text));

            return trim($text) !== '';
        });

        $failed = in_array(false, $results, true);

        $this->newLine();
        $this->line($failed
            ? '<fg=red>Проверка не пройдена.</> Подробности — storage/logs/laravel-*.log (строки «Anthropic: …»).'
            : '<fg=green>Всё в порядке.</> Расход токенов записан в журнал строками «Anthropic: расход токенов» или «OpenAI: расход токенов».');

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Модель получает вопрос, вызывает инструмент, получает число и называет его в ответе.
     */
    private function toolRoundTrip(LLMDriver $llm): bool
    {
        $tools = [new ToolCallDefinition(
            name: 'get_secret_number',
            description: 'Возвращает контрольное число. Вызови, чтобы узнать его.',
            inputSchema: ['type' => 'object', 'properties' => [], 'required' => []],
        )];

        $messages = [
            ['role' => 'system', 'content' => 'Отвечай по-русски, числа бери только из результатов инструментов.'],
            ['role' => 'user', 'content' => 'Какое контрольное число? Узнай его инструментом.'],
        ];

        $first = $llm->chat($messages, $tools);

        if ($first->toolCalls === []) {
            $this->line('   модель не вызвала инструмент: '.mb_substr(trim($first->content), 0, 120));

            return false;
        }

        $call = $first->toolCalls[0];
        $this->line("   вызов: {$call->name}");

        $messages[] = [
            'role' => 'assistant',
            'content' => $first->content,
            'tool_calls' => [[
                'id' => $call->id,
                'type' => 'function',
                'function' => ['name' => $call->name, 'arguments' => (object) $call->arguments],
            ]],
        ];
        $messages[] = [
            'role' => 'tool',
            'content' => json_encode(['success' => true, 'data' => ['number' => (int) self::SECRET_NUMBER]]),
            'tool_call_id' => $call->id,
        ];

        $second = $llm->chat($messages, $tools);
        $this->line('   ответ: '.mb_substr(trim($second->content), 0, 160));

        return str_contains(preg_replace('/\D/', '', $second->content) ?? '', self::SECRET_NUMBER);
    }

    private function step(string $title, callable $check): bool
    {
        try {
            $ok = (bool) $check();
        } catch (\Throwable $e) {
            $this->line('   исключение: '.$e->getMessage());
            $ok = false;
        }

        $this->line(($ok ? '<fg=green>✓</>' : '<fg=red>✗</>')." {$title}");

        return $ok;
    }
}
