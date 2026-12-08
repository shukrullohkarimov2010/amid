<?php

declare(strict_types=1);

namespace App\Services\Agent;

/**
 * Классификатор намерений пользователя.
 *
 * Вместо простого str_contains использует взвешенные паттерны
 * и возвращает confidence score (0.0-1.0) для graceful degradation.
 *
 * ТЗ v2.1 — Section 7.2: Control plane / data plane separation.
 * Классификация намерения выполняется ВНЕ LLM (control plane),
 * чтобы гарантировать выбор правильного инструмента для data query.
 */
final class IntentClassifier
{
    public const INTENT_SALES = 'sales_analytics';

    public const INTENT_INVENTORY = 'inventory';

    public const INTENT_NOMENCLATURE = 'nomenclature';

    public const INTENT_GENERAL = 'general';

    /** @var array<string, array{patterns: array<int, string>, weight: float}> */
    private const INTENT_PATTERNS = [
        self::INTENT_SALES => [
            'patterns' => [
                '/продаж/u', '/выручк/u', '/марж/u', '/топ/u',
                '/лучше продается/u', '/рейтинг/u', '/популярн/u',
                '/средний чек/u', '/прибыл/u', '/доход/u',
            ],
            'weight' => 1.0,
        ],
        self::INTENT_INVENTORY => [
            'patterns' => [
                '/остат/u', '/склад/u', '/наличие/u', '/доступно/u',
                '/сколько на складе/u', '/кол-во/u', '/количество/u',
                // «Сколько позиций в Казани и сколько закончилось» уходило
                // в general с нулевой уверенностью: подсказка по выбору
                // инструмента получалась общей, и модель, взяв остатки
                // первым вызовом, дальше уходила искать посторонний товар.
                '/позици/u', '/закончил/u', '/ассортимент магазин/u',
            ],
            'weight' => 1.0,
        ],
        self::INTENT_NOMENCLATURE => [
            'patterns' => [
                '/артикул/u', '/номенклатур/u', '/товар/u', '/цена/u',
                '/категори/u', '/название/u',
            ],
            'weight' => 0.8,
        ],
    ];

    /**
     * Классифицировать намерение пользователя.
     *
     * @return array{intent: string, confidence: float}
     */
    public function classify(string $query): array
    {
        $normalized = mb_strtolower($query);
        $scores = [];

        foreach (self::INTENT_PATTERNS as $intent => $config) {
            $score = 0.0;
            foreach ($config['patterns'] as $pattern) {
                if (preg_match($pattern, $normalized) === 1) {
                    $score += $config['weight'];
                }
            }
            $scores[$intent] = $score;
        }

        // Найти намерение с максимальным score
        arsort($scores);
        $topIntent = array_key_first($scores);
        $topScore = $scores[$topIntent] ?? 0.0;

        // Confidence: нормализуем score в диапазон 0.0-1.0
        // 1 совпадение = 0.7, 2+ = 1.0
        $confidence = min(1.0, $topScore * 0.7);

        // Graceful degradation: если confidence < 0.5, считаем general
        if ($confidence < 0.5) {
            return ['intent' => self::INTENT_GENERAL, 'confidence' => $confidence];
        }

        return ['intent' => $topIntent, 'confidence' => $confidence];
    }
}
