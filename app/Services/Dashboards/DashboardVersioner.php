<?php

declare(strict_types=1);

namespace App\Services\Dashboards;

use App\Models\Dashboard;
use App\Models\DashboardVersion;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Создание дашбордов и их версий.
 *
 * Правило одно: сохранённая версия не меняется. Любое изменение состава виджетов — новая строка с номером на единицу
 * больше, а восстановление старой версии — тоже новая версия, копия старой. Текущая — всегда последняя по номеру.
 * Переименование дашборда версий не создаёт: состав виджетов от названия не зависит.
 */
final class DashboardVersioner
{
    /** Сколько раз повторить запись при совпадении номера версии (два сохранения одновременно). */
    private const ATTEMPTS = 3;

    public function __construct(private readonly WidgetSpec $specs) {}

    /**
     * Новый дашборд с первой версией.
     *
     * @param  list<array<string, mixed>>  $widgets
     */
    public function create(User $owner, string $title, ?string $description = null, array $widgets = [], ?string $note = null): Dashboard
    {
        $normalized = $this->specs->normalizeAll($widgets);

        return DB::transaction(function () use ($owner, $title, $description, $normalized, $note): Dashboard {
            $dashboard = Dashboard::query()->create([
                'user_id' => $owner->getKey(),
                'title' => $title,
                'description' => $description !== null && trim($description) !== '' ? trim($description) : null,
            ]);

            DashboardVersion::query()->create([
                'dashboard_id' => $dashboard->getKey(),
                'number' => 1,
                'widgets' => $normalized,
                'note' => $note ?? 'Дашборд создан',
                'created_by' => $owner->getKey(),
            ]);

            return $dashboard;
        });
    }

    /**
     * Состав текущей версии.
     *
     * @return list<array<string, mixed>>
     */
    public function currentWidgets(Dashboard $dashboard): array
    {
        $version = $this->current($dashboard);

        return $version === null ? [] : array_values((array) $version->widgets);
    }

    public function current(Dashboard $dashboard): ?DashboardVersion
    {
        return DashboardVersion::query()->where('dashboard_id', $dashboard->getKey())->orderByDesc('number')->first();
    }

    /**
     * Сохранить новый состав виджетов отдельной версией.
     *
     * Состав, совпадающий с текущим, версии не создаёт: сохранение без изменений не засоряет историю.
     *
     * @param  array<int, mixed>  $widgets
     */
    public function save(Dashboard $dashboard, array $widgets, User $by, ?string $note = null): DashboardVersion
    {
        $normalized = $this->specs->normalizeAll($widgets);
        $current = $this->current($dashboard);

        if ($current !== null && $this->same((array) $current->widgets, $normalized)) {
            return $current;
        }

        for ($attempt = 1; ; $attempt++) {
            try {
                return DB::transaction(function () use ($dashboard, $normalized, $by, $note): DashboardVersion {
                    $next = (int) DashboardVersion::query()->where('dashboard_id', $dashboard->getKey())->max('number') + 1;
                    $dashboard->touch();

                    return DashboardVersion::query()->create([
                        'dashboard_id' => $dashboard->getKey(),
                        'number' => $next,
                        'widgets' => $normalized,
                        'note' => $note !== null ? mb_substr($note, 0, 255) : null,
                        'created_by' => $by->getKey(),
                    ]);
                });
            } catch (UniqueConstraintViolationException $e) {
                if ($attempt >= self::ATTEMPTS) {
                    throw $e;
                }
            }
        }
    }

    /**
     * Добавить виджет в конец.
     *
     * @param  array<string, mixed>  $spec
     */
    public function addWidget(Dashboard $dashboard, array $spec, User $by): DashboardVersion
    {
        $normalized = $this->specs->normalize($spec);
        $widgets = $this->currentWidgets($dashboard);
        $widgets[] = $normalized;

        return $this->save($dashboard, $widgets, $by, 'Добавлен виджет «'.$normalized['title'].'»');
    }

    /**
     * Убрать виджет по его месту в текущей версии.
     */
    public function removeWidget(Dashboard $dashboard, int $index, User $by): DashboardVersion
    {
        $widgets = $this->currentWidgets($dashboard);

        if (! isset($widgets[$index])) {
            throw new \InvalidArgumentException('Такого виджета в дашборде нет.');
        }

        $title = (string) ($widgets[$index]['title'] ?? '');
        array_splice($widgets, $index, 1);

        return $this->save($dashboard, $widgets, $by, 'Удалён виджет «'.$title.'»');
    }

    /**
     * Сдвинуть виджет на одно место вверх (-1) или вниз (+1).
     */
    public function moveWidget(Dashboard $dashboard, int $index, int $direction, User $by): DashboardVersion
    {
        $widgets = $this->currentWidgets($dashboard);
        $target = $index + ($direction < 0 ? -1 : 1);

        if (! isset($widgets[$index], $widgets[$target])) {
            throw new \InvalidArgumentException('Дальше двигать нельзя.');
        }

        [$widgets[$index], $widgets[$target]] = [$widgets[$target], $widgets[$index]];

        return $this->save($dashboard, $widgets, $by, 'Изменён порядок виджетов');
    }

    /**
     * Восстановить старую версию: её состав становится новой версией.
     */
    public function restore(Dashboard $dashboard, DashboardVersion $version, User $by): DashboardVersion
    {
        if ((int) $version->dashboard_id !== (int) $dashboard->getKey()) {
            throw new \InvalidArgumentException('Эта версия относится к другому дашборду.');
        }

        return $this->save($dashboard, array_values((array) $version->widgets), $by, 'Восстановлена версия '.$version->number);
    }

    /**
     * @param  array<int, mixed>  $left
     * @param  array<int, mixed>  $right
     */
    private function same(array $left, array $right): bool
    {
        return json_encode(array_values($left), JSON_UNESCAPED_UNICODE) === json_encode(array_values($right), JSON_UNESCAPED_UNICODE);
    }
}
