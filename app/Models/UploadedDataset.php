<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\Uploads\DatasetSchemaBuilder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Файл, загруженный пользователем как источник для чата.
 *
 * @property int $id
 * @property int $user_id
 * @property string $original_name
 * @property string $extension
 * @property "tabular"|"document" $kind
 * @property "processing"|"ready"|"failed" $status
 * @property string|null $error_message
 * @property string $storage_path
 * @property int $size_bytes
 * @property string|null $clickhouse_table
 * @property string|null $sheet_name
 * @property int|null $row_count
 * @property list<array{name: string, label: string, type: string}>|null $columns
 * @property string|null $rag_category
 * @property bool $is_active
 * @property Carbon|null $expires_at
 * @property array<string, mixed>|null $report
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class UploadedDataset extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'original_name',
        'extension',
        'kind',
        'status',
        'error_message',
        'storage_path',
        'size_bytes',
        'clickhouse_table',
        'sheet_name',
        'row_count',
        'columns',
        'rag_category',
        'is_active',
        'expires_at',
        'report',
    ];

    protected function casts(): array
    {
        return [
            'columns' => 'array',
            'report' => 'array',
            'is_active' => 'boolean',
            'size_bytes' => 'integer',
            'row_count' => 'integer',
            'expires_at' => 'datetime',
        ];
    }

    /** Срок хранения таблицы вышел: данные ещё могут лежать в витрине, но пользоваться ими нельзя. */
    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isTabular(): bool
    {
        return $this->kind === 'tabular';
    }

    public function isDocument(): bool
    {
        return $this->kind === 'document';
    }

    public function isReady(): bool
    {
        return $this->status === 'ready';
    }

    /**
     * Имена столбцов, найденных при разборе, — единственный белый список,
     * который DatasetQueryTool согласится подставить в запрос.
     *
     * @return list<string>
     */
    public function columnNames(): array
    {
        return array_map(
            static fn (array $column): string => (string) $column['name'],
            $this->columns ?? [],
        );
    }

    /**
     * Настоящее имя столбца — по имени ИЛИ по человеческой подписи.
     *
     * Модель нередко подставляет в запрос заголовок из своего же описания
     * («Выручка»), а не техническое имя («vyruchka»), хотя оба стоят
     * в подсказке рядом. Отклонять это как незнакомое имя формально верно
     * и практически вредно: маленькая модель не всегда переспрашивает
     * после отказа и оставляет вопрос без ответа там, где он был понятен.
     * Подпись — то же самое реальное значение из файла, что и имя,
     * а не выдумка модели, поэтому принять её так же безопасно.
     */
    public function resolveColumnName(string $reference): ?string
    {
        $needle = mb_strtolower(trim($reference));

        foreach ($this->columns ?? [] as $column) {
            if (mb_strtolower((string) $column['name']) === $needle
                || mb_strtolower((string) $column['label']) === $needle) {
                return (string) $column['name'];
            }
        }

        return $this->resolveLooselyNamedColumn($needle);
    }

    /**
     * Английские слова, которыми модель называет столбцы, и русские корни их подписей.
     *
     * Найдено живым прогоном: на файле с подписью «Выручка» девятимиллиардная
     * модель присылала `revenue`, получала отказ со списком настоящих столбцов
     * и повторяла тот же `revenue`, пока ходы не кончались. Ответ при этом
     * строился из образца строк — то есть из чужих чисел.
     *
     * @var array<string, list<string>>
     */
    private const COLUMN_SYNONYMS = [
        'revenue' => ['выруч', 'продаж', 'оборот'],
        'sales' => ['выруч', 'продаж'],
        'turnover' => ['оборот', 'выруч'],
        'quantity' => ['количеств', 'колво', 'штук'],
        'qty' => ['количеств', 'колво', 'штук'],
        'units' => ['количеств', 'штук'],
        'margin' => ['марж', 'прибыл'],
        'profit' => ['прибыл', 'марж'],
        'cost' => ['себестоим'],
        'date' => ['дат'],
        'day' => ['дат', 'день'],
        'category' => ['категор'],
        'product' => ['товар', 'номенклатур', 'наименован'],
        'item' => ['товар', 'номенклатур', 'наименован'],
        'sku' => ['артикул'],
        'store' => ['склад', 'магазин', 'торгов'],
        'shop' => ['склад', 'магазин', 'торгов'],
        'warehouse' => ['склад', 'магазин'],
        'price' => ['цен'],
        'customer' => ['клиент', 'покупател'],
        'client' => ['клиент', 'покупател'],
        'department' => ['отдел'],
        // По-русски те же слова, что не совпадают с подписью: магазин в файле — «Склад».
        'магазин' => ['склад', 'магазин', 'торгов'],
        'точка' => ['склад', 'магазин', 'торгов'],
        'филиал' => ['склад', 'магазин', 'торгов'],
        'продажи' => ['выруч', 'продаж'],
    ];

    /**
     * «Магазины», «магазина» — тот же ключ, что «магазин».
     *
     * @return list<string>|null
     */
    private function stemsOfInflectedWord(string $word): ?array
    {
        foreach (self::COLUMN_SYNONYMS as $key => $stems) {
            if (mb_strlen((string) $key) >= 6 && preg_match('/^\p{Cyrillic}/u', (string) $key) === 1 && str_starts_with($word, (string) $key)) {
                return $stems;
            }
        }

        return null;
    }

    /**
     * Столбец по приблизительному названию — только когда он ОДИН.
     *
     * Порядок строгий: сначала то же имя без знаков препинания и регистра,
     * затем начало подписи («Выручка» → «Выручка, руб»), затем английский
     * синоним. На каждом шаге подходящий столбец должен быть единственным:
     * при двух кандидатах («Сумма» и «Сумма скидки») угадывание подставило бы
     * чужой показатель вместо отказа, а ответ про другой столбец неотличим
     * от верного.
     */
    private function resolveLooselyNamedColumn(string $needle): ?string
    {
        $squash = static fn (string $text): string => (string) preg_replace(
            '/[^\p{L}\p{N}]+/u',
            '',
            str_replace('ё', 'е', mb_strtolower($text)),
        );

        $wanted = $squash($needle);

        if ($wanted === '') {
            return null;
        }

        $columns = $this->columns ?? [];

        $same = array_values(array_filter($columns, static fn (array $c): bool => $squash((string) $c['name']) === $wanted
            || $squash((string) $c['label']) === $wanted));

        if (count($same) === 1) {
            return (string) $same[0]['name'];
        }

        // Короче трёх знаков начало подписи ничего не доказывает.
        $starting = mb_strlen($wanted) < 3
            ? []
            : array_values(array_filter($columns, static fn (array $c): bool => str_starts_with($squash((string) $c['label']), $wanted)));

        if (count($starting) === 1) {
            return (string) $starting[0]['name'];
        }

        foreach (preg_split('/[^\p{L}\p{N}]+/u', $needle, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            $stems = self::COLUMN_SYNONYMS[$word] ?? $this->stemsOfInflectedWord($word);

            if ($stems === null) {
                continue;
            }

            $matching = array_values(array_filter($columns, static function (array $c) use ($stems, $squash): bool {
                $label = $squash((string) $c['label']);

                foreach ($stems as $stem) {
                    if (str_contains($label, $stem)) {
                        return true;
                    }
                }

                return false;
            }));

            if (count($matching) === 1) {
                return (string) $matching[0]['name'];
            }
        }

        // Слово, набранное вперемешку латиницей и кириллицей («kolichestво»): в латинице оно то же, что имя столбца.
        $folded = $this->foldToLatin($wanted);
        $sameInLatin = array_values(array_filter($columns, fn (array $c): bool => $this->foldToLatin($squash((string) $c['name'])) === $folded
            || $this->foldToLatin($squash((string) $c['label'])) === $folded));

        if (count($sameInLatin) === 1) {
            return (string) $sameInLatin[0]['name'];
        }

        // Опечатка в одну букву, в том числе латинская среди кириллицы («Вырuчка»): единственный
        // столбец на расстоянии одной правки. Живой прогон: такой отказ закончился ответом
        // «Источник данных временно недоступен» на вопрос, на который файл отвечал.
        if (mb_strlen($wanted) >= 5) {
            $near = array_values(array_filter($columns, static fn (array $c): bool => self::withinOneEdit($squash((string) $c['label']), $wanted)
                || self::withinOneEdit($squash((string) $c['name']), $wanted)));

            if (count($near) === 1) {
                return (string) $near[0]['name'];
            }
        }

        return null;
    }

    /** Слово латиницей по той же таблице, по которой имена столбцов строились из подписей. */
    private function foldToLatin(string $word): string
    {
        return strtr(mb_strtolower($word), DatasetSchemaBuilder::TRANSLIT);
    }

    /**
     * Различаются ли строки не больше чем одной буквой: заменой, вставкой или пропуском.
     */
    private static function withinOneEdit(string $first, string $second): bool
    {
        if ($first === $second) {
            return true;
        }

        $a = preg_split('//u', $first, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $b = preg_split('//u', $second, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if (abs(count($a) - count($b)) > 1) {
            return false;
        }

        $i = 0;

        while ($i < count($a) && $i < count($b) && $a[$i] === $b[$i]) {
            $i++;
        }

        return match (true) {
            count($a) === count($b) => array_slice($a, $i + 1) === array_slice($b, $i + 1),
            count($a) > count($b) => array_slice($a, $i + 1) === array_slice($b, $i),
            default => array_slice($a, $i) === array_slice($b, $i + 1),
        };
    }
}
