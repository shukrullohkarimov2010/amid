<?php

declare(strict_types=1);

use App\Contracts\LLMDriver;
use App\Models\User;
use App\Models\UserCategory;
use App\Services\SqlChat\Contracts\SemanticCatalog;
use App\Services\SqlChat\Contracts\SqlExecutor;
use App\Services\SqlChat\SqlChatEngine;
use App\Services\SqlChat\SqlOutcome;
use App\Services\SqlChat\SqlQuestion;
use App\Services\Verification\NumericProvenanceChecker;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Support\Facades\Http;
use Tests\Support\SqlChat\FakeSqlCatalog;
use Tests\Support\SqlChat\FakeSqlExecutor;
use Tests\Support\SqlChat\ScriptedLlm;

/**
 * @param  list<string>  $categories
 */
function scopeAnswer(string $role, array $categories): SqlOutcome
{
    test()->seed(RoleAndPermissionSeeder::class);
    Http::fake();
    $user = User::factory()->create();
    $user->assignRole($role);

    foreach ($categories as $category) {
        UserCategory::factory()->create(['user_id' => $user->id, 'category' => $category]);
    }

    $plan = ['interpretation' => 'Выручка за всё время.', 'sql' => 'SELECT sum(revenue) AS revenue FROM sales',
        'result_columns' => [['name' => 'revenue', 'kind' => 'money', 'title' => 'Выручка', 'source' => 'sales.revenue']]];
    app()->instance(LLMDriver::class, new ScriptedLlm([json_encode($plan), 'Выручка составила 500 сомони.']));
    app()->instance(SemanticCatalog::class, new FakeSqlCatalog);
    app()->instance(SqlExecutor::class, new FakeSqlExecutor([FakeSqlExecutor::result(['revenue'], ['Float64'], [['revenue' => 500]])]));

    $answer = app(SqlChatEngine::class)->answer(new SqlQuestion('Какая выручка за всё время?', $user));
    iterator_to_array($answer);

    return $answer->getReturn();
}

it('says first that the figures cover only the categories of the person', function (): void {
    $outcome = scopeAnswer('category-manager', ['Игрушки', 'Чай 1000 пакетиков']);

    expect($outcome->content)->toStartWith('**Только по вашим категориям** (2: «Игрушки», «Чай 1000 пакетиков») — это не вся сеть.')
        ->and(app(NumericProvenanceChecker::class)->findUnsourced($outcome->content, $outcome->toolCalls))->toBeEmpty();
});

it('names only the first five categories and how many there are', function (): void {
    $categories = array_map(static fn (int $number): string => 'Группа '.chr(64 + $number), range(1, 7));

    expect(scopeAnswer('category-manager', $categories)->content)
        ->toStartWith('**Только по вашим категориям** (7: «Группа A», «Группа B», «Группа C», «Группа D», «Группа E», …) — это не вся сеть.');
});

it('adds nothing for someone who sees the whole chain', function (): void {
    $outcome = scopeAnswer('admin', []);

    expect($outcome->isAnswer())->toBeTrue()
        ->and($outcome->content)->not->toContain('Только по вашим');
});
