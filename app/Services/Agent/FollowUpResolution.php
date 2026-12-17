<?php

declare(strict_types=1);

namespace App\Services\Agent;

use App\DTO\Agent\QueryPlan;

/**
 * Итог разбора реплики-продолжения: это не продолжение, продолжение с готовым планом или один уточняющий вопрос.
 */
final readonly class FollowUpResolution
{
    public const NONE = 'none';

    public const PLANS = 'plans';

    public const CLARIFY = 'clarify';

    /**
     * @param  list<QueryPlan>  $plans
     * @param  list<string>  $changes  что изменено относительно прошлого запроса
     */
    private function __construct(
        public string $kind,
        public array $plans = [],
        public ?string $question = null,
        public array $changes = [],
    ) {}

    public static function none(): self
    {
        return new self(self::NONE);
    }

    /**
     * @param  list<QueryPlan>  $plans
     * @param  list<string>  $changes
     */
    public static function plans(array $plans, array $changes): self
    {
        return new self(self::PLANS, $plans, null, $changes);
    }

    public static function clarify(string $question): self
    {
        return new self(self::CLARIFY, [], $question);
    }
}
