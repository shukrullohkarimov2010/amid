<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\ChatMessage;
use App\Models\QueryLog;
use App\Services\Agent\SubjectResolver;
use Illuminate\Console\Command;
use Throwable;

/**
 * Слова, которые молча превращаются в отбор по марке.
 *
 * Самый тихий класс ошибок в этой системе: обиходное слово совпадает
 * с настоящей маркой, разбор принимает его за предмет вопроса, и ответ
 * приходит по чужому товару — с настоящими числами и без единого признака
 * подмены. За одну сессию так вскрылись четыре случая: «продукты» находило
 * марку «Продукт №1» (топ магазина занижался в 12 раз), «день» из «денег» —
 * «Свежий День», «друг» из «других» — корма «Лучший Друг», «пути» из
 * «в пути» — рыбу «Путина».
 *
 * По самому справочнику марку от обиходного слова отличить НЕЛЬЗЯ —
 * это проверено, а не предположено: разброс по категориям у «продукт»
 * и «лимонад» одинаков (по одной категории), у безобидного «сыр» их три.
 * Свойство это языковое, а не табличное, и вывести его из номенклатуры
 * не получится ни одним правилом.
 *
 * Поэтому команда ничего не решает за человека. Она берёт слова, про
 * которые уже известно, что они обиходные, и слова, которые люди
 * действительно печатали, и проверяет ПОВЕДЕНИЕМ: превращается ли слово
 * в отбор по наименованию. Что с этим делать — решает читатель отчёта.
 */
final class AuditBrandCollisions extends Command
{
    protected $signature = 'analytics:brand-collisions
        {--json : Машиночитаемый отчёт}';

    protected $description = 'Найти слова из речи, которые разбор принимает за марку товара';

    /** Короткие слова разбор и так не берёт в предметы. */
    private const MIN_WORD_LENGTH = 4;

    /** Сколько слов из журнала брать: отчёт для чтения человеком. */
    private const MAX_WORDS = 400;

    public function handle(SubjectResolver $subjects): int
    {
        $candidates = $this->candidates();

        if ($candidates === []) {
            $this->warn('Слов для проверки не набралось: журнал пуст и словарь недоступен.');

            return self::SUCCESS;
        }

        $found = [];

        foreach ($candidates as $word => $sources) {
            try {
                // Без исключений намеренно: проверяется само слово, а не то,
                // как оно ведёт себя внутри конкретного вопроса. Слово,
                // опасное в одиночку, опасно и в любой фразе, где рядом
                // не оказалось предмета получше.
                $subject = $subjects->resolve($word);
            } catch (Throwable) {
                continue;
            }

            if ($subject === null || $subject->isCategory()) {
                continue;
            }

            $found[] = [
                'word' => $word,
                'matches_as' => $subject->term,
                'products' => $subject->matches,
                'sources' => implode(', ', array_keys($sources)),
            ];
        }

        usort($found, static fn (array $a, array $b): int => $b['products'] <=> $a['products']);

        return $this->report($found, count($candidates));
    }

    /**
     * Слова-кандидаты и откуда каждое взялось.
     *
     * Два источника, и оба нужны. Словарь обиходных слов системы — то,
     * про что уже известно, что оно из речи, а не с полки. Журнал вопросов
     * и переписка — то, что люди печатают на самом деле; он важнее, но
     * поначалу пуст и наполняется работой.
     *
     * @return array<string, array<string, true>>
     */
    private function candidates(): array
    {
        $candidates = [];

        foreach (SubjectResolver::ordinaryWords() as $word) {
            if (mb_strlen($word) >= self::MIN_WORD_LENGTH) {
                $candidates[mb_strtolower($word)]['словарь'] = true;
            }
        }

        foreach ($this->questionsFromJournal() as $question) {
            foreach ($this->words($question) as $word) {
                $candidates[$word]['журнал'] = true;

                if (count($candidates) >= self::MAX_WORDS) {
                    return $candidates;
                }
            }
        }

        return $candidates;
    }

    /**
     * @return list<string>
     */
    private function questionsFromJournal(): array
    {
        $questions = [];

        try {
            $questions = QueryLog::query()
                ->latest()
                ->limit(500)
                ->pluck('query')
                ->all();
        } catch (Throwable) {
            // Журнала может не быть — миграция не выполнена. Это не повод
            // не проверить словарь.
        }

        try {
            $questions = array_merge($questions, ChatMessage::query()
                ->where('role', 'user')
                ->latest()
                ->limit(500)
                ->pluck('content')
                ->all());
        } catch (Throwable) {
            // То же самое.
        }

        return array_values(array_filter(array_map(
            static fn ($one): string => is_string($one) ? $one : '',
            $questions,
        )));
    }

    /**
     * @return list<string>
     */
    private function words(string $question): array
    {
        $words = preg_split('/[^\p{L}]+/u', mb_strtolower($question), -1, PREG_SPLIT_NO_EMPTY);

        return array_values(array_filter(
            $words === false ? [] : $words,
            static fn (string $word): bool => mb_strlen($word) >= self::MIN_WORD_LENGTH,
        ));
    }

    /**
     * @param  list<array{word: string, matches_as: string, products: int, sources: string}>  $found
     */
    private function report(array $found, int $checked): int
    {
        if ($this->option('json')) {
            $this->line((string) json_encode([
                'checked' => $checked,
                'collisions' => $found,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        $this->newLine();
        $this->line("Проверено слов: {$checked}.");

        if ($found === []) {
            $this->info('Совпадений с марками нет: ни одно проверенное слово не становится отбором по наименованию.');

            return self::SUCCESS;
        }

        $this->newLine();
        $this->warn(sprintf('Слов, превращающихся в отбор по марке: %d', count($found)));
        $this->newLine();

        $this->table(
            ['Слово', 'Находит', 'Товаров', 'Откуда'],
            array_map(
                static fn (array $one): array => [
                    $one['word'],
                    $one['matches_as'],
                    $one['products'],
                    $one['sources'],
                ],
                $found,
            ),
        );

        $this->newLine();
        $this->line('Каждое слово из отчёта — кандидат, а не приговор: «лимонад» тоже находит товары,');
        $this->line('и это верно. Решает читатель. Подтверждённые обиходные слова добавляются');
        $this->line('в SubjectResolver::EXACT_STOPWORDS — словом целиком, а не основой, иначе');
        $this->line('вместе с обиходным значением пропадёт и настоящая марка.');

        // Ненулевой код намеренно не возвращается: найденное совпадение —
        // повод посмотреть, а не признак поломки. Красная команда в расписании
        // приучает не смотреть в её отчёт.
        return self::SUCCESS;
    }
}
