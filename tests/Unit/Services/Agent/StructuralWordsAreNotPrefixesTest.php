<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\Services\Agent\IntentClassifier;
use App\Services\Agent\QueryPlanner;
use App\Services\Agent\SubjectResolver;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\PeriodResolver;
use ReflectionClass;
use Tests\Support\FakeAssortment;
use Tests\Support\FakeDepartments;
use Tests\TestCase;

/**
 * Служебное слово не должно быть коротким.
 *
 * Список служебных слов собирается из ключей словаря показателей и разрезов
 * и передаётся разбору предмета как исключения — а сверяются они НАЧАЛОМ
 * слова. Предлог, попавший в этот список, вычёркивает из справочника всё,
 * что с него начинается.
 *
 * Так и случилось: ключ «на какую сумму продали» добавлен ради вопроса
 * «на какую сумму продали за месяц», а вместе с ним в исключения попал
 * предлог «на» — и разом исчезли «напитки», «наценка» и всё прочее на эти
 * две буквы. Вопрос «какие это напитки» перестал находить предмет и остался
 * без плана; упало шесть тестов, к словарю показателей отношения не имевших.
 *
 * Предел в три буквы — тот же, что и у слов вопроса в разборе предмета.
 */
final class StructuralWordsAreNotPrefixesTest extends TestCase
{
    private function planner(): QueryPlanner
    {
        return new QueryPlanner(
            new IntentClassifier,
            new SubjectResolver(new FakeAssortment),
            new AnalyticsSchema,
            new PeriodResolver,
            new FakeDepartments,
        );
    }

    /**
     * @return list<string>
     */
    private function structuralWords(): array
    {
        $planner = $this->planner();
        $method = (new ReflectionClass($planner))->getMethod('structuralWords');
        $method->setAccessible(true);

        /** @var list<string> */
        return $method->invoke($planner);
    }

    public function test_no_structural_word_is_shorter_than_three_letters(): void
    {
        $short = array_values(array_filter(
            $this->structuralWords(),
            static fn (string $word): bool => mb_strlen($word) < 3,
        ));

        $this->assertSame(
            [],
            $short,
            'короткие служебные слова вычёркивают предмет вопроса по началу: '.implode(', ', $short),
        );
    }

    /**
     * Слова, которые обязаны оставаться предметом вопроса.
     *
     * Каждое начинается с распространённого предлога или союза, и попадание
     * такого предлога в исключения делает их ненаходимыми.
     *
     * @return array<string, array{string}>
     */
    public static function subjectsThatStartWithAPreposition(): array
    {
        return [
            'напитки' => ['какие это напитки'],
            'молоко' => ['сколько стоит молоко'],
            'соки' => ['как продаётся сок'],
        ];
    }

    /**
     * @dataProvider subjectsThatStartWithAPreposition
     */
    public function test_the_subject_is_still_found(string $question): void
    {
        $this->assertNotNull(
            $this->planner()->plan($question),
            "«{$question}» остался без плана: предмет вопроса не нашёлся",
        );
    }
}
