<?php

declare(strict_types=1);

namespace App\Services\Tools;

use App\Contracts\ToolInterface;
use App\DTO\ToolCallDefinition;
use App\Models\User;
use App\Services\Authorization\CategoryScope;
use App\Services\Authorization\RoleCategoryAccess;
use App\Support\Currency;
use Illuminate\Support\Facades\Cache;

abstract class BaseTool implements ToolInterface
{
    /**
     * The tool's permission requirement.
     */
    protected string $permission = '';

    /**
     * Подставлять ли валюту подключённой базы вместо знака «₽» в текстах результата.
     *
     * Тексты выводов писались для рубля: «средний чек 3 904 ₽». У базы в сомони или
     * без валюты это враньё, а править сотню шаблонов по одному значило бы пропустить
     * следующий. Поэтому знак заменяется в одном месте — при сборке результата.
     * Инструмент, чьи тексты приходят извне (подписи из шапки файла), отказывается.
     */
    protected bool $localizesCurrency = true;

    /**
     * Check if the user is authorized to use this tool.
     *
     * ТЗ 7.2 — B.1: Authorization check before execution.
     * The model never makes access decisions.
     */
    public function authorized(?User $user): bool
    {
        if ($user === null) {
            return false;
        }

        if ($user->hasRole('admin')) {
            return true;
        }

        if (empty($this->permission)) {
            return true;
        }

        if (! $user->can($this->permission)) {
            return false;
        }

        // Пользователю, ограниченному закреплёнными категориями, закрыт каждый инструмент аналитики,
        // который не доказал, что учитывает это ограничение: он остаётся закрытым, пока его не проверят.
        if ($this->permission === 'module.analytics' && ! $this->enforcesCategoryScope() && CategoryScope::restricts($user)) {
            return false;
        }

        // Право «Номенклатура» или «Остатки и склады», ограниченное для роли категориями: инструменты этих прав
        // ограничение пока не применяют, поэтому закрыты целиком, а не показывают чужие категории.
        if (
            in_array($this->permission, ['module.nomenclature', 'module.warehouse'], true)
            && ! $this->enforcesCategoryScope()
            && RoleCategoryAccess::limits($user, $this->permission)
        ) {
            return false;
        }

        return true;
    }

    /**
     * Учитывает ли инструмент ограничение пользователя по закреплённым категориям.
     *
     * По умолчанию нет. Переопределяется на true только у инструмента, чьи запросы целиком проходят через
     * QueryCompiler (условие по категории ставится там) и у которого это подтверждено тестом.
     */
    public function enforcesCategoryScope(): bool
    {
        return false;
    }

    /**
     * Инструменты читают данные и никогда их не изменяют.
     *
     * Переопределение этого метода на false приведёт к отказу в регистрации
     * в ToolRegistry — так задумано.
     */
    public function isReadOnly(): bool
    {
        return true;
    }

    /**
     * Get the tool definition for LLM function calling.
     */
    abstract public function definition(): ToolCallDefinition;

    /**
     * Execute the tool.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    abstract public function execute(array $arguments, ?User $user = null): array;

    /**
     * Отдавать ли выдачу без урезания.
     *
     * Проверяется право, а не название роли: список имён разошёлся бы с
     * правами при первом же изменении, и урезание молча вернулось бы для
     * того, кому его отменили. Право входит в полный перечень, который
     * получает admin, поэтому администратор видит всё, а остальные роли —
     * ровно то, что им явно разрешено.
     *
     * Ограничением доступа это не является: какие данные пользователю
     * вообще положены, решает authorized() до вызова инструмента. Здесь
     * решается лишь объём выдачи.
     */
    protected function unlimitedOutput(?User $user): bool
    {
        return $user?->can('data.unlimited') ?? false;
    }

    /**
     * Потолок числа строк, отдаваемых модели.
     *
     * Право data.unlimited снимает ограничение на объём для пользователя, но
     * выдача инструмента идёт не пользователю, а в контекст модели. Шесть
     * тысяч строк туда не помещаются: администратор спросил «сколько позиций
     * в Казани», инструмент отдал весь склад построчно, и модель — вместо
     * ответа по счётчикам — принялась пересказывать JSON, сбилась на
     * английский и потратила на это минуту.
     *
     * Ответ от этого не беднеет: итоги приходят отдельными числами, а
     * returned честно говорит, сколько строк показано.
     */
    protected const MODEL_ROW_CEILING = 200;

    /**
     * Сколько строк отдать: запрошенное значение в рамках роли и потолка.
     */
    protected function rowLimit(?User $user, mixed $requested, int $default = 20, int $max = 100): int
    {
        $requested = is_numeric($requested) ? max(1, (int) $requested) : null;

        // Умолчание одинаково для всех ролей: перечень строк нужен тому, кто
        // его запросил. Право data.unlimited поднимает потолок, а не
        // превращает каждый вопрос в выгрузку — на «сколько позиций в Казани»
        // перечень не нужен вовсе, там отвечают счётчики.
        return min($requested ?? $default, $this->unlimitedOutput($user) ? self::MODEL_ROW_CEILING : $max);
    }

    /**
     * Format a success response.
     *
     * @return array<string, mixed>
     */
    protected function success(mixed $data, ?string $message = null): array
    {
        return [
            'success' => true,
            'data' => $this->localizesCurrency ? Currency::localize($data) : $data,
            'message' => $message,
            'timestamp' => now()->toIso8601String(),
        ];
    }

    /**
     * Format an error response.
     *
     * @return array<string, mixed>
     */
    protected function error(string $message, ?string $code = null): array
    {
        return [
            'success' => false,
            'error' => $message,
            'code' => $code,
            'timestamp' => now()->toIso8601String(),
        ];
    }

    /** Сколько помнить, что внешняя служба не отвечает. */
    private const UNAVAILABLE_TTL_SECONDS = 300;

    /**
     * Доступность внешней службы: «доступна» помнится коротко, «не отвечает» — пять минут.
     *
     * Проверка идёт при составлении списка инструментов, то есть на каждом вопросе. Неподключённая
     * служба 1С по HTTP не отвечала по 2–5 секунд, и при запоминании на 30 секунд каждый вопрос
     * в полминуты платил этой задержкой — даже когда чат отвечает из подключённой базы и в 1С
     * не ходит вовсе. Вернувшаяся служба замечается не позже чем через пять минут.
     *
     * @param  callable(): bool  $probe
     */
    protected function rememberAvailability(string $key, int $availableTtl, callable $probe): bool
    {
        $cached = Cache::get($key);

        if (is_bool($cached)) {
            return $cached;
        }

        $available = $probe();

        Cache::put($key, $available, $available ? $availableTtl : self::UNAVAILABLE_TTL_SECONDS);

        return $available;
    }
}
