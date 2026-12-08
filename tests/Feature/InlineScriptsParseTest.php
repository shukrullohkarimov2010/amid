<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Встроенные скрипты страниц обязаны разбираться.
 *
 * Чат везёт свою логику внутри шаблона, и одна синтаксическая ошибка
 * убивает страницу целиком: не работает ни история, ни отправка, ни счётчик
 * символов — при этом сервер отвечает 200, шаблон рендерится, и все
 * до единого тесты остаются зелёными.
 *
 * Так и случилось: правка вставлялась через оболочку, одинарные кавычки
 * пустых строк съела она сама, и в файл легло `share.results.innerHTML = ;`.
 * Пользователь увидел мёртвый чат, а проверки — ничего.
 *
 * Здесь скрипт вынимается из шаблона и отдаётся на разбор Node. Если Node
 * в системе нет, тест пропускается: он полезен, но не должен делать сборку
 * невозможной там, где его нечем выполнить.
 */
final class InlineScriptsParseTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function views(): array
    {
        return [
            'чат' => ['resources/views/chat.blade.php'],
            'переданный диалог' => ['resources/views/shared/show.blade.php'],
            'список переданных' => ['resources/views/shared/index.blade.php'],
        ];
    }

    /**
     * @dataProvider views
     */
    public function test_the_inline_script_parses(string $path): void
    {
        $node = $this->node();

        if ($node === null) {
            $this->markTestSkipped('Node не найден — разобрать скрипт нечем.');
        }

        $file = base_path($path);
        $this->assertFileExists($file);

        $source = (string) file_get_contents($file);

        // Блоки с данными (type="application/json") — не код, их разбирать
        // нечем и незачем.
        preg_match_all(
            '~<script(?![^>]*type="application/json")[^>]*>(.*?)</script>~s',
            $source,
            $matches,
        );

        $this->assertNotEmpty($matches[1], "во «{$path}» не нашлось ни одного скрипта");

        foreach ($matches[1] as $index => $script) {
            $prepared = $this->withoutBladeDirectives($script);
            $temporary = sys_get_temp_dir().'/inline-script-'.md5($path.$index).'.js';

            file_put_contents($temporary, $prepared);

            exec(escapeshellarg($node).' --check '.escapeshellarg($temporary).' 2>&1', $output, $status);

            @unlink($temporary);

            $this->assertSame(
                0,
                $status,
                "скрипт во «{$path}» не разбирается:\n".implode("\n", $output),
            );
        }
    }

    /**
     * Имя класса и идентификатор элемента обязаны быть строкой.
     *
     * Разбор такую поломку не ловит: `classList.remove(hidden)` —
     * синтаксически безупречный JavaScript, падающий только на выполнении
     * с «hidden is not defined». Одна такая строка убивает обработчик
     * целиком: окно передачи открывалось, а отправить диалог было нельзя.
     *
     * Причина у неё та же, что и у съеденных кавычек пустой строки:
     * правка шаблона через оболочку. Проверка узкая намеренно — в этих
     * трёх вызовах первым аргументом здесь всегда стоит литерал, и голое
     * имя в них означает потерянные кавычки, а не задумку.
     *
     * @dataProvider views
     */
    public function test_class_names_and_element_ids_are_literals(string $path): void
    {
        $source = (string) file_get_contents(base_path($path));

        preg_match_all(
            '~(?:classList\.(?:add|remove|toggle|contains)|getElementById|querySelector)\(\s*([A-Za-z_$][A-Za-z0-9_$]*)\s*[,)]~',
            $source,
            $matches,
            PREG_SET_ORDER,
        );

        // Ключевые слова аргументом быть могут: `contains(this)` и подобное
        // здесь не встречается, но объявить их исключением честнее, чем
        // делать вид, что таких случаев не бывает.
        $allowed = ['this', 'event', 'target'];

        $found = [];

        foreach ($matches as $match) {
            if (! in_array($match[1], $allowed, true)) {
                $found[] = $match[0];
            }
        }

        $this->assertSame(
            [],
            $found,
            "во «{$path}» имя класса или элемента передано без кавычек: ".implode(', ', $found),
        );
    }

    /**
     * Убрать вставки Blade, оставив разбираемый JavaScript.
     *
     * Скобки в `@json(...)` бывают вложенными, поэтому выражение ищется
     * счётом скобок, а не регулярным выражением: нежадный шаблон обрывался
     * на первой закрывающей и объявлял ошибкой исправный файл.
     */
    private function withoutBladeDirectives(string $script): string
    {
        $result = '';
        $length = strlen($script);
        $position = 0;

        while ($position < $length) {
            if (substr($script, $position, 6) === '@json(') {
                $depth = 0;
                $cursor = $position + 5;

                for (; $cursor < $length; $cursor++) {
                    if ($script[$cursor] === '(') {
                        $depth++;
                    }

                    if ($script[$cursor] === ')') {
                        $depth--;

                        if ($depth === 0) {
                            break;
                        }
                    }
                }

                $result .= 'null';
                $position = $cursor + 1;

                continue;
            }

            $result .= $script[$position];
            $position++;
        }

        // {{ ... }} подставляет значение — для разбора достаточно любого.
        return (string) preg_replace('~\{\{.*?\}\}~s', '0', $result);
    }

    private function node(): ?string
    {
        foreach (['node', 'node.exe'] as $candidate) {
            exec(escapeshellarg($candidate).' --version 2>&1', $output, $status);

            if ($status === 0) {
                return $candidate;
            }
        }

        return null;
    }
}
