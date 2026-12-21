<?php

declare(strict_types=1);

use Tests\TestCase;

uses(TestCase::class);

/**
 * Каждая фраза, которую SQL-чат пишет пользователю через __(), переведена на английский и таджикский с теми же :подстановками.
 * Иначе англоязычный вопрос получает русские оговорки посреди ответа.
 */
function sqlChatPhrases(): array
{
    $phrases = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path('Services/SqlChat'), FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        preg_match_all("/__\\(\\s*'((?:[^'\\\\]|\\\\.)*)'/u", (string) file_get_contents($file->getPathname()), $matches);

        foreach ($matches[1] as $phrase) {
            $phrases[str_replace("\\'", "'", $phrase)] = $file->getFilename();
        }
    }

    return $phrases;
}

it('translates every user-facing phrase of the sql chat', function (string $language): void {
    $translations = json_decode((string) file_get_contents(base_path("lang/{$language}.json")), true, flags: JSON_THROW_ON_ERROR);
    $missing = [];
    $broken = [];

    foreach (sqlChatPhrases() as $phrase => $file) {
        if (! isset($translations[$phrase])) {
            $missing[] = $file.': '.mb_substr($phrase, 0, 70);

            continue;
        }

        preg_match_all('/:[a-z]+/', $phrase, $source);
        preg_match_all('/:[a-z]+/', $translations[$phrase], $target);
        sort($source[0]);
        sort($target[0]);

        if ($source[0] !== $target[0]) {
            $broken[] = $file.': '.mb_substr($phrase, 0, 70);
        }
    }

    expect($missing)->toBe([])->and($broken)->toBe([]);
})->with(['en', 'tg']);
