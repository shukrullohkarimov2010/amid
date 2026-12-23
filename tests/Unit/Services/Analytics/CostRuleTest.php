<?php

declare(strict_types=1);

use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\CostRule;
use App\Services\SqlChat\Catalog\Fragments;
use App\Services\SqlChat\SqlClauses;

test('one cost threshold serves the chat view and every other screen', function () {
    expect(CostRule::KNOWN)->toContain('* '.CostRule::RATIO)
        ->and(Fragments::COST_RATIO)->toBe(CostRule::RATIO);
});

test('margin measures of the dashboards count only lines with a recorded cost', function () {
    $schema = new AnalyticsSchema;

    expect($schema->measureExpression(AnalyticsSchema::TABLE_SALES, 'margin'))->toBe(CostRule::MARGIN)
        ->and($schema->measureExpression(AnalyticsSchema::TABLE_SALES, 'margin_percent'))->toBe(CostRule::MARGIN_PERCENT)
        ->and($schema->measureExpression(AnalyticsSchema::TABLE_SALES, 'markup_percent'))->toBe(CostRule::MARKUP_PERCENT);
});

test('every column of the margin formulas names its table so an alias of the same query cannot replace it', function (string $formula) {
    expect(preg_match('/(?<![\w.])(revenue|cost|margin)(?![\w(])/', $formula))->toBe(0);
})->with([CostRule::MARGIN, CostRule::REVENUE, CostRule::COST, CostRule::MARGIN_PERCENT, CostRule::MARKUP_PERCENT]);

test('known margin divided by all revenue is recognised', function (string $sql) {
    expect(SqlClauses::dividesKnownMarginByAllRevenue($sql))->toBeTrue();
})->with([
    'direct' => ['SELECT 100 * sum(margin_known) / nullIf(sum(revenue), 0) AS margin_percent FROM sales'],
    'rounded' => ['SELECT round(sum(s.margin_known), 2) / sum(s.revenue) * 100 AS p FROM sales AS s'],
    'multiplied after' => ['SELECT sum(margin_known) * 100 / sum(revenue) AS p FROM sales'],
    'through aliases' => ['SELECT round(sum(margin_known), 2) AS margin, round(sum(revenue), 2) AS total, 100 * margin / nullIf(total, 0) AS p FROM sales'],
    'two periods' => ["SELECT sumIf(margin_known, date >= toDate('2026-11-01')) / sumIf(revenue, date >= toDate('2026-11-01')) AS p FROM sales"],
]);

test('a margin percent over the same lines is left alone', function (string $sql) {
    expect(SqlClauses::dividesKnownMarginByAllRevenue($sql))->toBeFalse();
})->with([
    'revenue with cost' => ['SELECT 100 * sum(margin_known) / nullIf(sum(revenue_with_cost), 0) AS p FROM sales'],
    'condition on cost' => ['SELECT sum(margin_known) / sumIf(revenue, cost_known = 1) AS p FROM sales'],
    'revenue shown beside margin' => ['SELECT sum(revenue) AS total, sum(margin_known) AS margin, sum(revenue_with_cost) AS base, margin / base AS p FROM sales'],
    'share of revenue with cost' => ['SELECT 100 * sum(revenue_with_cost) / sum(revenue) AS share, sum(margin_known) AS margin FROM sales'],
]);
