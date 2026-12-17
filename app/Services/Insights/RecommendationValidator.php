<?php

declare(strict_types=1);

namespace App\Services\Insights;

/**
 * Проверка рекомендаций: без основания рекомендации нет (C7).
 *
 * Рекомендация — это действие, которое кто-то выполнит и по результату которого его оценят. Поэтому у неё обязаны быть
 * все семь полей: что и над каким объектом (`action`), на какую находку опирается (`finding_id`), на каких числах
 * (`evidence`), какой от неё эффект и как он посчитан (`effect`, либо `null` — и тогда числа эффекта нет, а не «около
 * десяти процентов»), насколько уверены (`confidence`), как и за сколько дней проверить результат (`how_to_verify`)
 * и в каком порядке делать (`priority`). Нет любого — рекомендация отбрасывается и не показывается, а причина отказа
 * попадает в счётчик отброшенных.
 *
 * Находка класса `unverifiable` основанием быть не может: на непроверяемом числа не строятся. И когда вывод заблокирован
 * (проверка данных не пройдена или сверка не сошлась), не остаётся ни одной рекомендации.
 */
final class RecommendationValidator
{
    public const CONFIDENCES = ['high', 'medium', 'low'];

    public const FIELDS = ['action', 'finding_id', 'evidence', 'effect', 'confidence', 'how_to_verify', 'priority'];

    /**
     * @param  list<array<string, mixed>>  $recommendations
     * @param  list<array<string, mixed>>  $findings
     * @param  bool  $blocked  вывод заблокирован проверкой данных или несошедшейся сверкой
     * @return array{accepted: list<array<string, mixed>>, discarded: list<array{finding_id: mixed, reason: string}>}
     */
    public function filter(array $recommendations, array $findings, bool $blocked = false): array
    {
        $byId = [];

        foreach ($findings as $finding) {
            if (isset($finding['id'])) {
                $byId[(string) $finding['id']] = $finding;
            }
        }

        $accepted = [];
        $discarded = [];

        foreach ($recommendations as $recommendation) {
            $reason = $blocked ? 'вывод заблокирован проверкой данных или несошедшейся сверкой' : $this->defect($recommendation, $byId);

            if ($reason !== null) {
                $discarded[] = ['finding_id' => $recommendation['finding_id'] ?? null, 'reason' => $reason];

                continue;
            }

            $accepted[] = $recommendation;
        }

        return ['accepted' => $accepted, 'discarded' => $discarded];
    }

    /**
     * Чего не хватает рекомендации; null — всё на месте.
     *
     * @param  array<string, mixed>  $recommendation
     * @param  array<string, array<string, mixed>>  $findingsById
     */
    public function defect(array $recommendation, array $findingsById): ?string
    {
        foreach (self::FIELDS as $field) {
            if (! array_key_exists($field, $recommendation)) {
                return 'нет поля «'.$field.'»';
            }
        }

        if (! $this->filled($recommendation['action'])) {
            return 'пустое действие';
        }

        $finding = $findingsById[(string) $recommendation['finding_id']] ?? null;

        if ($finding === null) {
            return 'находка, на которую ссылается рекомендация, не найдена';
        }

        if (! in_array($finding['class'] ?? null, ['fact', 'hypothesis'], true)) {
            return 'находка не проверяема данными: основанием рекомендации быть не может';
        }

        if (! $this->hasNumericEvidence($recommendation['evidence'])) {
            return 'нет числового основания (evidence)';
        }

        if (! in_array($recommendation['confidence'], self::CONFIDENCES, true)) {
            return 'уверенность не из набора high/medium/low';
        }

        $verify = $recommendation['how_to_verify'];

        if (! is_array($verify) || ! $this->filled($verify['metric'] ?? null) || ! is_int($verify['within_days'] ?? null) || $verify['within_days'] < 1) {
            return 'не сказано, как и за сколько дней проверить результат';
        }

        if (! is_int($recommendation['priority']) || $recommendation['priority'] < 1) {
            return 'нет приоритета';
        }

        return $this->effectDefect($recommendation['effect']);
    }

    /**
     * Эффект — либо `null` (числа эффекта нет), либо формула с допущениями и вилкой.
     */
    private function effectDefect(mixed $effect): ?string
    {
        if ($effect === null) {
            return null;
        }

        if (! is_array($effect) || ! $this->filled($effect['formula'] ?? null)) {
            return 'у эффекта нет формулы';
        }

        $assumptions = $effect['assumptions'] ?? null;

        if (! is_array($assumptions) || $assumptions === [] || array_filter($assumptions, fn (mixed $item): bool => ! $this->filled($item)) !== []) {
            return 'у эффекта нет допущений';
        }

        if (! is_numeric($effect['low'] ?? null) || ! is_numeric($effect['high'] ?? null) || (float) $effect['low'] > (float) $effect['high']) {
            return 'у эффекта нет вилки low ≤ high';
        }

        return null;
    }

    private function hasNumericEvidence(mixed $evidence): bool
    {
        if (! is_array($evidence) || $evidence === []) {
            return false;
        }

        foreach ($evidence as $item) {
            if (is_array($item) && isset($item['value']) && is_numeric($item['value'])) {
                return true;
            }
        }

        return false;
    }

    private function filled(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '';
    }
}
