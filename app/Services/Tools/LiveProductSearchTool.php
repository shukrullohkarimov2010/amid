<?php

declare(strict_types=1);

namespace App\Services\Tools;

use App\Contracts\RequiresGroundedText;
use App\Contracts\SearchesTheSqlSource;
use App\DTO\ToolCallDefinition;
use App\Models\OneCSetting;
use App\Models\User;
use App\Services\Data\ExchangeMapping;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Поиск товара прямо в подключённой SQL-базе — в реальном времени.
 *
 * Зачем он нужен помимо search_nomenclature. Тот ищет в витрине, а витрина
 * наполняется ночной выгрузкой и содержит восемь полей: артикул,
 * наименование, категорию, единицу, цену, активность. Всё остальное,
 * что завела 1С, туда не попадает вовсе, и товар, созданный сегодня утром,
 * до завтрашней ночи для витрины не существует.
 *
 * Этот инструмент отвечает на два вопроса, на которые витрина ответить
 * не может: «что в базе ПРЯМО СЕЙЧАС» и «что там есть ЕЩЁ, кроме
 * перенесённых полей».
 *
 * ## Почему модель по-прежнему не пишет SQL
 *
 * База может быть любой, и заранее описать её белым списком, как витрину
 * в AnalyticsSchema, нельзя. Ответ в том, что белый список берётся
 * из самой базы: имена таблицы и колонок читаются из information_schema
 * и потому заведомо существуют. Модель передаёт одну строку — то, что
 * ищет пользователь, — и эта строка уходит связанным параметром.
 *
 * Имя таблицы модель тоже не выбирает: оно берётся из соответствия
 * (config/one-c-exchange.php), которое настраивает человек и которое
 * сверяется с настоящей схемой перед выгрузкой.
 *
 * ## Почему запись невозможна
 *
 *  1. Инструменту нечем её выразить: в схеме аргументов нет поля для SQL.
 *  2. Собранный запрос проходит ReadOnlyQueryGuard — тот же сторож,
 *     что и перед витриной.
 *  3. Сеанс СУБД переведён в режим только для чтения (MySQL, PostgreSQL).
 *  4. Учётной записи полагается иметь права только на SELECT.
 */
final class LiveProductSearchTool extends BaseTool implements RequiresGroundedText
{
    /**
     * То же право, что и у поиска по справочнику витрины: инструмент
     * читает тот же справочник товаров, только напрямую из 1С. Давать
     * живому чтению рабочей базы более широкий доступ, чем её же копии,
     * было бы странно — и опаснее: здесь видны все колонки, включая те,
     * что в витрину не переносятся.
     */
    protected string $permission = 'module.nomenclature';

    /** Сколько строк отдаётся по умолчанию. */
    private const DEFAULT_LIMIT = 15;

    /**
     * Мера укорачивания слова до основы — та же, что у разбора предмета
     * вопроса (SubjectResolver). Держать здесь СВОИ числа значило бы
     * завести второе место, где записано одно и то же правило.
     */
    private const MAX_TRIM = 3;

    private const MIN_STEM_LENGTH = 4;

    public function __construct(
        private readonly SearchesTheSqlSource $source,
        private readonly ExchangeMapping $mapping,
    ) {}

    /**
     * Название товара приходит из вопроса и обязано в нём находиться:
     * иначе инструмент найдёт товар, о котором не спрашивали.
     *
     * @return list<string>
     */
    public function groundedTextArguments(): array
    {
        return ['query'];
    }

    public function definition(): ToolCallDefinition
    {
        return new ToolCallDefinition(
            name: 'search_products_live',
            description: 'Поиск товара НАПРЯМУЮ в базе 1С, в реальном времени, со всеми полями, '
                .'которые в ней есть. Отличается от search_nomenclature тем, что читает саму базу, '
                .'а не витрину: видит товары, заведённые сегодня, и поля, которых в витрине нет '
                .'(штрихкод, ссылку, признак группы, любые дополнительные колонки). '
                .'Вызывай его, когда спрашивают о свежих данных («сейчас», «сегодня», «только что '
                .'завели»), о поле, которого нет в витрине, или когда витрина товар не нашла. '
                .'Для обычных вопросов о продажах и остатках используй витрину — она быстрее.',
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'query' => [
                        'type' => 'string',
                        'description' => 'Что искать — ровно так, как назвал пользователь: часть '
                            .'наименования, артикул, штрихкод. Товар, о котором не спрашивали, '
                            .'подставлять сюда нельзя.',
                    ],
                    'limit' => [
                        'type' => 'integer',
                        'description' => 'Сколько строк вернуть. По умолчанию '.self::DEFAULT_LIMIT.'.',
                    ],
                ],
                'required' => ['query'],
            ],
            requireAuth: true,
            requiredPermissions: ['module.nomenclature'],
        );
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    public function execute(array $arguments, ?User $user = null): array
    {
        $needle = trim((string) ($arguments['query'] ?? ''));

        if ($needle === '') {
            return [
                'success' => false,
                'error' => 'invalid_query',
                'message' => 'Не указано, что искать: передайте в query часть названия или артикул.',
            ];
        }

        $settings = OneCSetting::getActive();

        if ($settings === null || ! $settings->hasMysqlConnection()) {
            return [
                'success' => false,
                'error' => 'not_configured',
                'message' => 'Прямое подключение к базе 1С не настроено — его заполняют на странице «1С». '
                    .'Пока его нет, поиск идёт только по витрине.',
            ];
        }

        $table = $this->mapping->tableOf('nomenclature');
        $limit = (int) ($arguments['limit'] ?? self::DEFAULT_LIMIT);

        try {
            $found = $this->searchWithDeclensions($settings, $table, $needle, $limit);
        } catch (Throwable $exception) {
            // Недоступная рабочая база — не повод соврать. Инструмент
            // сообщает об отказе, и агент скажет о нём пользователю
            // вместо того, чтобы выдать пустоту за отсутствие товара.
            Log::warning('Живой поиск в базе 1С не удался', [
                'table' => $table,
                'driver' => $settings->sqlDriver(),
                'error' => $exception->getMessage(),
            ]);

            return [
                'success' => false,
                'error' => 'source_unavailable',
                // Текст исключения (адрес сервера, имя базы, код СУБД) уходит в журнал выше, а не к модели и пользователю.
                'message' => 'База 1С сейчас недоступна для прямого чтения. Повторите попытку позже.',
            ];
        }

        $rows = $found['rows'];

        if ($rows === []) {
            return [
                'success' => true,
                'data' => [
                    'summary' => sprintf('В базе 1С нет товаров, содержащих «%s».', $needle),
                    'source' => 'Прямое чтение базы 1С, '.$this->driverLabel($settings),
                    'table' => $table,
                    'searched_columns' => $found['searched'],
                    'rows' => [],
                    'found' => 0,
                ],
            ];
        }

        return [
            'success' => true,
            'data' => [
                // Итог стоит первой строкой намеренно: обрезка результата
                // для модели бьёт по хвосту, и вывод не должен оказаться
                // в отрезанной части.
                'summary' => sprintf(
                    'В базе 1С найдено товаров по запросу «%s»: %d. Данные прочитаны сейчас, а не из витрины.',
                    $needle,
                    count($rows),
                ),
                'source' => 'Прямое чтение базы 1С, '.$this->driverLabel($settings),
                'read_at' => now()->companyTime()->format('d.m.Y H:i'),
                'table' => $table,
                'columns' => $found['columns'],
                'searched_columns' => $found['searched'],
                'found' => count($rows),
                'rows' => $rows,
            ],
        ];
    }

    /**
     * Искать словом, а при неудаче — укорачивая его до основы.
     *
     * LIKE сравнивает буквы, а не слова, и русские падежи ему неизвестны:
     * «по молоку» не находит «Молоко «Заря Полей»». Живой прогон показал
     * это первым же вопросом, а ответ «в базе нет такого товара» при
     * товаре в базе — худший вид ошибки, он выглядит как сведение.
     *
     * Почему укорачивание идёт постепенно, а не сразу до основы. Первая
     * редакция срезала три буквы разом: «молоку» превращалось в «моло»,
     * и к молоку добавлялся сыр — у него категория «Молочные продукты»,
     * в которой «моло» тоже есть. Точное слово обязано пробоваться первым:
     * нашлось по нему — короче не ищем. Так «молоко» находит молоко,
     * а «молоку» доходит до основы «молок» и находит его же.
     *
     * Укорачивается только ОДИНОЧНОЕ кириллическое слово. Составное
     * название («Аква Лайн») склоняют редко, а обрезав хвост, поиск
     * потерял бы вторую половину имени. Артикулы и штрихкоды не трогаются
     * вовсе — они не склоняются.
     *
     * @return array{columns: list<string>, rows: list<array<string, mixed>>, searched: list<string>}
     */
    private function searchWithDeclensions(OneCSetting $settings, string $table, string $needle, int $limit): array
    {
        $found = $this->source->searchRows($settings, $table, $needle, $limit);

        if ($found['rows'] !== [] || ! $this->isDeclinable($needle)) {
            return $found;
        }

        $length = mb_strlen($needle);

        for ($trim = 1; $trim <= self::MAX_TRIM; $trim++) {
            $stem = mb_substr($needle, 0, $length - $trim);

            if (mb_strlen($stem) < self::MIN_STEM_LENGTH) {
                break;
            }

            $attempt = $this->source->searchRows($settings, $table, $stem, $limit);

            if ($attempt['rows'] !== []) {
                return $attempt;
            }
        }

        return $found;
    }

    /** Склоняемое ли это слово: одно, кириллическое и достаточно длинное. */
    private function isDeclinable(string $needle): bool
    {
        return preg_match('/\s/u', $needle) !== 1
            && preg_match('/^\p{Cyrillic}+$/u', $needle) === 1
            && mb_strlen($needle) > self::MIN_STEM_LENGTH;
    }

    private function driverLabel(OneCSetting $settings): string
    {
        return OneCSetting::SQL_DRIVERS[$settings->sqlDriver()] ?? $settings->sqlDriver();
    }
}
