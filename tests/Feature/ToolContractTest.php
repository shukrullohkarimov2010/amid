<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\RequiresDataSource;
use App\Contracts\ToolInterface;
use App\DTO\ToolCall;
use App\DTO\ToolCallDefinition;
use App\Models\User;
use App\Services\Agent\AgentService;
use App\Services\Data\ClickHouseService;
use App\Services\Data\OneCService;
use App\Services\Tools\AnalyticsBaseTool;
use App\Services\Tools\ToolRegistry;
use App\Services\Verification\DataVerificationLayer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Контракт, обязательный для каждого инструмента агента.
 *
 * Тесты перебирают реальный реестр, а не заранее выписанный список имён.
 * Смысл именно в этом: новый инструмент попадает под все проверки сам,
 * без правки тестов. Ровно на такой связности через списки имён уже
 * ломалась защита — проверка чисел молча выключалась для каждого
 * инструмента, не дописанного в перечень внутри слоя верификации.
 *
 * Перебор сделан циклом, а не через data provider: провайдер выполняется
 * до загрузки приложения, и контейнер там ещё недоступен.
 */
class ToolContractTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, ToolInterface>
     */
    private function tools(): array
    {
        $tools = app(ToolRegistry::class)->all();

        // Пустой реестр сделал бы все переборные проверки ниже
        // бессмысленно зелёными.
        $this->assertGreaterThanOrEqual(13, count($tools), 'Реестр инструментов подозрительно мал.');

        return $tools;
    }

    public function test_every_tool_is_read_only(): void
    {
        foreach ($this->tools() as $name => $tool) {
            $this->assertTrue(
                $tool->isReadOnly(),
                "Инструмент {$name} допускает изменение данных.",
            );
        }
    }

    /**
     * Инструмент без прав доступен любому пользователю, включая клиента
     * из чужого подразделения. Права — не формальность, а единственное,
     * что отделяет данные одного отдела от другого.
     */
    public function test_every_tool_requires_authentication_and_a_permission(): void
    {
        foreach ($this->tools() as $name => $tool) {
            $definition = $tool->definition();

            $this->assertTrue($definition->requireAuth, "Инструмент {$name} не требует аутентификации.");
            $this->assertNotEmpty(
                $definition->requiredPermissions,
                "Инструмент {$name} не ограничен ни одним правом доступа.",
            );
            $this->assertFalse(
                $tool->authorized(null),
                "Инструмент {$name} доступен без аутентификации.",
            );
        }
    }

    /**
     * Описание читает языковая модель — по нему она выбирает инструмент.
     * Короткое описание означает, что инструмент либо не будет вызван вовсе,
     * либо будет вызван не к месту.
     */
    public function test_every_tool_describes_itself_for_the_model(): void
    {
        foreach ($this->tools() as $name => $tool) {
            $definition = $tool->definition();

            $this->assertGreaterThan(
                60,
                mb_strlen($definition->description),
                "Описание инструмента {$name} слишком короткое для осознанного выбора моделью.",
            );

            $this->assertSame(
                'object',
                $definition->inputSchema['type'] ?? null,
                "Схема аргументов инструмента {$name} должна быть объектом.",
            );

            $this->assertSame(
                $name,
                $definition->name,
                'Имя в реестре разошлось с именем в определении инструмента.',
            );
        }
    }

    /**
     * В описании нет готовых пар «фраза пользователя → значение аргумента».
     *
     * Такая строка в описании search_nomenclature стоила пользователю ответа:
     * на вопрос об остатках в Казани модель трижды искала шампунь из примера,
     * израсходовала круги вызовов и завершила ответом «данные не найдены».
     * Пример с конкретным товаром модель читает не как пояснение, а как
     * задание — тем охотнее, чем слабее модель.
     *
     * Названия аргументов и их допустимые значения (action=all_departments)
     * проверка не трогает: вредна именно закавыченная фраза со стрелкой.
     */
    public function test_no_description_shows_a_ready_made_argument_recipe(): void
    {
        foreach ($this->tools() as $name => $tool) {
            $this->assertSame(
                0,
                preg_match('/[«"„][^«»"„“]{3,}[»"“]\s*(→|->)/u', $tool->definition()->description),
                "Описание инструмента {$name} содержит готовый пример «фраза → аргумент»: "
                    .'модель подставит товар из примера вместо товара из вопроса.',
            );
        }
    }

    /**
     * Ключевая регрессия. Выдуманное число обязано блокироваться для
     * КАЖДОГО инструмента, а не для тех, чьи имена кто-то не забыл
     * перечислить в слое проверки.
     */
    public function test_invented_numbers_are_blocked_for_every_registered_tool(): void
    {
        $layer = app(DataVerificationLayer::class);

        foreach (array_keys($this->tools()) as $name) {
            $verification = $layer->verify(
                'Выручка составила 7 500 000 ₽, рентабельность 42%.',
                [new ToolCall('c1', $name, [], [
                    'success' => true,
                    'data' => ['totals' => ['revenue' => 1000000.0]],
                ])],
            );

            $this->assertFalse(
                $verification->passed,
                "Выдуманные цифры прошли проверку для инструмента {$name}.",
            );
        }
    }

    /**
     * Аналитические инструменты обязаны отвечать явной ошибкой, когда
     * витрина недоступна. Пустой результат в этой ситуации агент выдал бы
     * за достоверное «данных нет».
     */
    public function test_analytics_tools_fail_loudly_when_the_warehouse_is_down(): void
    {
        Http::fake(fn () => Http::response('Service Unavailable', 503));

        $checked = 0;

        foreach ($this->tools() as $name => $tool) {
            if (! $tool instanceof AnalyticsBaseTool) {
                continue;
            }

            $checked++;
            $result = $tool->execute($this->minimalArgumentsFor($name));

            $this->assertFalse(
                $result['success'] ?? true,
                "Инструмент {$name} не сообщил о недоступности витрины.",
            );
            $this->assertSame(
                'data_source_unavailable',
                $result['code'] ?? null,
                "Инструмент {$name} сообщил о недоступности неверным кодом.",
            );
        }

        $this->assertGreaterThanOrEqual(9, $checked, 'Аналитические инструменты не были найдены в реестре.');
    }

    /**
     * Минимальный валидный набор аргументов для каждого инструмента.
     *
     * @return array<string, mixed>
     */
    private function minimalArgumentsFor(string $name): array
    {
        return match ($name) {
            'run_pivot_query' => ['measures' => ['revenue']],
            'analyze_trend' => ['measure' => 'revenue'],
            'resolve_entity' => ['query' => 'шампунь', 'entity_type' => 'product'],
            // Без артикула инструмент отвечает ошибкой аргументов, не дойдя
            // до витрины, и проверка отказа источника прошла бы вхолостую.
            'product_profile' => ['sku' => 'ANY-1'],
            // То же и здесь: без целевого товара отбор пуст, и запрос
            // к витрине не отправляется вовсе.
            'basket_analysis' => ['query' => 'лимонад'],
            default => [],
        };
    }

    /**
     * Пользователь без ролей не должен получать весь набор инструментов.
     */
    public function test_permissions_actually_filter_the_tool_list(): void
    {
        $registry = app(ToolRegistry::class);
        $user = User::factory()->create();

        $this->assertLessThan(
            count($registry->all()),
            count($registry->getAuthorizedTools($user)),
            'Пользователь без ролей получил доступ ко всем инструментам.',
        );
    }

    /**
     * Полный набор — только у администратора.
     *
     * Требование владельца продукта сформулировано прямо: полный доступ
     * имеет одна роль. Проверка идёт по фактическому реестру, поэтому новый
     * инструмент, случайно оказавшийся доступным всем (пустое право или
     * право из общего набора), уронит этот тест, а не будет замечен
     * в переписке пользователя.
     */
    public function test_only_the_administrator_gets_every_tool(): void
    {
        $registry = app(ToolRegistry::class);
        $total = count($registry->all());

        $admin = User::factory()->create();
        $admin->assignRole('admin');

        $this->assertCount(
            $total,
            $registry->getAuthorizedTools($admin),
            'Администратор получил не все инструменты.',
        );

        foreach (['category-manager', 'marketer', 'financial-analyst', 'client'] as $role) {
            $user = User::factory()->create();
            $user->assignRole($role);

            $available = $registry->getAuthorizedTools($user);

            $this->assertLessThan(
                $total,
                count($available),
                "Роль {$role} получила полный набор инструментов.",
            );

            foreach ($available as $name => $tool) {
                foreach ($tool->definition()->requiredPermissions as $permission) {
                    $this->assertTrue(
                        $user->can($permission),
                        "Инструмент {$name} выдан роли {$role} без права {$permission}.",
                    );
                }
            }
        }
    }

    /**
     * Набор инструментов обязан различаться по роли.
     *
     * Проверка идёт по фактическим правам роли, а не по ожидаемому перечню
     * имён инструментов: перечень разошёлся бы с правами при первом же
     * изменении и стал бы зелёным вхолостую. Утверждается инвариант —
     * роль без права на модуль не получает ни одного его инструмента.
     */
    public function test_tool_set_follows_the_role(): void
    {
        $registry = app(ToolRegistry::class);

        $client = User::factory()->create();
        $client->assignRole('client');

        $manager = User::factory()->create();
        $manager->assignRole('category-manager');

        $clientTools = $registry->getAuthorizedTools($client);
        $managerTools = $registry->getAuthorizedTools($manager);

        $this->assertLessThan(
            count($managerTools),
            count($clientTools),
            'Клиент получил не меньше инструментов, чем категорийный менеджер.',
        );

        foreach ($clientTools as $name => $tool) {
            foreach ($tool->definition()->requiredPermissions as $permission) {
                $this->assertTrue(
                    $client->can($permission),
                    "Инструмент {$name} выдан клиенту без права {$permission}.",
                );
            }
        }
    }

    /**
     * Упавшая витрина не должна обрывать ответы, которые может дать 1С.
     *
     * Модель обязана начинать с уточнения справочника, а уточнение живёт
     * в витрине. Пока недоступный инструмент оставался в списке функций,
     * первый же вызов возвращал отказ, и чат отвечал «источник недоступен»
     * даже на вопрос об остатках — притом что 1С отдавала их в этот же
     * момент. Поэтому инструмент с мёртвым источником модели не предлагается.
     */
    public function test_tools_with_a_dead_data_source_are_hidden_from_the_model(): void
    {
        Http::fake(fn () => Http::response('Service Unavailable', 503));

        // Проверяется падение ОДНОГО источника, а не обоих сразу: витрина
        // лежит, 1С работает. Подставной ответ 503 глушит и её, поэтому
        // доступность 1С задаётся прямо — иначе тест утверждал бы, что
        // инструменты 1С переживают собственную недоступность.
        Cache::put('one-c:stock-service-available', true, 60);

        $user = User::factory()->create();
        $user->assignRole('admin');

        $method = new \ReflectionMethod(AgentService::class, 'getAuthorizedToolDefinitions');
        $method->setAccessible(true);

        $names = array_map(
            static fn (ToolCallDefinition $definition): string => $definition->name,
            $method->invoke(app(AgentService::class), $user),
        );

        foreach (['describe_data', 'resolve_entity', 'run_pivot_query', 'get_sales_analytics'] as $tool) {
            $this->assertNotContains(
                $tool,
                $names,
                "Инструмент {$tool} предложен модели, хотя его источник недоступен.",
            );
        }

        // Инструменты 1С обязаны остаться: иначе вместо одного сломанного
        // ответа получаем сломанными все.
        foreach (['search_nomenclature', 'get_inventory'] as $tool) {
            $this->assertContains(
                $tool,
                $names,
                "Инструмент {$tool} исчез вместе с витриной, хотя работает на 1С.",
            );
        }
    }

    /**
     * Инструмент, читающий внешний источник, обязан о нём заявить.
     *
     * Проверяется по зависимостям, а не по списку имён: список
     * рассинхронизируется с реестром при добавлении инструмента, и защита
     * тихо перестаёт срабатывать. Так и вышло с инструментом остатков — он
     * читает 1С, источника не объявлял и предлагался модели при мёртвой 1С;
     * модель его вызывала, получала отказ и обрывала ответ посреди работы,
     * тогда как соседний инструмент продаж в той же ситуации просто
     * не показывался.
     */
    public function test_every_tool_reading_an_external_source_declares_it(): void
    {
        $external = [OneCService::class, ClickHouseService::class];
        $offenders = [];

        foreach (app(ToolRegistry::class)->all() as $name => $tool) {
            if ($tool instanceof RequiresDataSource) {
                continue;
            }

            $constructor = (new \ReflectionClass($tool))->getConstructor();

            foreach ($constructor?->getParameters() ?? [] as $parameter) {
                $type = $parameter->getType();
                $class = $type instanceof \ReflectionNamedType && ! $type->isBuiltin() ? $type->getName() : null;

                if ($class !== null && in_array($class, $external, true)) {
                    $offenders[] = $name.' ('.class_basename($class).')';
                }
            }
        }

        $this->assertSame(
            [],
            $offenders,
            'Инструменты читают внешний источник, но не объявляют его через RequiresDataSource: '
                .implode(', ', $offenders),
        );
    }
}
