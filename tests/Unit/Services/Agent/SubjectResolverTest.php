<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\DTO\Agent\ResolvedSubject;
use App\Services\Agent\SubjectResolver;
use Tests\Support\FakeAssortment;
use Tests\TestCase;

/**
 * Предмет вопроса определяется по справочнику витрины.
 *
 * Прежний разбор искал его по месту в предложении и на живой формулировке
 * давал в фильтр целую фразу — «напитков прежде чем купить какой то лимонад
 * обрашают». Такой строки нет ни в одном наименовании, инструмент честно
 * возвращал ноль позиций, и агент отвечал «продаж нет» при полной полке.
 *
 * Здесь проверяется, что решает наличие слова в данных, а не оборот речи:
 * опечатка в служебном слове, лишние слова вокруг и падеж перестают влиять
 * на исход.
 */
class SubjectResolverTest extends TestCase
{
    private SubjectResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resolver = new SubjectResolver(new FakeAssortment);
    }

    public function test_it_finds_a_product_word_among_noise(): void
    {
        $subject = $this->resolver->resolve(
            'на что покупатели прежде чем купить какой то лимонад обрашают внимание',
        );

        $this->assertNotNull($subject);
        $this->assertSame('лимонад', $subject->term);
        $this->assertSame(ResolvedSubject::IN_PRODUCT_NAME, $subject->source);
    }

    /**
     * Падеж — главная причина пустых ответов: подстроки «лимонада»
     * в наименовании «Лимонад «Аква Лайн» 0,33 л» нет.
     */
    public function test_it_strips_a_case_ending_to_find_the_word(): void
    {
        $subject = $this->resolver->resolve('что берут вместе с лимонадом');

        $this->assertNotNull($subject);
        $this->assertSame('лимонад', $subject->term);
    }

    /**
     * Слова из вопроса может не быть в наименованиях, зато оно может быть
     * названием категории. Категория возвращается в написании витрины:
     * фильтр по ней требует совпадения целиком.
     */
    public function test_it_falls_back_to_a_category(): void
    {
        $subject = $this->resolver->resolve('что покупают из напитков');

        $this->assertNotNull($subject);
        $this->assertTrue($subject->isCategory());
        $this->assertSame('Напитки безалкогольные', $subject->term);
    }

    /**
     * Названы и товар, и категория. Берётся слово, найденное целиком:
     * оно названо пользователем прямо, а не восстановлено обрезкой окончания.
     */
    public function test_the_word_found_whole_wins(): void
    {
        $subject = $this->resolver->resolve('покупатели напитков берут какой то лимонад');

        $this->assertNotNull($subject);
        $this->assertSame('лимонад', $subject->term);
    }

    /**
     * Основа ищется с начала слова, а не в любом его месте.
     *
     * «Дел» встречается внутри «изделия», и вопрос «как дела с продажами»
     * молча сужался до кондитерских изделий — ответ уверенный и не о том,
     * о чём спросили. То же с «сок» внутри «высокий».
     */
    public function test_a_stem_is_not_found_in_the_middle_of_another_word(): void
    {
        $resolver = new SubjectResolver(new FakeAssortment(
            names: ['Печенье песочное «Сладкий Мир» 90 г', 'Изделие кондитерское «Сладкий Мир»'],
            categories: ['Кондитерские изделия'],
        ));

        $this->assertNull($resolver->resolve('как дела с продажами'));
    }

    /**
     * Ненайденное слово не подменяется похожим: подмена товарной группы даёт
     * ответ про другой товар, внешне неотличимый от правильного.
     */
    public function test_it_does_not_invent_a_subject(): void
    {
        $this->assertNull($this->resolver->resolve('что берут вместе с вувузелой'));
        $this->assertTrue($this->resolver->namesSomething('что берут вместе с вувузелой'));
    }

    /**
     * Вопрос без товарной группы отличается от вопроса с ненайденной группой:
     * в первом случае разбор всего ассортимента законен, во втором — нет.
     */
    public function test_it_reports_a_question_without_a_group(): void
    {
        $this->assertFalse($this->resolver->namesSomething('на что смотрят покупатели'));
    }

    /**
     * Слова, израсходованные вопросом как названия свойств, товаром быть
     * не могут — хотя «вкус» и встречается в наименованиях.
     */
    public function test_it_ignores_words_already_spent_on_attributes(): void
    {
        $resolver = new SubjectResolver(new FakeAssortment(
            names: ['Лимонад со вкусом лимона 0,5 л', 'Вода со вкусом малины 0,5 л', 'Сок со вкусом яблока 1 л'],
            categories: ['Напитки безалкогольные'],
        ));

        $this->assertSame('вкус', $resolver->resolve('на что смотрят — на вкус или на объём')?->term);
        $this->assertNull($resolver->resolve('на что смотрят — на вкус или на объём', ['вкус', 'объём']));
    }

    /**
     * Недоступная витрина — не «товара нет». Проверить слово не по чему,
     * и резольвер отказывается отвечать, а не подставляет непроверенное.
     */
    public function test_an_unreachable_assortment_resolves_to_nothing(): void
    {
        $resolver = new SubjectResolver(FakeAssortment::unavailable());

        $this->assertNull($resolver->resolve('что берут вместе с лимонадом'));
    }

    /**
     * Код артикула — заявка на конкретный товар, а не слово для поиска.
     *
     * Пользователь пишет код не так, как он лежит в витрине: без дефиса
     * и без ведущих нулей. «CHEM001» и «CHEM-00001» не совпадают как
     * строки, хотя это один и тот же артикул.
     */
    public function test_a_sku_shaped_code_resolves_to_the_real_article(): void
    {
        $subject = $this->resolver->resolve('сколько chem001 на складе');

        $this->assertNotNull($subject);
        $this->assertTrue($subject->isSku());
        $this->assertSame('CHEM-00001', $subject->term);
        $this->assertSame('sku', $subject->filterColumn());
        $this->assertSame('eq', $subject->filterOperator());
    }

    /**
     * Заявленный, но не найденный код не даёт резольверу подставить взамен
     * первое похожее слово вопроса.
     *
     * Это и есть суть дефекта: «сколько CHEM001 в резерве и сколько
     * в пути» на живой витрине находило подстроку «пути» в марке «Путина»
     * и отвечало про рыбу вместо запаса по артикулу. Код обязан либо
     * найтись, либо привести к «ничего», а не уступить слову рядом.
     */
    public function test_an_unmatched_sku_does_not_fall_back_to_a_nearby_word(): void
    {
        $resolver = new SubjectResolver(new FakeAssortment(
            names: ['Икра красная «Путина» 200 г', 'Скумбрия «Путина» слабосолёная'],
            categories: ['Рыба и морепродукты'],
            skus: ['CHEM-00001'],
        ));

        $this->assertNull($resolver->resolve('сколько chem999 в резерве и сколько в пути'));
    }

    /**
     * Слово «пути» из оборота «в пути» не подменяет предмет вопроса
     * маркой «Путина», даже без единого артикула в вопросе.
     *
     * «Путина» и «пути» делят три первые буквы («пут»), и блокировка
     * префиксом заблокировала бы марку целиком, включая прямое упоминание
     * «путина». Блокируется только слово «пути» целиком.
     */
    public function test_the_transit_idiom_does_not_shadow_a_real_brand(): void
    {
        $resolver = new SubjectResolver(new FakeAssortment(
            names: [
                'Икра красная «Путина» 200 г',
                'Скумбрия «Путина» слабосолёная',
                'Креветки «Путина» охлаждённая',
            ],
            categories: ['Рыба и морепродукты'],
        ));

        $this->assertNull($resolver->resolve('сколько молока в резерве и сколько в пути'));

        // А прямое упоминание марки по-прежнему находится.
        $subject = $resolver->resolve('сколько продали путина за месяц');
        $this->assertNotNull($subject);
        $this->assertSame('путина', $subject->term);
    }

    /**
     * missingSku() различает три исхода: код не назван, назван и найден,
     * назван и не найден. Первые два дают null, третий — сам код.
     */
    public function test_missing_sku_reports_only_a_named_but_absent_code(): void
    {
        $this->assertNull($this->resolver->missingSku('сколько молока на складе'));
        $this->assertNull($this->resolver->missingSku('сколько CHEM001 на складе'));
        $this->assertSame('CHEM999', $this->resolver->missingSku('сколько CHEM999 на складе'));
    }

    /**
     * Недоступная витрина не даёт missingSku() заявить «такого артикула
     * нет» — проверить код не по чему.
     */
    public function test_missing_sku_is_silent_when_the_assortment_is_unreachable(): void
    {
        $resolver = new SubjectResolver(FakeAssortment::unavailable());

        $this->assertNull($resolver->missingSku('сколько CHEM001 на складе'));
    }

    /**
     * «Остаток кока-колы»: формы «колы» в наименованиях нет, и основа укорачивалась до «кол», под которую
     * в живом справочнике попадали 65 наименований «Колос» рядом с 50 колами (а «вод» — водка рядом
     * с водой). Сначала пробуется форма того же слова — «кола», а «сыра» по-прежнему находит «сыр», а не «сырок».
     */
    public function test_a_short_word_tries_another_ending_before_shrinking_to_three_letters(): void
    {
        $resolver = new SubjectResolver(new FakeAssortment(names: [
            'Кола «Родник Плюс» 5 л', 'Кола «Бодрость» 1 л', 'Кола «Криница» 0,5 л',
            'Хлеб «Колос» нарезной', 'Батон «Колос» 400 г', 'Сушки «Колос» 200 г',
            'Сыр «Российский» 200 г', 'Сыр «Гауда» 300 г', 'Сыр «Тильзитер» 250 г',
            'Сырок глазированный «Мишка» 40 г', 'Сырок творожный «Б.Ю.» 45 г', 'Сырок ванильный «Простоквашино» 40 г',
        ]));

        $this->assertSame('кола', $resolver->resolve('остаток колы')?->term);
        $this->assertSame('сыр', $resolver->resolve('остаток сыра')?->term);
    }
}
