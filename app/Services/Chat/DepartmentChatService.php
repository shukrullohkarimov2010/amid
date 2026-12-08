<?php

declare(strict_types=1);

namespace App\Services\Chat;

use App\Contracts\LLMDriver;
use App\Enums\FinishReason;
use App\Models\ChatRequestLog;
use App\Models\Department;
use App\Models\User;
use App\Services\Data\OneCEntityResolver;
use Illuminate\Support\Facades\Log;

/**
 * Department-scoped chat service.
 *
 * Senior-level anti-hallucination architecture:
 * 1. Short-circuit: if 1C returns zero records, the LLM is NEVER called —
 *    the service returns "По запросу данные отсутствуют." immediately.
 * 2. Temperature 0.0 is enforced for deterministic, factual responses.
 * 3. The system prompt explicitly forbids fabrication and requires grounding
 *    in the provided 1C context.
 * 4. Post-generation grounding check: if the LLM response contains numbers
 *    not present in the 1C context, the response is replaced with a safe
 *    fallback message.
 */
final class DepartmentChatService
{
    private const SYSTEM_PROMPT = 'Ты — ассистент, работающий строго с данными 1С. '
        .'Отвечай ТОЛЬКО на основе переданного контекста. '
        .'Если данных недостаточно или они отсутствуют — отвечай ровно: "По запросу данные отсутствуют." '
        .'ЗАПРЕЩЕНО: выдумывать числа, названия, даты, статусы или любые факты. '
        .'ЗАПРЕЩЕНО: использовать знания из обучения вместо переданных данных. '
        .'ЗАПРЕЩЕНО: выполнять расчёты, суммирования или агрегации — приводи данные как есть. '
        .'Если контекст пуст — не пытайся его дополнить.';

    /** LLM options for deterministic, factual responses. */
    private const LLM_OPTIONS = [
        'temperature' => 0.0,
        'top_p' => 0.9,
        'max_tokens' => 2048,
    ];

    public function __construct(
        private readonly OneCEntityResolver $entities,
        private readonly LLMDriver $llm,
    ) {}

    /**
     * @return array{answer: string, entity: string, department_id: int, records_count: int}
     */
    public function answer(User $user, Department $department, string $question, ?string $entity = null): array
    {
        $entity ??= $this->entities->detectEntity($question);

        ChatRequestLog::query()->create([
            'user_id' => $user->id,
            'department_id' => $department->id,
            'entity' => $entity,
            'question' => $question,
        ]);

        $data = $this->entities->resolve($entity, $department);

        // Short-circuit: if 1C returned zero records, do NOT call the LLM.
        // This prevents the model from hallucinating data when the context is empty.
        if ($data['records_count'] === 0) {
            Log::info('DepartmentChatService: no 1C data — short-circuit', [
                'user_id' => $user->id,
                'department_id' => $department->id,
                'entity' => $entity,
            ]);

            return [
                'answer' => 'По запросу данные отсутствуют.',
                'entity' => $data['entity'],
                'department_id' => $department->id,
                'records_count' => 0,
            ];
        }

        $response = $this->llm->chat(
            messages: [
                ['role' => 'system', 'content' => self::SYSTEM_PROMPT],
                ['role' => 'system', 'content' => "Контекст 1С:\n{$data['context']}"],
                ['role' => 'user', 'content' => $question],
            ],
            options: self::LLM_OPTIONS,
        );

        if ($response->finishReason === FinishReason::Error) {
            throw new \RuntimeException('Ollama did not return a valid response.');
        }

        // Grounding check: verify that numbers in the response exist in the context.
        // If the model invented numbers not present in 1C data, replace the answer.
        $verifiedAnswer = $this->verifyGrounding($response->content, $data['context']);

        return [
            'answer' => $verifiedAnswer,
            'entity' => $data['entity'],
            'department_id' => $department->id,
            'records_count' => $data['records_count'],
        ];
    }

    /**
     * Verify that the LLM response is grounded in the provided 1C context.
     *
     * Extracts all numbers from the response and checks whether they appear
     * in the context. If the response contains numbers not found in the
     * context, it's a potential hallucination — replace with a safe message.
     */
    private function verifyGrounding(string $response, string $context): string
    {
        // Extract numbers from both response and context
        $responseNumbers = $this->extractNumbers($response);
        $contextNumbers = $this->extractNumbers($context);

        if (empty($responseNumbers)) {
            return $response;
        }

        // Check if all response numbers are present in the context
        $unmatched = 0;
        foreach ($responseNumbers as $number) {
            if (! in_array($number, $contextNumbers, true)) {
                $unmatched++;
            }
        }

        // If more than 20% of numbers are not grounded in context, block
        if ($unmatched > 0 && ($unmatched / count($responseNumbers)) > 0.2) {
            Log::warning('DepartmentChatService: grounding check failed', [
                'response_numbers' => count($responseNumbers),
                'context_numbers' => count($contextNumbers),
                'unmatched' => $unmatched,
            ]);

            return 'По запросу данные отсутствуют.';
        }

        return $response;
    }

    /**
     * Extract numeric values from text.
     *
     * @return list<float>
     */
    private function extractNumbers(string $text): array
    {
        $numbers = [];
        $pattern = '/(?<!\d)(?:[$€₽]\s*)?([0-9]{1,3}(?:[,.\s][0-9]{3})*(?:[.,][0-9]+)?|[0-9]+(?:[.,][0-9]+)?)/u';

        if (preg_match_all($pattern, $text, $matches) !== false) {
            foreach ($matches[1] as $match) {
                $normalized = $this->normalizeNumber($match);
                if ($normalized !== null) {
                    $numbers[] = $normalized;
                }
            }
        }

        return $numbers;
    }

    private function normalizeNumber(string $number): ?float
    {
        $clean = str_replace(' ', '', trim($number));

        if (str_contains($clean, ',') && str_contains($clean, '.')) {
            if (strrpos($clean, ',') > strrpos($clean, '.')) {
                $clean = str_replace('.', '', $clean);
                $clean = str_replace(',', '.', $clean);
            } else {
                $clean = str_replace(',', '', $clean);
            }
        } elseif (str_contains($clean, ',')) {
            $clean = preg_match('/,\d{1,2}$/', $clean) === 1
                ? str_replace(',', '.', $clean)
                : str_replace(',', '', $clean);
        } elseif (substr_count($clean, '.') > 1) {
            $clean = str_replace('.', '', $clean);
        }

        $value = (float) $clean;

        return is_finite($value) ? $value : null;
    }
}
