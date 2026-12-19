<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/**
 * Серые карточки-«скелеты» в колонке показателей живут, пока идёт ответ, который мог бы принести виджеты.
 *
 * Найдено на замере: после ответов без данных («магазина нет», «прогнозов не строю», «данных за вчера нет, показать 10 декабря?»)
 * скелет оставался рядом с готовым текстом — он снимался только в самом конце, после запроса списка бесед, а при занятом
 * сервере этот запрос шёл долго. Правило теперь одно для любого вида ответа: скелет снимается в тот момент, когда показан
 * ответ, и не ждёт ничего, что идёт после него. Логика решения — чистая функция (`chat-panel-state.js`), её сценарии проверяет
 * Node; здесь — что страница ею пользуется и ничего не ждёт после ответа.
 */
final class ChatPanelSkeletonTest extends TestCase
{
    private function chatView(): string
    {
        return (string) file_get_contents(base_path('resources/views/chat.blade.php'));
    }

    public function test_the_column_decision_after_an_answer_comes_from_the_module(): void
    {
        $view = $this->chatView();

        $this->assertStringContainsString('window.chatPanelAfterAnswer', $view);
        $this->assertStringContainsString("'drop-skeleton'", $view);
        $this->assertStringContainsString("import './chat-panel-state';", (string) file_get_contents(base_path('resources/js/app.js')));
    }

    public function test_the_answer_does_not_wait_for_the_list_of_chats_before_the_column_and_the_input_are_released(): void
    {
        $view = $this->chatView();
        $start = strpos($view, "appendMessage('assistant', fullContent, metadata);");

        $this->assertNotFalse($start);

        // От показа ответа до освобождения поля (`finally` с setLoading(false)) нет ни одного ожидания списка бесед.
        $tail = substr($view, $start, (int) strpos($view, 'setLoading(false);', $start) - $start);

        $this->assertStringNotContainsString('await fetchConversations()', $tail);
        $this->assertStringContainsString('fetchConversations();', $tail);
    }

    public function test_the_scenarios_of_the_module_pass(): void
    {
        if (Process::run('node --version')->failed()) {
            $this->markTestSkipped('Node.js не найден: сценарии модуля колонки не проверить.');
        }

        $result = Process::path(base_path())->run('node --test "tests/js/chat-panel-state.test.mjs"');

        $this->assertTrue($result->successful(), $result->output().$result->errorOutput());
    }
}
