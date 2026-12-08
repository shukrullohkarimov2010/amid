<?php

/**
 * QA интерфейса: наполняет СЛУЖЕБНУЮ схему amid_ai_qa строками, на которых видно
 * заполненные состояния страниц (журнал запросов, отделы, передачи диалогов, журнал обращений).
 * Отказывается работать, если приложение смотрит не в amid_ai_qa.
 * Запуск: . scripts/qa_env.sh && php scripts/qa_frontend/seed_ui_data.php
 */

require __DIR__.'/../../vendor/autoload.php';

use App\Models\ChatRequestLog;
use App\Models\ConversationExport;
use App\Models\Department;
use App\Models\QueryLog;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

$app = require_once __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (DB::connection()->getDatabaseName() !== 'amid_ai_qa') {
    fwrite(STDERR, "Отказ: приложение подключено не к amid_ai_qa.\n");
    exit(1);
}

$users = User::query()->whereIn('email', [
    'qa-admin@example.test', 'qa-client@example.test', 'qa-marketer@example.test',
    'qa-finance@example.test', 'qa-category@example.test',
])->get()->keyBy('email');

$questions = [
    ['Выручка по категориям за октябрь', 'clickhouse', 840],
    ['Остатки по артикулу MILK-00001', 'cache', 12],
    ['ТОП-10 товаров по марже за квартал', 'clickhouse', 1320],
    ['Как оформить возврат товара поставщику?', 'documents', 410],
    ['Сравни продажи молочной категории по магазинам', 'clickhouse', 2210],
    ['ABC-анализ ассортимента', 'clickhouse', 1745],
    ['Динамика среднего чека за 60 дней', 'cache', 9],
];

if (QueryLog::query()->count() < 10) {
    $i = 0;
    foreach ($users as $user) {
        foreach ($questions as [$text, $source, $ms]) {
            $at = now()->subDays($i % 7)->subMinutes($i * 37 % 600);
            QueryLog::query()->create([
                'user_id' => $user->id, 'query' => $text, 'response' => 'ok', 'source' => $source,
                'execution_time_ms' => $ms + ($i * 13 % 90), 'metadata' => [], 'created_at' => $at,
            ]);
            $i++;
        }
    }
}

if (Department::query()->count() === 0) {
    foreach (['Продажи', 'Закупки', 'Финансы', 'Маркетинг'] as $n => $name) {
        Department::query()->create(['name' => $name, 'external_1c_id' => 'DEP-'.str_pad((string) ($n + 1), 4, '0', STR_PAD_LEFT), 'is_active' => true]);
    }
}

$dept = Department::query()->first();
if ($dept && ChatRequestLog::query()->count() === 0) {
    foreach ($questions as $n => [$text]) {
        ChatRequestLog::query()->create([
            'user_id' => $users['qa-admin@example.test']->id, 'department_id' => $dept->id,
            'entity' => ['sales', 'stock', 'documents'][$n % 3], 'question' => $text,
        ]);
    }
}

if (ConversationExport::query()->count() === 0) {
    $payload = ['messages' => [
        ['role' => 'user', 'content' => 'Выручка за август', 'meta' => null, 'created_at' => now()->subHour()->toIso8601String()],
        ['role' => 'assistant', 'content' => "Выручка за август: **12 400 000**.\n\n- Молочные продукты: 4 100 000\n- Бакалея: 3 300 000", 'meta' => null, 'created_at' => now()->subHour()->toIso8601String()],
    ]];
    $make = fn (string $from, string $to, ?string $readAt) => ConversationExport::query()->create([
        'sender_id' => $users[$from]->id, 'recipient_id' => $users[$to]->id, 'title' => 'Выручка за август',
        'sender_role' => 'Администратор', 'recipient_role' => 'Маркетолог', 'payload' => $payload, 'read_at' => $readAt,
    ]);
    $make('qa-admin@example.test', 'qa-marketer@example.test', null);
    $make('qa-admin@example.test', 'qa-finance@example.test', now()->subMinutes(20)->toDateTimeString());
    $make('qa-marketer@example.test', 'qa-admin@example.test', null);
}

echo 'ok: query_logs='.QueryLog::query()->count().' departments='.Department::query()->count().' exports='.ConversationExport::query()->count()."\n";
