<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Поле ввода — одна карточка, а «Что спросить дальше» — часть ленты под ответом.
 *
 * Раньше подсказки стояли отдельной полосой над полем ввода, а у поля с длинным
 * плейсхолдером поверх короткого вопроса рисовалась системная полоса прокрутки.
 * Тест держит за шаблоном то, на что опирается скрипт: идентификаторы поля, счётчика
 * и кнопки, блок подсказок в ленте и отсутствие старой статичной полосы.
 */
class ChatComposerAndFollowupsTest extends TestCase
{
    private function template(): string
    {
        return (string) file_get_contents(resource_path('views/chat.blade.php'));
    }

    public function test_the_composer_keeps_the_ids_the_script_relies_on(): void
    {
        $template = $this->template();

        foreach (['id="chat-form"', 'id="query-input"', 'id="character-count"', 'id="send-button"', 'class="chat-composer"', 'maxlength="4000"'] as $needle) {
            $this->assertStringContainsString($needle, $template, $needle);
        }
    }

    public function test_the_composer_is_a_single_row_without_a_hint_line(): void
    {
        $template = $this->template();

        // Подсказка клавиш переносилась по слову на узкой колонке и ломала карточку.
        $this->assertStringNotContainsString('chat-composer-hint', $template);
        $this->assertStringNotContainsString('<kbd>', $template);
        $this->assertStringContainsString('data-empty="true"', $template);
    }

    public function test_the_input_height_is_recalculated_when_its_width_settles(): void
    {
        $template = $this->template();

        // Высота считалась один раз до того, как колонка заняла место, и поле навсегда
        // оставалось двойной высоты с перенесённым плейсхолдером.
        $this->assertStringContainsString('new ResizeObserver', $template);
        $this->assertStringContainsString('document.fonts?.ready.then(autoResize)', $template);
    }

    public function test_the_static_suggestion_strip_above_the_input_is_gone(): void
    {
        $template = $this->template();

        $this->assertStringNotContainsString('id="chat-suggestions"', $template);
        $this->assertStringNotContainsString("getElementById('chat-suggestions')", $template);
    }

    public function test_suggestions_are_drawn_inside_the_message_feed(): void
    {
        $template = $this->template();

        $this->assertStringContainsString("box.className = 'chat-followups'", $template);
        $this->assertStringContainsString('elements.messages.append(box)', $template);
    }

    public function test_enter_sends_and_shift_enter_makes_a_new_line(): void
    {
        $template = $this->template();

        $this->assertStringContainsString('event.shiftKey', $template);
        // Ввод через IME подтверждает слово и вопрос не отправляет.
        $this->assertStringContainsString('event.isComposing', $template);
    }

    public function test_the_scrollbar_of_the_input_is_shown_only_when_the_text_outgrows_it(): void
    {
        $this->assertStringContainsString("overflowY = elements.input.scrollHeight > INPUT_MAX_HEIGHT ? 'auto' : 'hidden'", $this->template());
    }

    public function test_the_styles_for_the_new_blocks_exist(): void
    {
        $css = (string) file_get_contents(resource_path('css/app.css'));

        foreach (['.chat-composer {', '.chat-followups {', '.chat-followup {', '.char-count[data-state=\'near\']'] as $selector) {
            $this->assertStringContainsString($selector, $css, $selector);
        }

        $this->assertStringNotContainsString('.chat-suggestions {', $css);
    }
}
