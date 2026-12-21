<?php

declare(strict_types=1);

namespace Tests\Unit\Services\SqlChat;

use App\Services\SqlChat\ClarificationReview;
use App\Services\SqlChat\Contracts\SqlResult;
use App\Services\SqlChat\GapLog;
use App\Services\SqlChat\RefusalReview;
use App\Services\SqlChat\SqlPlanner;
use App\Services\SqlChat\SqlPlanRequest;
use App\Services\SqlChat\SqlRun;
use App\Services\SqlChat\SqlRunLoop;
use Generator;
use Tests\Support\SqlChat\FakeSqlCatalog;
use Tests\Support\SqlChat\FakeSqlExecutor;
use Tests\Support\SqlChat\FakeSqlValidator;
use Tests\Support\SqlChat\ScriptedLlm;
use Tests\TestCase;

/**
 * Отказ «нет данных» и уточнение проверяет код: отказ с признаком из названия превращается в запрос, настоящий отказ остаётся и
 * называет, что есть; уточнение с почти равными числами не показывается; журнал пробелов пишет одну строку JSON на случай.
 */
final class DialogueReviewTest extends TestCase
{
    private const NOVEMBER = ['start' => '2026-11-01', 'end' => '2026-11-30', 'named' => 'ноябрь 2026'];

    private function refusal(string $reason = 'Такого поля в данных нет.'): string
    {
        return (string) json_encode(['interpretation' => 'Нужен признак.', 'sql' => null, 'refusal' => ['kind' => 'no_data', 'reason' => $reason]], JSON_UNESCAPED_UNICODE);
    }

    private function query(string $sql): string
    {
        return (string) json_encode(['interpretation' => 'Выручка по магазинам.', 'sql' => $sql, 'period' => self::NOVEMBER, 'lead' => 'Бренд выделен из названия.'], JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param  list<string>  $options
     * @param  list<string>  $sql
     */
    private function clarification(array $options, array $sql = []): string
    {
        return (string) json_encode(['interpretation' => 'Нужно уточнить.', 'sql' => null, 'clarification' => ['question' => 'Что считать?', 'options' => $options, 'option_sql' => $sql]], JSON_UNESCAPED_UNICODE);
    }

    private function loop(ScriptedLlm $llm, FakeSqlExecutor $executor): SqlRunLoop
    {
        $catalog = new FakeSqlCatalog;
        $validator = new FakeSqlValidator;

        return new SqlRunLoop(new SqlPlanner($llm), $validator, $executor, $catalog, null, null, null, null, null, new RefusalReview($catalog), new ClarificationReview($validator, $executor));
    }

    private function answer(string $question, ScriptedLlm $llm, FakeSqlExecutor $executor, string $hints = ''): SqlRun
    {
        $generator = $this->loop($llm, $executor)->run(new SqlPlanRequest($question, '2026-12-19', 'sales', hints: $hints), null);
        $this->drain($generator);

        return $generator->getReturn();
    }

    /**
     * @param  Generator<int, array<string, string>, mixed, SqlRun>  $generator
     */
    private function drain(Generator $generator): void
    {
        foreach ($generator as $ignored) {
            // этапы нужны только потоку
        }
    }

    private function number(string $name, string $value): SqlResult
    {
        return FakeSqlExecutor::result([$name], ['Float64'], [[$name => $value]]);
    }

    public function test_the_attributes_that_live_in_a_product_name_are_found_in_a_question_by_their_words(): void
    {
        $review = new RefusalReview(new FakeSqlCatalog);

        $this->assertSame(['бренд'], array_keys($review->attributesIn('покажи все бренды газированных напитков')));
        $this->assertSame(['объём'], array_keys($review->attributesIn('сколько продали воды по литражу')));
        $this->assertSame(['вкус'], array_keys($review->attributesIn('какие вкусы чипсов самые ходовые')));
        $this->assertSame(['жирность или крепость'], array_keys($review->attributesIn('какая жирность молока продаётся лучше')));
        $this->assertSame([], $review->attributesIn('покажи выручку по часам суток'));
        $this->assertSame([], $review->attributesIn('сколько продали в каком регионе'));
    }

    public function test_a_refusal_for_an_attribute_in_the_name_goes_back_to_the_model_with_the_columns_and_becomes_a_query(): void
    {
        $llm = new ScriptedLlm([$this->refusal('Отдельного поля бренда в данных нет.'), $this->query("SELECT sum(revenue) AS total FROM sales WHERE date >= '2026-11-01' AND date < '2026-12-01'")]);
        $executor = new FakeSqlExecutor([$this->number('total', '100')]);

        $run = $this->answer('покажи все бренды газированных напитков', $llm, $executor);

        $this->assertTrue($run->hasResult());
        $this->assertCount(2, $llm->calls, 'отказ проверен ровно одним повторным вызовом');
        $second = json_encode($llm->calls[1], JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('Отказ «такого в данных нет» не принят без проверки', $second);
        $this->assertStringContainsString('«бренд» выводится из наименования товара', $second);
        $this->assertStringContainsString('brand, brand_known', $second);
    }

    public function test_a_real_refusal_survives_the_check_after_one_repeat_and_nothing_is_run(): void
    {
        $llm = new ScriptedLlm([$this->refusal('Времени суток в данных нет: у продаж только дата.'), $this->refusal('Проверил sales и checks: есть только дата, часа нет.')]);
        $executor = new FakeSqlExecutor;

        $run = $this->answer('сделай чек-лист по часам продаж', $llm, $executor);

        $this->assertFalse($run->hasResult());
        $this->assertSame('no_data', $run->plan->refusal['kind'] ?? null);
        $this->assertStringContainsString('Проверил sales и checks', $run->plan->refusal['reason'] ?? '');
        $this->assertCount(2, $llm->calls);
        $this->assertSame(['refusal'], $run->reviews);
        $this->assertSame(0, $executor->runs);
        $this->assertStringContainsString('ни признака из наименования, ни представления по теме код не нашёл', json_encode($llm->calls[1], JSON_UNESCAPED_UNICODE));
    }

    public function test_other_refusals_are_not_rechecked(): void
    {
        $llm = new ScriptedLlm([(string) json_encode(['interpretation' => 'Не про данные.', 'sql' => null, 'refusal' => ['kind' => 'out_of_scope', 'reason' => 'Это не про данные сети.']], JSON_UNESCAPED_UNICODE)]);

        $run = $this->answer('расскажи анекдот', $llm, new FakeSqlExecutor);

        $this->assertCount(1, $llm->calls);
        $this->assertSame([], $run->reviews);
    }

    public function test_a_clarification_whose_options_give_nearly_the_same_number_is_not_shown(): void
    {
        $first = "SELECT sum(revenue) AS total FROM sales WHERE date >= '2026-11-01' AND date < '2026-12-01'";
        $second = "SELECT sum(revenue) AS total FROM sales WHERE date >= '2026-11-01' AND date < '2026-12-01' AND store_number IS NOT NULL";
        $llm = new ScriptedLlm([$this->clarification(['Выручка всей сети', 'Выручка только магазинов'], [$first, $second])]);
        $executor = new FakeSqlExecutor([$this->number('total', '1000'), $this->number('total', '1005'), $this->number('total', '1000')]);

        $run = $this->answer('какая выручка', $llm, $executor);

        $this->assertNull($run->plan->clarification, 'варианты различаются меньше чем на 2 %: спрашивать не о чем');
        $this->assertTrue($run->hasResult());
        $this->assertStringContainsString('почти одинаковые числа: показан первый — «Выручка всей сети»', (string) $run->plan->lead);
        $this->assertCount(1, $llm->calls);
    }

    public function test_a_clarification_whose_options_give_different_numbers_stays(): void
    {
        $llm = new ScriptedLlm([$this->clarification(['Выручка', 'Количество'], ["SELECT sum(revenue) AS total FROM sales WHERE date >= '2026-11-01'", "SELECT sum(quantity) AS total FROM sales WHERE date >= '2026-11-01'"])]);
        $executor = new FakeSqlExecutor([$this->number('total', '1000'), $this->number('total', '300')]);

        $run = $this->answer('топ товаров', $llm, $executor);

        $this->assertSame('Что считать?', $run->plan->clarification['question'] ?? null);
        $this->assertFalse($run->hasResult());
    }

    public function test_a_clarification_without_proof_goes_back_once_and_one_option_is_never_shown(): void
    {
        $withoutProof = new ScriptedLlm([$this->clarification(['Выручка', 'Количество']), $this->clarification(['Выручка', 'Количество'])]);
        $alone = new ScriptedLlm([$this->clarification(['Только выручка']), $this->query("SELECT sum(revenue) AS total FROM sales WHERE date >= '2026-11-01' AND date < '2026-12-01'")]);

        $stays = $this->answer('топ товаров', $withoutProof, new FakeSqlExecutor);
        $answered = $this->answer('какая выручка', $alone, new FakeSqlExecutor([$this->number('total', '100')]));

        $this->assertCount(2, $withoutProof->calls);
        $this->assertStringContainsString('добавь option_sql', json_encode($withoutProof->calls[1], JSON_UNESCAPED_UNICODE));
        $this->assertNotNull($stays->plan->clarification, 'не удалось доказать разницу: уточнение остаётся');
        $this->assertTrue($answered->hasResult());
        $this->assertStringContainsString('не переспрашивай', json_encode($alone->calls[1], JSON_UNESCAPED_UNICODE));
    }

    public function test_the_gaps_journal_writes_one_json_line_per_case_without_secrets_and_rotates(): void
    {
        $path = sys_get_temp_dir().'/sqlchat-gaps-'.bin2hex(random_bytes(4)).'.jsonl';
        config(['sqlchat.gaps' => ['enabled' => true, 'path' => $path, 'max_bytes' => 1024, 'keep' => 2]]);

        GapLog::record(GapLog::REFUSAL_AFTER_CHECK, 'сделай чек-лист по часам продаж', 'Часы продаж.', ['reason' => 'нет часа; password=hunter2', 'topic_views' => ['sales']]);
        $first = json_decode((string) file($path)[0], true);

        $this->assertSame('refusal_after_check', $first['class']);
        $this->assertSame('сделай чек-лист по часам продаж', $first['question']);
        $this->assertSame(['sales'], $first['checked']['topic_views']);
        $this->assertStringNotContainsString('hunter2', (string) file_get_contents($path));

        for ($i = 0; $i < 40; $i++) {
            GapLog::record(GapLog::CLARIFICATION, "вопрос {$i}", null, ['options' => [str_repeat('x', 100)]]);
        }

        $this->assertFileExists($path.'.1');
        $this->assertLessThan(4096, filesize($path));
        $this->assertFileDoesNotExist($path.'.3');

        foreach ([$path, $path.'.1', $path.'.2'] as $file) {
            if (is_file($file)) {
                foreach (file($file) as $line) {
                    $this->assertIsArray(json_decode($line, true), 'каждая строка журнала — отдельный JSON');
                }
                unlink($file);
            }
        }
    }
}
