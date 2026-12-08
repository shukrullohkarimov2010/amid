<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Пользовательский текст в шаблонах чата вставляется только экранированным.
 *
 * Имя загруженного файла задаёт клиент, и оно подставлялось в innerHTML
 * как есть: файл с именем «<img src=x onerror=…>.csv» исполнял скрипт при
 * каждом открытии списка файлов. Этот тест ловит ту же ошибку в любом
 * месте шаблона, а не только в найденном.
 */
class ChatTemplateEscapesUserTextTest extends TestCase
{
    /** Поля, значения которых приходят от пользователя или из его данных. */
    private const USER_FIELDS = '/\b(?:original_name|error_message|title|email|recipient\.name|item\.name|session\.title)\b/';

    /**
     * @return list<string>
     */
    private function unescapedInterpolations(string $template): array
    {
        $found = [];

        // Флаг u обязателен: без него \R режет строку по байту 0x85 внутри
        // кириллических букв, и строки приходят искалеченными.
        foreach (preg_split('/\R/u', $template) ?: [] as $number => $line) {
            if (! str_contains($line, 'innerHTML') && ! str_contains($line, '`')) {
                continue;
            }

            // Присваивание textContent и атрибута title разметкой не является:
            // браузер показывает такую строку как текст.
            if (str_contains($line, 'textContent') || preg_match('/\.title\s*=/', $line) === 1) {
                continue;
            }

            if (preg_match_all('/\$\{([^{}]+)\}/', $line, $matches) < 1) {
                continue;
            }

            foreach ($matches[1] as $expression) {
                if (preg_match(self::USER_FIELDS, $expression) !== 1) {
                    continue;
                }

                // Безопасно: экранирование, приведение к числу, присваивание
                // свойства title через DOM (не разметка).
                if (preg_match('/escapeHtml\(|Number\(|\|\| \'/', $expression) === 1) {
                    continue;
                }

                $found[] = sprintf('строка %d: ${%s}', $number + 1, trim($expression));
            }
        }

        return $found;
    }

    public function test_the_chat_page_inserts_user_text_escaped(): void
    {
        $template = (string) file_get_contents(resource_path('views/chat.blade.php'));

        $this->assertSame([], $this->unescapedInterpolations($template), 'В chat.blade.php пользовательский текст попадает в разметку без экранирования.');
    }

    public function test_the_shared_conversation_page_inserts_user_text_escaped(): void
    {
        $template = (string) file_get_contents(resource_path('views/shared/show.blade.php'));

        $this->assertSame([], $this->unescapedInterpolations($template));
    }

    public function test_the_scanner_itself_catches_the_original_mistake(): void
    {
        $line = 'info.innerHTML = `<span>${item.original_name}</span>`;';

        $this->assertNotSame([], $this->unescapedInterpolations($line));
    }
}
