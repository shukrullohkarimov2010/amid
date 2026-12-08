<?php

declare(strict_types=1);

namespace App\Services\Verification;

use App\DTO\ToolCall;
use Illuminate\Support\Facades\Log;

/**
 * Валидатор ответов LLM.
 *
 * Проверяет, что ответ содержит ключевые данные из tool result:
 * - Названия товаров (product_name, name)
 * - SKU (sku, артикул)
 * - Числовые значения (через NumericComparator)
 *
 * Возвращает confidence score и список нарушений.
 *
 * ТЗ v2.1 — Section 7.1: Data Verification Layer (требования A7-A8).
 * Дополняет DataVerificationLayer проверкой текстовых данных,
 * которые LLM может исказить или опустить.
 */
final class ResponseValidator
{
    private readonly NumericProvenanceChecker $provenance;

    public function __construct(
        private readonly AnswerExtractor $extractor,
        private readonly NumericComparator $comparator,
        ?NumericProvenanceChecker $provenance = null,
    ) {
        // Аргумент необязателен, чтобы не ломать существующие места сборки
        // валидатора вручную (AgentService, AIServiceProvider, тесты).
        $this->provenance = $provenance ?? new NumericProvenanceChecker($extractor);
    }

    /**
     * Валидировать ответ LLM против результатов tool calls.
     *
     * @param  array<int, ToolCall>  $toolCalls
     * @return array{valid: bool, confidence: float, violations: array<int, string>, unsourced_numbers: array<int, string>}
     */
    public function validate(string $response, array $toolCalls, string $userQuery = ''): array
    {
        $violations = [];
        $checked = 0;
        $passed = 0;

        foreach ($toolCalls as $toolCall) {
            $result = $toolCall->result;
            if (! is_array($result)) {
                continue;
            }

            $data = $result['data'] ?? $result;

            // 1. Проверка названий товаров.
            //    LLM может сократить название (например, "Шампунь" вместо
            //    "Шампунь Head & Shoulders 400 мл"), поэтому проверяем, что
            //    ответ содержит хотя бы одно значимое слово из названия.
            $productNames = $this->extractProductNames($data);
            foreach ($productNames as $name) {
                $checked++;
                if ($name !== null && $name !== '' && ! $this->containsPartialName($response, $name)) {
                    $violations[] = "Response missing product name: {$name}";
                } else {
                    $passed++;
                }
            }

            // 2. Проверка SKU
            $skus = $this->extractSkus($data);
            foreach ($skus as $sku) {
                $checked++;
                if ($sku !== null && $sku !== '' && ! str_contains($response, $sku)) {
                    $violations[] = "Response missing SKU: {$sku}";
                } else {
                    $passed++;
                }
            }

            // 3. Числовая проверка ключевых показателей.
            //    Проверяем только верхнеуровневые агрегаты (total_quantity,
            //    total_available, revenue, margin и т.д.), а НЕ каждое число
            //    из вложенных структур (например, quantity по каждому складу).
            //    LLM может не перечислить все склады в ответе — это нормально.
            $expectedNumbers = $this->extractKeyNumbers($data);
            $actualNumbers = $this->extractor->extractNumbers($response);

            if (! empty($expectedNumbers)) {
                $checked++;
                $comparison = $this->comparator->compare($expectedNumbers, $actualNumbers);
                if ($comparison->matches) {
                    $passed++;
                } else {
                    $violations[] = "Numeric mismatch: {$comparison->reason}";
                }
            }
        }

        // 4. Проверка происхождения чисел.
        //    Предыдущие проверки ищут потерянные данные; эта — появившиеся
        //    из ниоткуда. Для аналитического агента второе опаснее: ответ
        //    с выдуманной суммой выглядит убедительнее, чем неполный,
        //    и пользователь принимает его без сомнений.
        $unsourced = $this->provenance->findUnsourced($response, $toolCalls, $userQuery);

        if ($toolCalls !== []) {
            $checked++;

            if ($unsourced === []) {
                $passed++;
            } else {
                $violations[] = 'Числа отсутствуют в данных инструментов: '.implode(', ', $unsourced);

                Log::warning('Response contains unsourced numbers', [
                    'numbers' => $unsourced,
                    'tools' => array_map(static fn (ToolCall $call): string => $call->name, $toolCalls),
                ]);
            }
        }

        $confidence = $checked > 0 ? $passed / $checked : 1.0;

        // Observability
        Log::debug('Response validation completed', [
            'checked' => $checked,
            'passed' => $passed,
            'confidence' => round($confidence, 4),
            'violations' => count($violations),
            'unsourced_numbers' => count($unsourced),
        ]);

        return [
            'valid' => $violations === [],
            'confidence' => $confidence,
            'violations' => $violations,
            'unsourced_numbers' => $unsourced,
        ];
    }

    /**
     * Извлечь ключевые числовые показатели из данных tool result.
     *
     * Извлекает только верхнеуровневые агрегаты (total_quantity,
     * total_available, revenue, margin, average_check и т.д.),
     * а НЕ числа из вложенных массивов (например, quantity по складам).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, float>
     */
    private function extractKeyNumbers(array $data): array
    {
        $keyKeys = [
            'total_quantity', 'total_available', 'total_revenue', 'total_cost',
            'total_margin', 'margin_percent', 'average_check', 'total_orders',
            'revenue', 'margin', 'total', 'quantity',
        ];

        $numbers = [];
        foreach ($keyKeys as $key) {
            if (isset($data[$key]) && (is_int($data[$key]) || is_float($data[$key]))) {
                $numbers[(string) $data[$key]] = (float) $data[$key];
            }
        }

        return $numbers;
    }

    /**
     * Проверить, что ответ содержит хотя бы одно значимое слово из названия.
     *
     * LLM может сократить название товара, поэтому достаточно, чтобы
     * ответ содержал одно из ключевых слов (длиной >= 3 символа).
     */
    private function containsPartialName(string $response, string $name): bool
    {
        // Точное совпадение — всегда проходит
        if (str_contains($response, $name)) {
            return true;
        }

        // Разбиваем название на слова и проверяем, что хотя бы одно
        // значимое слово (>= 3 символа) присутствует в ответе
        $words = preg_split('/\s+/u', $name);
        foreach ($words as $word) {
            $clean = trim($word, " \t\n\r\0\x0B.,;:!?()[]{}'\"");
            if (mb_strlen($clean) >= 3 && str_contains($response, $clean)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<int, string|null>
     */
    private function extractProductNames(array $data): array
    {
        $names = [];
        $this->collectValues($data, ['product_name', 'name'], $names);

        return $names;
    }

    /**
     * @return array<int, string|null>
     */
    private function extractSkus(array $data): array
    {
        $skus = [];
        $this->collectValues($data, ['sku', 'артикул'], $skus);

        return $skus;
    }

    /**
     * Рекурсивно собрать значения по ключам.
     *
     * @param  array<string, mixed>  $data
     * @param  array<int, string>  $keys
     * @param  array<int, string|null>  $result
     */
    private function collectValues(array $data, array $keys, array &$result): void
    {
        foreach ($data as $key => $value) {
            if (in_array($key, $keys, true) && (is_string($value) || is_numeric($value))) {
                $result[] = (string) $value;
            } elseif (is_array($value)) {
                $this->collectValues($value, $keys, $result);
            }
        }
    }
}
