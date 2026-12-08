<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\DTO\Agent\ResolvedSubject;
use App\Services\Agent\SubjectResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeAssortment;
use Tests\TestCase;

/**
 * Товарную группу называют не так, как она записана в справочнике.
 *
 * «Продажи алкоголя» не находили «Алкогольную продукцию»: слово и название
 * расходятся на четыре знака, а предел окончания при отборе строгий — это
 * защита от «заморожены деньги → Замороженные продукты». Названная группа
 * при этом не отвергалась, а молча пропадала, и ответ о выручке всего магазина
 * выдавался за продажи алкоголя.
 */
class ColloquialCategoryNamesTest extends TestCase
{
    private SubjectResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();

        $this->resolver = new SubjectResolver(new FakeAssortment(
            names: ['Лимонад «Аква Лайн» 0,33 л'],
            categories: [
                'Алкогольная продукция',
                'Табачная продукция',
                'Кондитерские изделия',
                'Замороженные продукты',
                'Молочные продукты',
                'Мясо и птица',
                'Гигиена и красота',
            ],
        ));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function colloquial(): array
    {
        return [
            'алкоголь' => ['продажи алкоголя за месяц', 'Алкогольная продукция'],
            'алкоголь в именительном' => ['как продаётся алкоголь', 'Алкогольная продукция'],
            'табак' => ['сколько продали табака', 'Табачная продукция'],
            'сигареты' => ['выручка по сигаретам', 'Табачная продукция'],
            'сладости' => ['выручка сладостей', 'Кондитерские изделия'],
            'молочка' => ['как продаётся молочка', 'Молочные продукты'],
            'заморозка' => ['выручка по заморозке', 'Замороженные продукты'],
            'косметика' => ['продажи косметики', 'Гигиена и красота'],
        ];
    }

    #[DataProvider('colloquial')]
    public function test_a_colloquial_name_finds_its_category(string $question, string $category): void
    {
        $subject = $this->resolver->resolve($question);

        $this->assertNotNull($subject, "Группа не найдена в «{$question}».");
        $this->assertSame(ResolvedSubject::IN_CATEGORY, $subject->source);
        $this->assertSame($category, $subject->term);
    }

    public function test_the_strict_ending_still_protects_against_a_wrong_group(): void
    {
        // Слово о деньгах не должно превращаться в «Замороженные продукты».
        $subject = $this->resolver->resolve('на какую сумму заморожены деньги');

        $this->assertTrue($subject === null || $subject->term !== 'Замороженные продукты');
    }

    public function test_an_alias_does_not_fire_without_a_matching_category(): void
    {
        $resolver = new SubjectResolver(new FakeAssortment(names: ['Лимонад «Аква Лайн» 0,33 л'], categories: ['Бакалея']));

        $subject = $resolver->resolve('продажи алкоголя');

        $this->assertTrue($subject === null || ! $subject->isCategory());
    }
}
