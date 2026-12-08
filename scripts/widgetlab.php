<?php

/**
 * Собрать виджеты настоящих ответов чата для стенда проверки виджетов.
 *
 *   php scripts/widgetlab.php "вопрос 1" "вопрос 2" ...
 *
 * Пишет public/_widgets_new.json; стенд public/_widget_lab.html рисует их клиентским бандлом.
 * Пользователь — несохранённая копия админа, как в ask.php: у настоящего активен загруженный файл.
 */

require __DIR__.'/../vendor/autoload.php';

use App\Models\User;
use App\Services\Agent\AgentService;
use Illuminate\Contracts\Console\Kernel;

$app = require_once __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$admin = User::query()->whereHas('roles', static fn ($q) => $q->where('name', 'admin'))->firstOrFail();
$user = $admin->replicate();
$user->id = 999999;
$user->exists = false;
$user->setRelation('roles', $admin->roles);

$agent = app(AgentService::class);
$collected = [];

foreach (array_slice($argv, 1) as $index => $question) {
    $widgets = [];

    foreach ($agent->streamQuery($question, $user) as $chunk) {
        if (preg_match('/event: done\ndata: (.*)/', $chunk, $m)) {
            $widgets = json_decode($m[1], true)['widgets'] ?? [];
        }
    }

    foreach ($widgets as $widget) {
        $collected[] = ['type' => $widget['type'] ?? '?', 'n' => $index + 1, 'q' => $question, 'spec' => $widget];
    }

    echo '== ', $question, ': ', count($widgets), " виджетов\n";
}

file_put_contents(__DIR__.'/../public/_widgets_new.json', json_encode($collected, JSON_UNESCAPED_UNICODE));
echo 'Готово: ', count($collected), " виджетов\n";
