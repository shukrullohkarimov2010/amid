<?php

declare(strict_types=1);

namespace App\Services\SqlChat;

use App\Models\User;
use App\Services\Agent\ProductGroups;
use App\Services\Agent\SubjectResolver;
use App\Services\Agent\WarehouseResolver;
use App\Services\Analytics\SqlEscaper;
use App\Services\Authorization\AccessScope;
use App\Services\SqlChat\Contracts\SqlExecutor;
use App\Services\SqlChat\Contracts\SqlValidator;
use App\Support\WordStart;
use Throwable;

/**
 * Подсказка планировщику: что из названного в вопросе уже опознали детерминированные распознаватели проекта.
 *
 * Это подсказка, а не решение: каждое опознанное названо словами «в вопросе упомянуто…», и модель сама сверяет его
 * со смыслом вопроса. Распознаватели ходят в справочники витрины под правами пользователя, поэтому названия, которых
 * роль не видит, в подсказку не попадают. Любой сбой распознавателя — просто отсутствие подсказки: на ответ он не влияет.
 */
final class EntityHints
{
    public function __construct(
        private readonly SubjectResolver $subjects,
        private readonly WarehouseResolver $warehouses,
        private readonly SqlValidator $validator,
        private readonly SqlExecutor $executor,
    ) {}

    /**
     * @return string строки подсказки; пусто, если ничего не опознано
     */
    public function for(string $question, ?User $user): string
    {
        $lines = [];

        foreach (['stores', 'places', 'unknownStore', 'groups', 'categories', 'subject', 'productExamples'] as $part) {
            try {
                $line = AccessScope::runFor($user, fn (): ?string => $this->{$part}($question));
            } catch (Throwable) {
                $line = null;
            }

            if ($line !== null && $line !== '') {
                $lines[] = '- '.$line;
            }
        }

        return implode("\n", $lines);
    }

    private function stores(string $question): ?string
    {
        $names = $this->warehouses->namedIn($question);

        return $names === [] ? null : 'в вопросе упомянуты магазины/склады: '.$this->quoted($names);
    }

    private function places(string $question): ?string
    {
        $place = $this->warehouses->namedByPlace($question);
        $parts = [];

        if ($place['names'] !== []) {
            $parts[] = 'магазины: '.$this->quoted(array_slice($place['names'], 0, 15));
        }

        if ($place['cities'] !== []) {
            $parts[] = 'города: '.$this->quoted($place['cities']);
        }

        if ($place['formats'] !== []) {
            $parts[] = 'форматы: '.$this->quoted($place['formats']);
        }

        return $parts === [] ? null : 'по месту в вопросе подходят '.implode('; ', $parts);
    }

    private function unknownStore(string $question): ?string
    {
        $unknown = $this->warehouses->unknownNumberIn($question);

        if ($unknown === null) {
            return null;
        }

        $similar = $unknown['similar'] === [] ? '' : '; похожие: '.$this->quoted($unknown['similar']);

        return "в вопросе назван номер магазина {$unknown['number']}, такого в справочнике нет{$similar}. Не подставляй другой магазин: спроси или сообщи, что такого нет";
    }

    private function groups(string $question): ?string
    {
        $groups = ProductGroups::namedIn($question);

        if ($groups === []) {
            return null;
        }

        $parts = [];

        foreach ($groups as $group) {
            $categories = $group['categories'];
            $scope = AccessScope::active();
            if ($group['key'] === 'dairy') {
                $query = $this->validator->validate(
                    "SELECT category FROM products GROUP BY category HAVING countIf(match(lowerUTF8(product_name), '^(сыр |сырок |сырки |сыр-|сыр[.]|моцарелл|сулугун|брынз)')) >= 0.9 * count()"
                );
                $cheese = $this->executor->run($query, $scope);
                $categories = array_unique([...$categories, ...array_column($cheese->rows, 'category')]);
            }
            if ($scope->categories !== null) {
                $categories = array_intersect($categories, $scope->categories);
            }
            $parts[] = '«'.$group['title'].'» — товарная группа. Категорий в списке: '.count($categories).'. Полный список: '.$this->quoted($categories);
        }

        return 'слова вопроса называют группы: '.implode('; ', $parts).'. Используй весь список для category IN или NOT IN по смыслу вопроса. Укажи название группы и число категорий в assumptions. Не заменяй список поиском по подстроке';
    }

    /** Названия из того же справочника показывают фактическое написание марки и фасовки. */
    private function productExamples(string $question): ?string
    {
        $terms = array_filter($this->subjects->questionWords($question, ['прогноз', 'спрогноз', 'следующ', 'будущ']), static fn (string $word): bool => mb_strlen($word) >= 4);
        if ($terms === [] || count($terms) > 4) {
            return null;
        }

        // Слова вопроса, которых нет в названиях («продажам», «выручки»), не должны обнулять поиск: выбираются названия с наибольшим числом совпавших слов.
        $matches = array_map(static fn (string $word): string => 'match(lowerUTF8(product_name), '.SqlEscaper::literal(WordStart::pattern(mb_strtolower($word))).')', array_values($terms));
        $query = $this->validator->validate(
            'SELECT DISTINCT product_name, ('.implode(' + ', $matches).') AS matched_words FROM products WHERE ('.implode(' OR ', $matches).') ORDER BY matched_words DESC, product_name LIMIT 40'
        );
        $rows = $this->executor->run($query, AccessScope::active())->rows;
        $top = $rows === [] ? 0 : max(array_map(static fn (array $row): int => (int) $row['matched_words'], $rows));
        $examples = array_slice(array_column(array_filter($rows, static fn (array $row): bool => (int) $row['matched_words'] === $top), 'product_name'), 0, 6);

        return $examples === [] ? null : 'Примеры написания в справочнике (не полный список): '.$this->quoted($examples).'. Используй написание бренда из данных, включая латиницу.';
    }

    private function categories(string $question): ?string
    {
        $categories = $this->subjects->categoriesNamed($question);

        return $categories === [] ? null : 'в вопросе упомянуты категории: '.$this->quoted(array_slice($categories, 0, 10));
    }

    private function subject(string $question): ?string
    {
        $subject = $this->subjects->resolve($question);

        if ($subject === null) {
            return null;
        }

        $where = match ($subject->source) {
            'category' => 'категория',
            'sku' => 'артикул',
            default => 'слово в названиях товаров',
        };

        $matches = $subject->source === 'product_name' && $subject->matches > 0 ? " (названий с ним: {$subject->matches})" : '';

        return "предмет вопроса, скорее всего: «{$subject->term}» — {$where}{$matches}";
    }

    /**
     * @param  list<string>  $names
     */
    private function quoted(array $names): string
    {
        return implode(', ', array_map(static fn (string $name): string => '«'.$name.'»', $names));
    }
}
