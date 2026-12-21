<?php

declare(strict_types=1);

use App\Enums\AnswerStatus;
use App\Services\Authorization\AccessScope;
use App\Services\SqlChat\Contracts\SemanticCatalog;
use App\Services\SqlChat\Contracts\SqlExecutor;
use App\Services\SqlChat\Contracts\SqlValidator;
use App\Services\SqlChat\PlanFormatException;
use App\Services\SqlChat\SqlAccessDeniedException;
use App\Services\SqlChat\SqlChatEngine;
use App\Services\SqlChat\SqlExecutionException;
use App\Services\SqlChat\SqlPlanner;
use App\Services\SqlChat\SqlQuestion;
use App\Services\SqlChat\SqlWidgetBuilder;
use App\Services\SqlChat\SupplierOverview;
use Tests\Support\SqlChat\FakeSqlExecutor;

beforeEach(function (): void {
    $this->directory = FakeSqlExecutor::result(['names_count', 'cards', 'marked'], ['UInt64', 'UInt64', 'UInt64'], [
        ['names_count' => '7091', 'cards' => '7122', 'marked' => '3'],
    ]);
});

it('answers a directory question without an unsolicited ranking or date filter', function (string $text): void {
    $executor = new FakeSqlExecutor([$this->directory]);
    app()->instance(SqlExecutor::class, $executor);
    $stream = app(SqlChatEngine::class)->answer(new SqlQuestion($text, null));
    iterator_to_array($stream);
    $answer = $stream->getReturn();
    $data = $answer->toolCalls[0]->result['data'];
    expect($answer->content)->toContain("7\u{00A0}091", "7\u{00A0}122")->not->toContain('топ', 'count', 'purchases')
        ->and($executor->runs)->toBe(1)
        ->and($answer->widgets)->toHaveCount(3)
        ->and(array_column($answer->widgets, 'value'))->toBe([7091, 7122, 3])
        ->and($data['period'])->toBeNull()
        ->and($data['views'])->toBe(['suppliers'])
        ->and($data['view_titles'])->toBe(['Справочник поставщиков']);
})->with(['Сколько поставшиков есть в базе?', 'сколько есть поставщиков в базе', 'Сколько всего у нас поставщиков?', 'Количество контрагентов в справочнике']);

it('recognizes explicit list limits without swallowing filters or other metrics', function (string $text, ?int $limit): void {
    expect(app(SupplierOverview::class)->requestedLimit(new SqlQuestion($text, null)))->toBe($limit);
})->with([
    ['сколько поставшиков есть в базе и какие топ 5 крупных поставшиков', 5],
    ['Сколько поставщиков и покажи топ-3 по сумме закупок?', 3],
    ['Сколько поставщиков в базе и назови 10 крупнейших', 10],
    ['Сколько поставщиков в магазине 5?', null],
    ['Сколько поставщиков в базе 2?', null],
    ['Сколько поставщиков с закупками за ноябрь?', null],
    ['Сколько у нас активных поставщиков?', null],
    ['Сколько поставщиков и топ 5 без Амид РЦ', null],
    ['Сколько поставщиков и топ 5 по долгу', null],
    ['Сколько из них поставщиков?', null],
]);

it('keeps the directory count when the requested ranking has no data or fails', function (bool $fails): void {
    $validator = app(SqlValidator::class);
    $catalog = Mockery::mock(SemanticCatalog::class);
    $catalog->shouldReceive('dataWindow')->with('purchases')->andReturn(['last_date' => '2026-12-10', 'last_day_complete' => true]);
    $catalog->shouldReceive('viewTitle')->andReturn('Источник');
    $executor = new FakeSqlExecutor([$this->directory, $fails ? new SqlExecutionException : FakeSqlExecutor::result(['supplier', 'bought', 'named_suppliers'], [], [])]);
    $overview = new SupplierOverview($validator, $executor, $catalog, app(SqlWidgetBuilder::class));
    $question = new SqlQuestion('Сколько поставщиков и топ 5?', null, periodOverride: ['start' => '2026-11-01', 'end' => '2026-11-30']);
    $answer = $overview->answer($question, 5, AccessScope::unrestricted());
    expect($answer->status)->toBe(AnswerStatus::Partial)
        ->and($answer->content)->toContain("7\u{00A0}091", $fails ? 'не удалось проверить' : 'нет записей')
        ->and($answer->widgets)->toHaveCount(3)
        ->and($executor->runs)->toBe(2);
})->with([true, false]);

it('preserves access denials before returning any supplier data', function (): void {
    app()->instance(SqlExecutor::class, new FakeSqlExecutor([SqlAccessDeniedException::viewWithoutStores('Поставщики')]));
    $stream = app(SqlChatEngine::class)->answer(new SqlQuestion('Сколько поставщиков в базе?', null));
    iterator_to_array($stream);
    expect($stream->getReturn()->status)->toBe(AnswerStatus::Forbidden)
        ->and($stream->getReturn()->toolCalls)->toBeEmpty();
});

it('rejects plans that combine the count and ranking into one tagged measure', function (): void {
    SqlPlanner::parse(json_encode(['interpretation' => 'Количество и рейтинг', 'sql' => "SELECT 'count' AS kind, count() AS value FROM products UNION ALL SELECT 'top' AS kind, sum(revenue) AS value FROM sales GROUP BY sku LIMIT 6"], JSON_THROW_ON_ERROR));
})->throws(PlanFormatException::class, 'matches_total');
