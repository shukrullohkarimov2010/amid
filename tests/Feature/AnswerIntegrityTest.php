<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\ToolInterface;
use App\DTO\ToolCall;
use App\Services\Tools\KnowledgeBaseTool;
use App\Services\Tools\PivotQueryTool;
use App\Services\Verification\NameDistortionChecker;
use App\Services\Verification\SourceCitationChecker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Два вида выдумки, которые проходили все числовые проверки.
 *
 * Наблюдались в одном ответе на вопрос о закупках: цифры сошлись с витриной
 * до копейки, а вместе с ними пришли ссылка на несуществующий документ
 * и марка «Славика» вместо «Славица».
 */
class AnswerIntegrityTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  array<string, mixed>  $result
     */
    private function toolCall(string $name, array $result): ToolCall
    {
        return new ToolCall('c1', $name, [], $result);
    }

    /**
     * @return array<string, ToolInterface>
     */
    private function registry(): array
    {
        return [
            'run_pivot_query' => app(PivotQueryTool::class),
            'search_knowledge_base' => app(KnowledgeBaseTool::class),
        ];
    }

    // ----- Ссылки на документы -------------------------------------------

    /**
     * @return array<string, array{string}>
     */
    public static function citations(): array
    {
        return [
            'по данным базы знаний' => ['По данным базы знаний (документ: ABC/XYZ-анализ), группу A нужно поддерживать.'],
            'согласно регламенту' => ['Согласно регламенту закупок, позиции группы C выводятся из ассортимента.'],
            'как указано в документе' => ['Как указано в документе о закупках, запас держат на две недели.'],
            'в соответствии с инструкцией' => ['В соответствии с инструкцией по ассортименту, CZ подлежит пересмотру.'],
        ];
    }

    #[DataProvider('citations')]
    public function test_a_citation_without_a_document_source_is_flagged(string $answer): void
    {
        $checker = new SourceCitationChecker;

        // Инструмент витрины документов не возвращает — сослаться не на что.
        $found = $checker->findUnsupportedCitations(
            $answer,
            [$this->toolCall('run_pivot_query', ['success' => true, 'data' => ['rows' => [['revenue' => 100.0]]]])],
            $this->registry(),
        );

        $this->assertNotEmpty($found, "Ссылка на документ без источника не отмечена: {$answer}");
    }

    public function test_a_citation_backed_by_the_knowledge_base_passes(): void
    {
        $checker = new SourceCitationChecker;

        $found = $checker->findUnsupportedCitations(
            'По данным базы знаний (документ: Политика закупок), группу A держат в наличии.',
            [$this->toolCall('search_knowledge_base', [
                'success' => true,
                'data' => ['documents' => [['title' => 'Политика закупок']]],
            ])],
            $this->registry(),
        );

        $this->assertSame([], $found);
    }

    /**
     * Успешный вызов с пустым результатом ссылку не оправдывает:
     * сослаться по-прежнему не на что.
     */
    public function test_an_empty_knowledge_base_does_not_justify_a_citation(): void
    {
        $checker = new SourceCitationChecker;

        $found = $checker->findUnsupportedCitations(
            'Согласно регламенту, товары группы C выводятся.',
            [$this->toolCall('search_knowledge_base', ['success' => true, 'data' => ['documents' => []]])],
            $this->registry(),
        );

        $this->assertNotEmpty($found);
    }

    /**
     * Сноска об источнике данных дописывается кодом и ссылкой на документ
     * не является — запрещать её значило бы блокировать каждый ответ.
     */
    public function test_the_data_source_footer_is_not_a_citation(): void
    {
        $checker = new SourceCitationChecker;

        $found = $checker->findUnsupportedCitations(
            "Выручка составила 1 000 000 ₽.\n\n---\n*Источник данных:* 1С",
            [$this->toolCall('run_pivot_query', ['success' => true, 'data' => ['rows' => [['revenue' => 1000000.0]]]])],
            $this->registry(),
        );

        $this->assertSame([], $found);
    }

    // ----- Искажение названий --------------------------------------------

    public function test_a_one_letter_distortion_is_caught(): void
    {
        $checker = new NameDistortionChecker;

        $distorted = $checker->findDistorted(
            'Лидер продаж — Масло подсолнечное «Славика» 5 кг.',
            [$this->toolCall('run_pivot_query', [
                'success' => true,
                'data' => ['rows' => [['product_name' => 'Масло подсолнечное «Славица» 5 кг']]],
            ])],
        );

        $this->assertArrayHasKey('Славика', $distorted);
        $this->assertSame('Славица', $distorted['Славика']);
    }

    /**
     * Прогон 03.10.2026: «картофель фри «Заморозь» 1 кг» в ответе стал «Заморья» —
     * три правки, и порог в две пропускал чужое имя марки.
     */
    public function test_a_three_edit_distortion_of_a_long_name_is_caught(): void
    {
        $distorted = (new NameDistortionChecker)->findDistorted(
            'Вместе с лимонадом берут картофель фри «Заморья» 1 кг.',
            [$this->toolCall('basket_analysis', [
                'success' => true,
                'data' => ['pairs' => [['product_name' => 'Картофель фри «Заморозь» 1 кг']]],
            ])],
        );

        $this->assertSame(['Заморья' => 'Заморозь'], $distorted);
    }

    public function test_short_names_stay_on_the_strict_threshold(): void
    {
        $distorted = (new NameDistortionChecker)->findDistorted(
            'Лидер — «Купец».',
            [$this->toolCall('run_pivot_query', [
                'success' => true,
                'data' => ['rows' => [['product_name' => 'Пиво «Купаж»']]],
            ])],
        );

        $this->assertSame([], $distorted, 'Короткие названия на трёх правках превращаются в любые другие.');
    }

    public function test_an_exact_name_passes(): void
    {
        $checker = new NameDistortionChecker;

        $distorted = $checker->findDistorted(
            'Лидер продаж — Масло подсолнечное «Славица» 5 кг.',
            [$this->toolCall('run_pivot_query', [
                'success' => true,
                'data' => ['rows' => [['product_name' => 'Масло подсолнечное «Славица» 5 кг']]],
            ])],
        );

        $this->assertSame([], $distorted);
    }

    /**
     * Склонение — не искажение.
     *
     * Живой прогон: на вопрос «что порекомендуешь, чтобы выросли продажи»
     * ответ был заблокирован целиком, потому что модель написала «в
     * „Гипермаркете Краснодар"» — правильную русскую фразу в предложном
     * падеже. Пользователь увидел пустоту вместо ответа.
     *
     * @return array<string, array{string, string}>
     */
    public static function declensions(): array
    {
        return [
            'предложный падеж' => ['Выручка выше в «Гипермаркете Краснодар».', 'Гипермаркет Краснодар'],
            'родительный падеж' => ['Половина выручки «Гипермаркета Север».', 'Гипермаркет Север'],
            'творительный падеж' => ['Между «Сладким Миром» и прочими.', 'Сладкий Мир'],
            'множественное число' => ['Продажи «Гипермаркетов Север» выросли.', 'Гипермаркет Север'],
        ];
    }

    #[DataProvider('declensions')]
    public function test_a_declined_name_is_not_a_distortion(string $answer, string $known): void
    {
        $distorted = (new NameDistortionChecker)->findDistorted(
            $answer,
            [$this->toolCall('run_pivot_query', [
                'success' => true,
                'data' => ['rows' => [['warehouse' => $known, 'revenue' => 100.0]]],
            ])],
        );

        $this->assertSame([], $distorted, "Склонение принято за искажение: {$answer}");
    }

    /**
     * И обратное: подмена согласной внутри основы остаётся искажением,
     * сколько бы она ни походила на падеж.
     *
     * @return array<string, array{string, string}>
     */
    public static function realDistortions(): array
    {
        return [
            'согласная в основе' => ['Марка «Славика».', 'Славица'],
            'подмена в конце' => ['Напиток «Аква Лайм».', 'Аква Лайн'],
            'подмена в начале' => ['Магазин «Пипермаркет Север».', 'Гипермаркет Север'],
        ];
    }

    #[DataProvider('realDistortions')]
    public function test_a_swapped_letter_is_still_caught(string $answer, string $known): void
    {
        $distorted = (new NameDistortionChecker)->findDistorted(
            $answer,
            [$this->toolCall('run_pivot_query', [
                'success' => true,
                'data' => ['rows' => [['product_name' => "Товар «{$known}» 1 л"]]],
            ])],
        );

        $this->assertNotEmpty($distorted, "Искажение пропущено: {$answer}");
    }

    /**
     * Разряды числа в названии различием не считаются.
     *
     * Живой вопрос «какие товары залежались»: в данных «Язык п\к говяжий 5435  АмидФуд», в ответе «5 435», и ответ
     * целиком заменялся словами «У меня нет данных по этому запросу».
     */
    public function test_digit_grouping_inside_a_name_is_not_a_distortion(): void
    {
        $known = [$this->toolCall('inventory_analytics', [
            'success' => true,
            'data' => ['items' => [
                ['product_name' => 'Язык п\\к говяжий 5435  АмидФуд'],
                ['product_name' => 'Мясной Рулет Амид food говяжий 5421'],
            ]],
        ])];

        $checker = new NameDistortionChecker;

        $this->assertSame([], $checker->findDistorted(
            "Залежались «Язык п\\к говяжий 5 435 АмидФуд» и «Мясной Рулет Амид food говяжий 5\u{00A0}421».",
            $known,
        ));

        // Кавычки внутри названия и пробелы вокруг них.
        $quoted = [$this->toolCall('inventory_analytics', [
            'success' => true,
            'data' => ['items' => [['product_name' => 'Торт"А" Браво 26 груша']]],
        ])];
        $this->assertSame([], $checker->findDistorted('Залежался «Торт "А" Браво 26 груша».', $quoted));

        // Настоящая подмена цифры по-прежнему ловится.
        $this->assertNotEmpty($checker->findDistorted('Залежался «Мясной Рулет Амид food говяжий 5 431».', $known));
    }

    /**
     * Регистр различием не считается: спор о заглавной букве заблокировал бы
     * верные ответы.
     */
    public function test_case_differences_are_not_distortions(): void
    {
        $checker = new NameDistortionChecker;

        $distorted = $checker->findDistorted(
            'Продавалось «СЛАВИЦА».',
            [$this->toolCall('run_pivot_query', [
                'success' => true,
                'data' => ['rows' => [['product_name' => 'Масло «Славица» 5 кг']]],
            ])],
        );

        $this->assertSame([], $distorted);
    }

    /**
     * Совсем другое название искажением не считается: оно может быть взято
     * из вопроса пользователя, и угадывать здесь опаснее, чем пропустить.
     */
    public function test_an_unrelated_quoted_name_is_left_alone(): void
    {
        $checker = new NameDistortionChecker;

        $distorted = $checker->findDistorted(
            'Категория «Бакалея» показала рост.',
            [$this->toolCall('run_pivot_query', [
                'success' => true,
                'data' => ['rows' => [['product_name' => 'Масло «Славица» 5 кг']]],
            ])],
        );

        $this->assertSame([], $distorted);
    }

    /**
     * Регрессия: экранирование при сериализации не должно выглядеть
     * искажением. JSON превращал «ж/б» в «ж\/б», расстояние правки
     * оказывалось равным единице, и верное название марки блокировало ответ.
     */
    public function test_json_escaping_is_not_mistaken_for_a_distortion(): void
    {
        $checker = new NameDistortionChecker;

        $distorted = $checker->findDistorted(
            'Кандидат на вывод — «Лимонад Вишня 0,33 л ж/б».',
            [$this->toolCall('abc_xyz_analysis', [
                'success' => true,
                'data' => ['items' => [['item' => 'Лимонад Вишня 0,33 л ж/б', 'value' => 41000.0]]],
            ])],
        );

        $this->assertSame([], $distorted);
    }

    /**
     * Без названий в данных сравнивать не с чем — проверка молчит.
     */
    public function test_it_stays_silent_without_names_in_the_data(): void
    {
        $checker = new NameDistortionChecker;

        $distorted = $checker->findDistorted(
            'Выручка «Славика» составила 100 ₽.',
            [$this->toolCall('run_pivot_query', ['success' => true, 'data' => ['totals' => ['revenue' => 100.0]]])],
        );

        $this->assertSame([], $distorted);
    }
}
