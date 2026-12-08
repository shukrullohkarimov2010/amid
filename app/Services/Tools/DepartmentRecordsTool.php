<?php

declare(strict_types=1);

namespace App\Services\Tools;

use App\Contracts\RequiresDataSource;
use App\Contracts\RequiresGroundedText;
use App\DTO\ToolCallDefinition;
use App\Exceptions\OneCUnavailableException;
use App\Models\Department;
use App\Models\User;
use App\Services\Data\OneCService;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

/**
 * Документы и сотрудники подразделения из 1С.
 *
 * Единственная часть учётных данных, до которой агент не доставал вовсе:
 * счета и накладные лежат в Document_Invoices, сотрудники — в
 * Catalog_Employees, и ни один инструмент этих справочников не читал.
 * Вопрос «какие документы по отделу за последнее время» приходилось
 * задавать отдельному чату отдела, о существовании которого пользователь
 * знать не обязан.
 *
 * Остатки и продажи сюда намеренно не заведены, хотя 1С отдаёт их тем же
 * способом: для них есть get_inventory и get_sales с разобранными полями
 * и подсчитанными итогами, а сырая выгрузка OData увела бы модель на
 * заведомо худший путь.
 *
 * Доступ двойной. Право manage_documents отделяет роли, которым документы
 * и кадровые данные положены вообще, а политика ChatAccessPolicy — конкретное
 * подразделение: сотрудник видит своё, администратор любое. Проверка идёт
 * до обращения к 1С, поэтому отказ не раскрывает даже факта наличия записей.
 */
final class DepartmentRecordsTool extends BaseTool implements RequiresDataSource, RequiresGroundedText
{
    protected string $permission = 'manage_documents';

    private const AVAILABILITY_CACHE_KEY = 'one-c:odata-available';

    private const AVAILABILITY_TTL_SECONDS = 60;

    /**
     * Отвечает ли OData 1С.
     *
     * Инструмент читает документы и сотрудников через OData, но источника
     * не объявлял — и предлагался модели при мёртвой 1С. Модель его вызывала
     * и обрывала ответ отказом уже посреди работы.
     *
     * Сбой самой проверки означает недоступность, а не аварию ответа:
     * оборванное соединение поднималось исключением при составлении списка
     * инструментов и роняло ответ целиком.
     */
    public function dataSourceAvailable(): bool
    {
        return $this->rememberAvailability(
            self::AVAILABILITY_CACHE_KEY,
            self::AVAILABILITY_TTL_SECONDS,
            function (): bool {
                try {
                    return $this->oneC->odataAvailable();
                } catch (\Throwable $e) {
                    Log::warning('1C OData availability check failed', [
                        'error' => $e->getMessage(),
                    ]);

                    return false;
                }
            },
        );
    }

    /**
     * Подразделение берётся из вопроса или из перечня, полученного
     * action=departments, — но не из представлений модели об устройстве
     * компании.
     *
     * @return list<string>
     */
    public function groundedTextArguments(): array
    {
        return ['department'];
    }

    /**
     * Сущности 1С, разрешённые этому инструменту.
     *
     * Список закрытый: имя сущности уходит в OData-запрос, и подстановка
     * произвольного значения означала бы обращение к любому справочнику 1С
     * по тексту из чата.
     */
    private const ENTITIES = ['documents', 'employees'];

    private const MAX_RECORDS = 25;

    /**
     * Сколько полей записи отдать модели.
     *
     * Справочники 1С отдают десятки служебных полей (ссылки, версии,
     * пометки удаления). В контексте они вытесняют сами данные, а в ответе
     * превращаются в таблицу, которую невозможно читать.
     */
    private const MAX_FIELDS = 12;

    public function __construct(private readonly OneCService $oneC) {}

    public function definition(): ToolCallDefinition
    {
        return new ToolCallDefinition(
            name: 'department_records',
            description: 'Документы (счета, накладные) и сотрудники подразделения из 1С. '
                .'Отвечает ТОЛЬКО на вопросы «какие документы по отделу» и «кто работает в отделе». '
                // Инструмент перетягивал на себя вопрос «какие есть отделы»,
                // хотя отделы магазина знает get_inventory: здесь перечислены
                // лишь подразделения, заведённые в справочнике под документы
                // и кадры, и на пустом справочнике ответ выглядел отказом
                // в доступе.
                .'Для вопроса «какие есть отделы / сколько отделов / перечисли отделы» этот инструмент '
                .'НЕ подходит — используй get_inventory с action=all_departments. '
                .'Для остатков и продаж есть get_inventory и get_sales. '
                .'action=departments перечисляет только те подразделения, по которым в 1С заведены '
                .'документы и сотрудники, — вызывай его лишь чтобы узнать точное имя перед '
                .'action=records.',
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'action' => [
                        'type' => 'string',
                        'description' => 'departments — перечислить подразделения; '
                            .'records — записи одного подразделения.',
                        'enum' => ['departments', 'records'],
                    ],
                    'entity' => [
                        'type' => 'string',
                        'description' => 'Что показать для action=records: documents (счета, накладные) '
                            .'или employees (сотрудники).',
                        'enum' => self::ENTITIES,
                    ],
                    'department' => [
                        'type' => 'string',
                        'description' => 'Название подразделения, как оно вернулось из action=departments.',
                    ],
                    'limit' => [
                        'type' => 'integer',
                        'description' => 'Сколько записей вернуть (по умолчанию 10, максимум '.self::MAX_RECORDS.').',
                        'minimum' => 1,
                        'maximum' => self::MAX_RECORDS,
                    ],
                ],
                'required' => ['action'],
            ],
            requireAuth: true,
            requiredPermissions: ['manage_documents'],
            // Инструмент возвращает поля документов и карточек сотрудников:
            // номера, даты, суммы. Суммы обязаны воспроизводиться дословно.
            returnsAuthoritativeNumbers: true,
        );
    }

    public function execute(array $arguments, ?User $user = null): array
    {
        if ($user === null) {
            return $this->error('Доступ к справочникам подразделений требует аутентификации.', 'forbidden');
        }

        $action = (string) ($arguments['action'] ?? 'departments');

        if ($action === 'departments') {
            return $this->departments($user);
        }

        if ($action !== 'records') {
            return $this->error(
                'Неизвестное действие. Допустимы: departments, records.',
                'invalid_query',
            );
        }

        return $this->records($arguments, $user);
    }

    /**
     * Подразделения, доступные пользователю.
     *
     * @return array<string, mixed>
     */
    private function departments(User $user): array
    {
        $all = Department::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get();

        // Пустой справочник и закрытый доступ — разные вещи, и путать их
        // нельзя: «вам не положено» вместо «справочник не заполнен» отправляет
        // пользователя выяснять права, которых ему хватает.
        if ($all->isEmpty()) {
            return $this->success([
                'departments' => [],
                'count' => 0,
                // Указание модели — отдельным полем, а не внутри вывода.
                //
                // Имя другого инструмента и его аргумент уехали пользователю
                // дословно: «документы по подразделениям доступны через
                // get_inventory с action=all_departments». Модель не различает,
                // что в присланном ей абзаце адресовано ей, а что читателю, —
                // значит, различать обязано приложение.
                'conclusion' => 'Справочник подразделений в приложении пуст: выгрузка из 1С '
                    .'ещё не выполнялась. Это не ограничение доступа: документов нет '
                    .'потому, что их не загружали.',
                'answer_guidance' => 'Скажи, что справочник подразделений пуст и выгрузка из 1С '
                    .'не выполнялась. Названий инструментов и их аргументов в ответе '
                    .'не упоминай. Если спрашивали про отделы магазина с товарами — '
                    .'предложи задать вопрос об отделах магазина.',
            ], 'Справочник подразделений не заполнен');
        }

        $departments = $all
            // Фильтрация той же политикой, что и чтение записей: список,
            // показывающий чужие отделы, сам по себе является утечкой
            // структуры компании для роли, которой она не положена.
            ->filter(fn (Department $department): bool => Gate::forUser($user)->allows('view', $department))
            ->map(fn (Department $department): array => [
                'name' => $department->name,
                'id' => $department->id,
            ])
            ->values()
            ->all();

        return $this->success([
            'departments' => $departments,
            'count' => count($departments),
            'conclusion' => $departments === []
                ? 'Ни одно подразделение не доступно этому пользователю. Так и сообщи — '
                    .'это ограничение доступа, а не отсутствие данных.'
                : 'Перечислены подразделения, доступные пользователю.',
        ], 'Список подразделений');
    }

    /**
     * Записи одного подразделения.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function records(array $arguments, User $user): array
    {
        $entity = (string) ($arguments['entity'] ?? '');

        if (! in_array($entity, self::ENTITIES, true)) {
            return $this->error(
                'Укажи entity. Допустимы: '.implode(', ', self::ENTITIES).'. '
                .'Для остатков и продаж используй get_inventory и get_sales.',
                'invalid_query',
            );
        }

        $name = trim((string) ($arguments['department'] ?? ''));

        if ($name === '') {
            return $this->error(
                'Не указано подразделение. Получи список через action=departments.',
                'invalid_query',
            );
        }

        // Сравнение регистра идёт в PHP, а не в SQL: функция LOWER() в SQLite
        // не трогает кириллицу, и «свежие продукты» не совпало бы с «Свежие
        // продукты» — отдел выглядел бы отсутствующим при точном названии.
        $department = Department::query()
            ->where('is_active', true)
            ->get()
            ->first(fn (Department $candidate): bool => mb_strtolower(trim($candidate->name)) === mb_strtolower($name));

        if ($department === null) {
            // Список не подставляем сами: сообщаем, что не нашли, и называем
            // способ узнать точное имя. Догадка здесь дала бы ответ по чужому
            // отделу, внешне неотличимый от правильного.
            return $this->error(
                sprintf('Подразделение «%s» не найдено. Вызови action=departments за точным списком.', $name),
                'invalid_query',
            );
        }

        if (! Gate::forUser($user)->allows('view', $department)) {
            Log::warning('Department records denied by policy', [
                'user_id' => $user->id,
                'department_id' => $department->id,
                'entity' => $entity,
            ]);

            return $this->error(
                'Доступ к данным этого подразделения закрыт для вашей роли.',
                'forbidden',
            );
        }

        $limit = $this->rowLimit($user, $arguments['limit'] ?? null, 10, self::MAX_RECORDS);

        try {
            $records = $this->oneC->getDepartmentEntity($entity, $department->external_1c_id, $limit);
        } catch (OneCUnavailableException $e) {
            Log::warning('1C department entity request failed', [
                'entity' => $entity,
                'department_id' => $department->id,
                'error' => $e->getMessage(),
            ]);

            return $this->error(
                'Источник 1С временно недоступен. Ответить по этому вопросу нельзя — '
                .'повторите попытку позже.',
                'data_source_unavailable',
            );
        }

        $rows = array_map(fn (array $record): array => $this->compact($record), array_slice($records, 0, $limit));

        return $this->success([
            'department' => $department->name,
            'entity' => $entity,
            'records' => $rows,
            'returned' => count($rows),
            'conclusion' => $rows === []
                ? 'Записей нет. Это достоверный результат — так и сообщи, ничего не додумывая.'
                : sprintf('Показано записей: %d (ограничение выдачи — %d).', count($rows), $limit),
        ], 'Записи подразделения');
    }

    /**
     * Оставить в записи только скалярные поля и не больше MAX_FIELDS.
     *
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    private function compact(array $record): array
    {
        $fields = [];

        foreach ($record as $key => $value) {
            if (! is_scalar($value) && $value !== null) {
                continue;
            }

            $fields[(string) $key] = $value;

            if (count($fields) === self::MAX_FIELDS) {
                break;
            }
        }

        return $fields;
    }
}
