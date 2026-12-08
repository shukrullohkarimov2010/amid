<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\DTO\Agent\ResolvedSubject;
use App\Services\Agent\SubjectResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeAssortment;
use Tests\TestCase;

/**
 * Падежная форма товара ищется основой, а не своей формой.
 *
 * «Сколько продали молока за 30 дней» отбирало наименования со словом «молока» целиком («Стакан молока Милки Сплеш»,
 * 21 тыс.) вместо молока («Молоко …», сотни тысяч): форма «молока» стоит в 48 наименованиях справочника, «молок» — в 403.
 * Именительный падеж («молоко») находил молоко, родительный — нет.
 */
final class ProductSubjectStemTest extends TestCase
{
    private SubjectResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();

        $this->resolver = new SubjectResolver(new FakeAssortment(
            names: [
                'Молоко «Простоквашино» 3,2% 0,9 л',
                'Молоко «Домик в деревне» 2,5% 1 л',
                'Молоко ультрапастеризованное «Луговое» 1 л',
                'Конфеты Стакан молока Милки Сплеш 12 г',
                'Драже Стакан молока Милки 20 г',
                'Батончик Стакан молока Милки 30 г',
                'Колбаса вареная «Докторская» 400 г',
                'Колбаса копченая «Сервелат» 300 г',
                'Колбаса «Молочная» 450 г',
                'Сухарики со вкусом колбасы 40 г',
                'Хлеб «Бородинский» 400 г',
                'Хлеб белый нарезной 500 г',
                'Хлеб ржаной 300 г',
                'Масло сливочное 82% 180 г',
                'Масло подсолнечное 1 л',
                'Масло оливковое 0,5 л',
                'Сыр «Российский» 200 г',
                'Сыр «Гауда» 200 г',
                'Сыр плавленый 90 г',
                'Сырок глазированный 45 г',
                'Сыра кусок «Пармезан» 100 г',
                'Сыра кусок «Эдам» 100 г',
                'Сыра кусок «Гауда» 100 г',
                'Вода питьевая 1,5 л',
                'Вода минеральная 0,5 л',
                'Вода газированная 1 л',
                'Родниковой воды набор 5 л',
                'Родниковой воды набор 10 л',
                'Родниковой воды набор 19 л',
                'Сахар-песок 1 кг',
                'Сахар рафинад 500 г',
                'Сахар тростниковый 1 кг',
                'Яйцо куриное С1 10 шт',
                'Яйцо перепелиное 20 шт',
                'Яйца столовые С0 10 шт',
                'Печенье сахарное 200 г',
                'Печенье овсяное 300 г',
                'Печенье «Юбилейное» 112 г',
                'Печень говяжья 1 кг',
                'Простоквашино кефир 1 л',
            ],
            categories: [],
            categoryOfStem: [],
        ));
    }

    /**
     * @return array<string, array{string, string}> вопрос → ожидаемая основа отбора
     */
    public static function caseFormsOfProducts(): array
    {
        return [
            'молока' => ['сколько продали молока за последние 30 дней', 'молок'],
            'молоко' => ['сколько продали молоко за последние 30 дней', 'молоко'],
            'молоком' => ['что с молоком', 'молок'],
            'молоку' => ['что по молоку', 'молок'],
            'молоке' => ['что в молоке', 'молок'],
            'колбасы' => ['выручка колбасы', 'колбас'],
            'колбасой' => ['что с колбасой', 'колбас'],
            'хлеба' => ['продажи хлеба', 'хлеб'],
            'масла' => ['остатки масла', 'масл'],
            'сахара' => ['остатки сахара', 'сахар'],
            'сыра' => ['сколько продали сыра', 'сыр'],
            'воды' => ['сколько продали воды', 'вода'],
            'яиц' => ['сколько продали яиц', 'яйц'],
            'печенья' => ['сколько продали печенья', 'печенье'],
        ];
    }

    #[DataProvider('caseFormsOfProducts')]
    public function test_a_case_form_resolves_to_the_product_family_like_the_nominative(string $question, string $term): void
    {
        $subject = $this->resolver->resolve($question);

        $this->assertNotNull($subject, $question);
        $this->assertSame(ResolvedSubject::IN_PRODUCT_NAME, $subject->source, $question);
        $this->assertSame($term, $subject->term, $question);
    }

    public function test_the_genitive_of_milk_no_longer_picks_the_candy_named_after_a_glass_of_milk(): void
    {
        $genitive = $this->resolver->resolve('сколько продали молока');
        $nominative = $this->resolver->resolve('сколько продали молоко');

        $this->assertNotNull($genitive);
        $this->assertNotNull($nominative);
        $this->assertNotSame('молока', $genitive->term);
        $this->assertStringStartsWith($genitive->term, $nominative->term);
    }

    public function test_a_stem_is_never_cut_into_a_different_word(): void
    {
        // «Печенья» без «я» — «печень»: отбор нашёл бы говяжью печень вместо печенья.
        $this->assertSame('печенье', $this->resolver->resolve('сколько продали печенья')?->term);
    }

    public function test_a_brand_and_a_pack_size_stay_with_the_case_form(): void
    {
        $subject = $this->resolver->resolve('сколько продали молока Простоквашино 0,9 л');

        $this->assertNotNull($subject);
        $this->assertContains('простоквашино', [$subject->term, ...$subject->extraTerms]);
        $this->assertContains('молок', [$subject->term, ...$subject->extraTerms]);
        $this->assertContains('0,9л', $subject->extraTerms);
    }

    public function test_a_brand_ending_like_a_case_form_keeps_its_own_form(): void
    {
        $resolver = new SubjectResolver(new FakeAssortment(
            names: ['Чипсы «Лента» 50 г', 'Сухарики «Лента» 40 г', 'Орешки «Лента» 100 г', 'Молоко «Простоквашино» 1 л'],
            categories: [],
            categoryOfStem: [],
        ));

        $this->assertSame('лента', $resolver->resolve('сколько продали лента')?->term);
    }

    public function test_a_nominative_word_keeps_its_own_form(): void
    {
        foreach (['сколько продали молоко' => 'молоко', 'сколько продали хлеб' => 'хлеб', 'сколько продали колбасу' => 'колбас'] as $question => $term) {
            $this->assertSame($term, $this->resolver->resolve($question)?->term, $question);
        }
    }
}
