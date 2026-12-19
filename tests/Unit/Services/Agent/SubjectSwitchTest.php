<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\Services\Agent\ReplyReferences;
use App\Services\Agent\SubjectSwitch;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Смена предмета снимает всё, что привязано к прежнему, и оставляет период, магазин и показатель.
 *
 * Участники рейтинга — выборка, составленная при прежнем предмете. Правило проверяется на плане любой формы, а не на
 * названиях конкретных товаров.
 */
class SubjectSwitchTest extends TestCase
{
    private const OLD = ['column' => 'category', 'operator' => 'eq', 'value' => 'Старая группа'];

    private const NEW = ['column' => 'category', 'operator' => 'eq', 'value' => 'Новая группа'];

    private const STORE = ['column' => 'warehouse', 'operator' => 'eq', 'value' => 'Магазин 3'];

    private const OTHER_STORE = ['column' => 'warehouse', 'operator' => 'eq', 'value' => 'Магазин 4'];

    /**
     * @param  list<array<string, mixed>>  $filters
     * @param  list<array<string, mixed>>  $withinFilters
     * @return array<string, mixed>
     */
    private function plan(array $filters, array $withinFilters): array
    {
        return [
            'measures' => ['average_price'],
            'period' => 'last_30_days',
            'filters' => $filters,
            'within_top' => ['dimension' => 'product_name', 'measure' => 'revenue', 'limit' => 5, 'period' => 'last_30_days', 'filters' => $withinFilters],
        ];
    }

    public function test_a_cap_that_only_restates_the_subject_follows_the_new_subject(): void
    {
        $before = $this->plan([self::OLD], [self::OLD]);
        $after = $before;
        $after['filters'] = [self::NEW];

        $result = SubjectSwitch::rebind($before, $after);

        $this->assertSame([self::NEW], $result['within_top']['filters']);
        $this->assertSame(5, $result['within_top']['limit']);
        $this->assertSame('last_30_days', $result['period'], 'период остаётся');
    }

    public function test_members_of_a_ranking_made_without_the_new_subject_are_dropped(): void
    {
        $before = ['measures' => ['revenue'], 'dimensions' => ['category'], 'within_top' => ['dimension' => 'category', 'measure' => 'revenue', 'limit' => 5]];
        $after = $before;
        $after['filters'] = [self::NEW];

        $this->assertArrayNotHasKey('within_top', SubjectSwitch::rebind($before, $after));
    }

    public function test_members_ranked_under_another_subject_are_dropped(): void
    {
        $before = $this->plan([self::OLD, self::STORE], [self::OLD]);
        $after = $before;
        $after['filters'] = [self::NEW, self::STORE];
        $after['within_top']['filters'] = [self::OLD];
        // участники ранжированы по категории, а в плане названа другая — выборка к ней не относится
        $before['within_top']['filters'] = [['column' => 'category', 'operator' => 'eq', 'value' => 'Третья группа']];
        $after['within_top'] = $before['within_top'];

        $this->assertArrayNotHasKey('within_top', SubjectSwitch::rebind($before, $after));
    }

    public function test_the_subject_staying_put_keeps_the_members_whatever_else_changes(): void
    {
        $before = $this->plan([self::OLD], [self::OLD]);
        $after = $before;
        $after['period'] = 'last_7_days';

        $this->assertSame($before['within_top'], SubjectSwitch::rebind($before, $after)['within_top']);
    }

    public function test_a_store_switch_keeps_members_that_were_ranked_over_the_whole_network(): void
    {
        $before = $this->plan([self::OLD], [self::OLD]);
        $after = $before;
        $after['filters'] = [self::OLD, self::OTHER_STORE];

        $this->assertSame([self::OLD], SubjectSwitch::rebind($before, $after)['within_top']['filters']);
    }

    public function test_members_ranked_inside_a_store_follow_the_store(): void
    {
        $before = $this->plan([self::OLD, self::STORE], [self::OLD, self::STORE]);
        $after = $before;
        $after['filters'] = [self::OLD, self::OTHER_STORE];

        $this->assertEqualsCanonicalizing([self::OLD, self::OTHER_STORE], SubjectSwitch::rebind($before, $after)['within_top']['filters']);
    }

    public function test_members_named_by_the_reply_itself_are_never_touched(): void
    {
        $before = ['measures' => ['revenue'], 'filters' => [self::OLD]];
        $after = $before;
        $after['filters'] = [self::NEW];
        $after['within_top'] = ['dimension' => 'category', 'measure' => 'revenue', 'limit' => 5];

        $this->assertSame($after, SubjectSwitch::rebind($before, $after));
    }

    /**
     * @return array<string, array{0: string, 1: string|null, 2: bool, 3: bool}>
     */
    public static function replies(): array
    {
        return [
            'изменился' => ['а в октябре и на сколько процентов он изменился?', ReplyReferences::COMPARE, true, false],
            'вырос' => ['и насколько вырос этот показатель', ReplyReferences::COMPARE, true, false],
            'насколько это больше' => ['а в ноябре и насколько это больше?', ReplyReferences::COMPARE, true, false],
            'доля вместе' => ['а какую долю от всей выручки они вместе дают?', ReplyReferences::SHARE, true, true],
            'процент от' => ['какой процент от выручки сети составляют они', ReplyReferences::SHARE, true, true],
            'без ссылки и операции' => ['а в октябре?', null, false, false],
            'самостоятельный вопрос' => ['сколько магазинов в Худжанде', null, false, false],
            'слово доля внутри слова' => ['где долго лежит товар', null, false, false],
        ];
    }

    #[DataProvider('replies')]
    public function test_a_reply_is_read_by_what_it_asks_and_what_it_refers_to(string $utterance, ?string $operation, bool $refers, bool $refersToRows): void
    {
        $lower = mb_strtolower($utterance);

        $this->assertSame($operation, ReplyReferences::operationIn($lower), $utterance);
        $this->assertSame($refers, ReplyReferences::refersBack($lower), $utterance);
        $this->assertSame($refersToRows, ReplyReferences::refersToRows($lower), $utterance);
    }
}
