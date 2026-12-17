<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\Contracts\KnowsTheAssortment;
use App\Services\Agent\AgentService;
use App\Services\Agent\TypoCorrector;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeAssortment;
use Tests\TestCase;

/**
 * Опечатка в месяце или служебном слове не должна менять смысл вопроса молча.
 *
 * Живые случаи: «Амид4 за нобярь» считался за 90 дней, «топ 10 крупных посташиков» отвечался товарами.
 */
final class TypoCorrectorTest extends TestCase
{
    private function corrected(string $question, ?FakeAssortment $assortment = null): string
    {
        return (new TypoCorrector($assortment ?? new FakeAssortment))->correct($question)['text'];
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function typos(): array
    {
        return [
            'перестановка в месяце' => ['Амид4 за нобярь', 'Амид4 за ноябрь'],
            'пропущенная буква' => ['выручка за отябрь', 'выручка за октябрь'],
            'лишняя буква' => ['выручка за сентяюрь', 'выручка за сентябрь'],
            'предложный падеж' => ['в авгусе', 'в августе'],
            'две ошибки в поставщиках' => ['топ 10 крупных посташиков', 'топ 10 крупных поставщиков'],
            'одна ошибка в поставщиках' => ['сколько поставшиков', 'сколько поставщиков'],
            'магазин' => ['в магазене амид4', 'в магазине амид4'],
            'категории' => ['остатки по котегориям', 'остатки по категориям'],
            'возвраты' => ['сколько вазвратов', 'сколько возвратов'],
            'списания' => ['спсиания за ноябрь', 'списания за ноябрь'],
            'перестановка важнее замены' => ['закупик за ноябрь', 'закупки за ноябрь'],
            'заглавная буква сохраняется' => ['Нобярь по сети', 'Ноябрь по сети'],
        ];
    }

    #[DataProvider('typos')]
    public function test_a_mistyped_word_is_corrected(string $question, string $expected): void
    {
        $this->assertSame($expected, $this->corrected($question));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function realWords(): array
    {
        return [
            'поставки — не поставщики' => ['поставки за ноябрь'],
            'поставками' => ['что с поставками'],
            'описания — не списания' => ['описания товаров'],
            'закуски — не закупки' => ['закуски за октябрь'],
            'прилагательные' => ['списанные товары и магазинные продажи'],
            'продал — не продаж' => ['кто продал больше всех'],
            'карта и марка — не месяц' => ['карта клиента и марка товара'],
            'остались' => ['остались ли остатки'],
            'название в кавычках' => ['конфеты «Нобярь»'],
            'латиница и цифры' => ['amid9 CHEM-00001'],
            'короткое слово' => ['прошлый меяц'],
        ];
    }

    #[DataProvider('realWords')]
    public function test_a_real_word_is_left_as_written(string $question): void
    {
        $this->assertSame($question, $this->corrected($question));
    }

    public function test_a_word_that_starts_product_names_is_left_as_written(): void
    {
        $assortment = new FakeAssortment(names: ['Шоколад Нобярь 90 г']);

        $this->assertSame('выручка нобярь', $this->corrected('выручка нобярь', $assortment));
    }

    public function test_nothing_is_corrected_when_the_assortment_cannot_be_asked(): void
    {
        $this->assertSame('за нобярь', $this->corrected('за нобярь', FakeAssortment::unavailable()));
    }

    public function test_the_note_says_how_each_word_was_understood(): void
    {
        $result = (new TypoCorrector(new FakeAssortment))->correct('посташиков за нобярь');

        $this->assertSame('Понял «посташиков» как «поставщиков», «нобярь» как «ноябрь».', TypoCorrector::note($result['corrections']));
        $this->assertSame('', TypoCorrector::note([]));
    }

    public function test_both_answer_paths_say_how_the_word_was_understood(): void
    {
        $this->app->instance(KnowsTheAssortment::class, new FakeAssortment);
        $agent = $this->app->make(AgentService::class);
        $question = 'почему покупатели уходят без покупки в нобяре';

        $this->assertStringStartsWith('Понял «нобяре» как «ноябре».', $agent->processQuery($question)->content);

        $streamed = '';

        foreach ($agent->streamQuery($question) as $event) {
            $this->assertStringNotContainsString("\r\n", $event);
            if (preg_match('/^event: token\ndata: (.*)\n\n$/s', $event, $match) === 1) {
                $streamed .= json_decode($match[1], true)['token'];
            }
        }

        $this->assertStringStartsWith('Понял «нобяре» как «ноябре».', $streamed);
        $this->assertSame(1, substr_count($streamed, 'Понял «'));
    }
}
