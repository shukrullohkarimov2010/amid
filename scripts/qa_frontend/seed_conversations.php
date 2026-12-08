<?php

// Заполняет SQLite-схему QA (не amid-ai!) беседами по фикстурам.
$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
chdir($root);
$app = require_once $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (config('database.default') !== 'sqlite') {
    exit("refuse: not sqlite\n");
}
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;

$user = User::where('email', 'qa-b@example.test')->firstOrFail();
Conversation::where('user_id', $user->id)->delete();
$fx = json_decode(file_get_contents(__DIR__.'/fixtures.json'), true);
$ids = [];
$t = now()->subMinutes(100);
foreach ($fx as $o) {
    $c = Conversation::create(['user_id' => $user->id, 'title' => $o['id'].' '.$o['title'], 'last_message_at' => $t->copy()->addMinutes((int) substr($o['id'], 1))]);
    ChatMessage::create(['conversation_id' => $c->id, 'user_id' => $user->id, 'role' => 'user', 'content' => 'Вопрос для '.$o['id']]);
    ChatMessage::create(['conversation_id' => $c->id, 'user_id' => $user->id, 'role' => 'assistant', 'content' => "Ответ **{$o['id']}**: см. виджеты.", 'meta' => ['source' => 'llm', 'execution_time_ms' => 1234, 'widgets' => $o['widgets']]]);
    $ids[$o['id']] = $c->id;
}
// Текстовые беседы
$md = "# Заголовок\n\nТекст с **жирным**, *курсивом* и `кодом`.\n\n| Магазин | Выручка | Доля |\n|---|---:|:--:|\n| Қаҳвахона №1 | 1 234 567,89 | 12,5% |\n| Магазин «Ӯзбекистон» | 987 654,32 | 9,1% |\n\n```sql\nSELECT * FROM t WHERE a < 1 && b > 2;\n```\n\n- пункт один\n- пункт два\n\n1. первый\n2. второй\n\n> цитата\n\nХӯш омадед! Ҷустуҷӯи маҳсулот — ғизо. Қиматҳо: 100 сомонӣ.";
$xss = "<script>window.__xss='msg'</script> <img src=x onerror=\"window.__xss='img'\"> [link](javascript:alert(1)) **<b onmouseover=alert(1)>x</b>** `<svg onload=alert(1)>` @@BLOCK_0@@ @@BLOCK_5@@";
foreach ([['TXT markdown+tajik', $md], ['TXT xss', $xss], ['<img src=x onerror="window.__xss=\'title\'">', 'Заголовок-XSS беседа'], ['TXT long', str_repeat('Очень длинное сообщение без пробелов: ', 1)."\n".str_repeat('А', 3500).' '.str_repeat("строка текста для проверки прокрутки и переноса слов в пузыре сообщения\n", 60)]] as [$title, $body]) {
    $c = Conversation::create(['user_id' => $user->id, 'title' => $title, 'last_message_at' => $t->copy()->addMinutes(200)]);
    ChatMessage::create(['conversation_id' => $c->id, 'user_id' => $user->id, 'role' => 'user', 'content' => $title === 'TXT xss' ? $xss : 'Вопрос: Ҳисоботи фурӯш барои ҳафта <b>bold</b>']);
    ChatMessage::create(['conversation_id' => $c->id, 'user_id' => $user->id, 'role' => 'assistant', 'content' => $body, 'meta' => ['source' => '<img src=x onerror="window.__xss=\'source\'">', 'execution_time_ms' => 55, 'suggestions' => ['Вопрос <i>1</i>', 'Қиматҳо барои ҳафта?']]]);
    $ids[$title] = $c->id;
}
file_put_contents(__DIR__.'/conv_ids.json', json_encode($ids, JSON_UNESCAPED_UNICODE));
echo count($ids), " conversations\n";
