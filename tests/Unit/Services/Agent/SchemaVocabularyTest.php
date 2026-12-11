<?php

declare(strict_types=1);

use App\Services\Agent\SchemaVocabulary;
use App\Services\Analytics\AnalyticsSchema;

/**
 * Показатель из схемы данных находится по русскому названию, а неоднозначное название не выбирается наугад.
 */
it('finds the measure a question names', function (string $question, string $table, string $measure): void {
    $named = (new SchemaVocabulary(new AnalyticsSchema))->measureNamedIn($question);

    expect($named)->toBe(['table' => $table, 'measure' => $measure]);
})->with([
    'сумма оплат' => ['сумма оплат за прошлый месяц', 'supplier_payments', 'paid_amount'],
    'пришло на склад' => ['сколько пришло на склад в ноябре', 'stock_movements', 'received'],
    'средняя установленная цена' => ['какая средняя установленная цена', 'current_prices', 'avg_price'],
]);

it('does not choose when the question does not name a single measure', function (string $question): void {
    expect((new SchemaVocabulary(new AnalyticsSchema))->measureNamedIn($question))->toBeNull();
})->with([
    'название есть в нескольких таблицах' => 'количество артикулов',
    'общее слово не выбирает показатель' => 'сколько дней в периоде',
    'не про данные' => 'расскажи анекдот',
]);
