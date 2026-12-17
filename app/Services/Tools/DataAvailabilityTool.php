<?php

declare(strict_types=1);

namespace App\Services\Tools;

use App\Contracts\DescribesTheAgent;
use App\Contracts\RequiresDataSource;
use App\Contracts\ToolInterface;
use App\DTO\ToolCallDefinition;
use App\Models\User;
use App\Services\Analytics\DataFreshnessProbe;
use App\Services\Analytics\MartOrigin;
use App\Services\Data\ClickHouseHealthCheck;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Что агент может ответить прямо сейчас и на каких данных.
 *
 * Вопросы «что ты умеешь», «какие данные у тебя есть», «за какой период»,
 * «почему ты не можешь ответить» — самые частые в первые минуты работы
 * с агентом и при каждом сбое источника. До появления этого инструмента
 * на них отвечать было нечем: описание витрины живёт в describe_data,
 * а он сам требует работающей витрины, поэтому именно в тот момент,
 * когда объяснение нужнее всего, оно и было недоступно.
 *
 * Инструмент намеренно не обращается ни к витрине, ни к 1С за данными:
 * он лишь спрашивает у самих инструментов, доступен ли их источник, и
 * показывает глубину загруженных данных. Поэтому он работает всегда —
 * и отвечает на вопрос «почему нет ответа» вместо молчания.
 */
final class DataAvailabilityTool extends BaseTool implements DescribesTheAgent
{
    /**
     * Право на чат: инструмент не отдаёт ни одной строки учётных данных,
     * только состояние источников и перечень доступных самому пользователю
     * возможностей. Ограничивать его правом на модуль означало бы оставить
     * без объяснения ровно те роли, у которых меньше всего доступа.
     *
     * Но сведения об устройстве данных — число строк, глубина истории, метка базы 1С —
     * отдаются только тому, у кого есть право на аналитику (DATA-003, QA-002): остальным
     * достаточно «данные загружены по <дата>».
     */
    protected string $permission = 'chat.query';

    public function __construct(
        private readonly ClickHouseHealthCheck $health,
        private readonly DataFreshnessProbe $freshness,
        private readonly MartOrigin $origin,
    ) {}

    public function definition(): ToolCallDefinition
    {
        return new ToolCallDefinition(
            name: 'data_availability',
            description: 'Что агент умеет и какими данными располагает прямо сейчас: список доступных '
                .'пользователю инструментов, состояние источников (витрина, 1С), глубина загруженных '
                .'данных и границы возможностей. Вызывай его на вопросы О САМОМ АГЕНТЕ: «что ты умеешь», '
                .'«какие данные у тебя есть», «за какой период есть данные», «насколько свежие данные», '
                .'«почему ты не можешь ответить», а также перед отказом — чтобы назвать причину точно. '
                // Инструмент оказался слишком заманчивым первым шагом: модель
                // начинала с него любой вопрос, тратила круг вызовов и до
                // данных не доходила — «самый дорогой товар» заканчивался
                // перечнем возможностей и ответом «данные не найдены».
                .'НЕ вызывай его для вопросов о товарах, остатках, продажах, заказах и ценах: '
                .'на них отвечают инструменты данных, и начинать с проверки возможностей незачем. '
                .'Работает даже когда источники недоступны.',
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'include_tools' => [
                        'type' => 'boolean',
                        'description' => 'Перечислить доступные пользователю инструменты (по умолчанию да).',
                    ],
                ],
                'required' => [],
            ],
            requireAuth: true,
            requiredPermissions: ['chat.query'],
            // Числа здесь — счётчики строк, отставание в днях и границы дат:
            // это описание охвата, а не показатели. Требовать их дословного
            // воспроизведения значило бы отвергать разумные ответы.
            returnsAuthoritativeNumbers: false,
        );
    }

    public function execute(array $arguments, ?User $user = null): array
    {
        $includeTools = ! array_key_exists('include_tools', $arguments)
            || (bool) $arguments['include_tools'];

        $detailed = $this->mayReadSourceDetails($user);

        $data = [
            'sources' => $detailed ? $this->sources() : $this->limitedSources(),
            'capabilities' => [
                'read_only' => true,
                'notes' => [
                    'Агент только читает данные: изменить, добавить или удалить что-либо в 1С '
                        .'и в витрине он не может — таких инструментов у него нет.',
                    'Все цифры берутся из результатов инструментов. Арифметику выполняет '
                        .'приложение через инструмент calculate, а не модель.',
                    'Данные витрины появляются из ночной выгрузки 1С, поэтому сегодняшний день '
                        .'обычно загружен не полностью.',
                ],
            ],
        ];

        if (! $detailed) {
            $data['detail_level'] = 'limited';
            $data['capabilities']['notes'][] = 'Подробные сведения об источниках (объём данных, глубина истории, база 1С) '
                .'пользователю с этим доступом не показываются: назови только дату, по которую загружены данные.';
        }

        if ($includeTools) {
            $data['available_tools'] = $this->toolsFor($user);
        }

        if ($user !== null) {
            $data['user'] = [
                'name' => $user->name,
                'roles' => $user->roles->pluck('name')->all(),
            ];
        }

        return $this->success($data, 'Состояние источников и доступные возможности');
    }

    /**
     * Есть ли у пользователя право на аналитику: только оно открывает объём и происхождение данных.
     */
    private function mayReadSourceDetails(?User $user): bool
    {
        return $user !== null && $user->can('module.analytics');
    }

    /**
     * Состояние источников для пользователя без права на аналитику: доступна ли витрина и по какую дату она загружена.
     * Ни числа строк, ни начала истории, ни метки базы 1С, ни адресов.
     *
     * @return array<string, mixed>
     */
    private function limitedSources(): array
    {
        $available = $this->health->isAvailable();
        $through = $available ? ($this->freshness->probe()['sales_last_date'] ?? null) : null;

        return [
            'data_mart' => [
                'name' => 'Витрина данных',
                'available' => $available,
                'loaded_through' => $through,
                'comment' => match (true) {
                    ! $available => 'Витрина недоступна: аналитические вопросы сейчас ответить нельзя. Это сбой '
                        .'источника, а не отсутствие данных — придумывать цифры вместо ответа нельзя.',
                    $through !== null => 'Данные загружены по '.Carbon::parse($through)->format('d.m.Y').'.',
                    default => 'Дата последней загрузки данных неизвестна.',
                },
            ],
        ];
    }

    /**
     * Состояние источников данных.
     *
     * @return array<string, mixed>
     */
    private function sources(): array
    {
        $available = $this->health->isAvailable();

        // Глубину данных спрашиваем только у живой витрины: зонд сам вернёт
        // «недоступна», но лишний запрос к упавшему источнику стоит таймаута
        // ровно в тот момент, когда пользователь ждёт объяснения.
        $freshness = $available ? $this->freshness->probe() : null;

        return [
            'data_mart' => [
                'name' => 'Витрина ClickHouse (аналитика: продажи, остатки, заказы, номенклатура)',
                'available' => $available,
                'sales_first_date' => $freshness['sales_first_date'] ?? null,
                'sales_last_date' => $freshness['sales_last_date'] ?? null,
                'sales_rows' => $freshness['sales_rows'] ?? null,
                'stock_updated_at' => $freshness['stock_updated_at'] ?? null,
                // Дата, на которую остатки действительны, — не то же, что время
                // их загрузки: остатки, загруженные утром, описывают вчерашний вечер.
                'stock_balance_date' => $freshness['stock_balance_date'] ?? null,
                'lag_days' => $freshness['lag_days'] ?? null,
                'comment' => $available
                    ? 'Аналитические вопросы (динамика, разрезы, ABC, аномалии) доступны в пределах '
                        .'загруженного периода.'
                    : 'Витрина недоступна: аналитические вопросы сейчас ответить нельзя. Это сбой '
                        .'источника, а не отсутствие данных — придумывать цифры вместо ответа нельзя.',
            ],
            'one_c' => [
                'name' => $this->origin->sourceLabel().' (остатки, номенклатура, заказы, продажи по отделам)',
                // Какая именно 1С подключена и из какой наполнена витрина.
                //
                // «Какими данными располагаешь» — вопрос в том числе и об
                // этом: витрина является копией, и по её числам не видно,
                // какой базе они принадлежат. Совпадение адресов здесь
                // называется прямо, потому что спросили именно про данные,
                // а не про выручку: в обычном ответе то же самое
                // оговаривается только при расхождении.
                // Названия баз, а не адреса: хост и порт сервера читателю чата ни к чему,
                // а модель пересказывает всё, что ей отдали.
                'connected_base' => $this->baseLabel($this->origin->activeBaseUrl()),
                'mart_loaded_from' => $this->baseLabel($this->origin->recorded()['base_url'] ?? null),
                'mart_loaded_at' => $this->origin->recorded()['finished_at'] ?? null,
                'mart_matches_connection' => $this->origin->recorded() === null
                    ? null
                    : ! $this->origin->mismatched(),
                // Состояние 1С не выясняется отдельным запросом: инструменты,
                // работающие на ней, сами объявляют доступность источника,
                // и ниже перечислено, какие из них сейчас работают.
                'comment' => 'Доступность проверяется по каждому инструменту 1С отдельно — '
                    .'см. source_available в списке инструментов.',
            ],
        ];
    }

    /**
     * Инструменты, доступные пользователю, с состоянием их источника.
     *
     * Перечень строится по реестру, а не по выписанному списку: новый
     * инструмент появляется здесь сам, и ответ «что ты умеешь» не расходится
     * с тем, что агент действительно может.
     *
     * @return list<array<string, mixed>>
     */
    private function toolsFor(?User $user): array
    {
        $tools = [];

        // Реестр берётся из контейнера в момент вызова, а не в конструкторе:
        // сам инструмент создаётся внутри сборки реестра, и зависимость
        // в конструкторе замкнула бы её на себя.
        foreach (app(ToolRegistry::class)->getAuthorizedTools($user) as $tool) {
            $definition = $tool->definition();

            $tools[] = [
                'name' => $definition->name,
                'description' => $this->firstSentence($definition->description),
                'source_available' => $this->sourceReachable($tool),
            ];
        }

        return $tools;
    }

    /**
     * Доступен ли источник инструмента.
     *
     * Сбой проверки означает «недоступен». Этот инструмент существует ровно
     * для того, чтобы отвечать при упавших источниках, и падать вместе с ними
     * ему нельзя: исключение из проверки доступности 1С отменяло весь отчёт
     * о состоянии — и пользователь оставался без объяснения.
     */
    private function sourceReachable(ToolInterface $tool): bool
    {
        if (! $tool instanceof RequiresDataSource) {
            return true;
        }

        try {
            return $tool->dataSourceAvailable();
        } catch (\Throwable $e) {
            Log::warning('Data source availability check failed inside data_availability', [
                'tool' => $tool->definition()->name,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Первая фраза описания: полное описание написано для модели и в ответе
     * пользователю превратилось бы в стену инструкций.
     */
    private function baseLabel(?string $base): ?string
    {
        return $base === null || $base === '' ? null : $this->origin->labelOf($base);
    }

    private function firstSentence(string $description): string
    {
        $trimmed = preg_split('/(?<=[.!?])\s+/u', trim($description), 2)[0] ?? $description;

        return mb_substr($trimmed, 0, 200);
    }
}
