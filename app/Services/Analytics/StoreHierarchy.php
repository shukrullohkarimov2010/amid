<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use App\Contracts\KnowsAllStores;
use App\Contracts\KnowsTheStores;

/**
 * Иерархия магазинов: сеть, регион, город, группа, магазин (контракт C8).
 *
 * Основа — справочник магазинов витрины. Город из справочника, а если он пуст — из названия по правилам
 * `semantic-layer.dimensions.store.city_from_name`; поверх этого переопределения компании (регион, город, формат,
 * дата открытия, признак распределительного центра, псевдонимы). Состав уровня не хранится: он каждый раз
 * раскрывается из справочника, поэтому новый магазин в городе попадает в его уровень без правок кода, а недостающие
 * поля остаются «не заданы» — по ним магазин просто не попадает в соответствующий уровень.
 */
final class StoreHierarchy
{
    /** Подпись группы магазинов, у которых признак уровня не задан. */
    public const UNSET = 'не задан';

    /** @var list<array{name: string, city: string|null, region: string|null, format: string|null, opened: string|null, is_dc: bool, aliases: list<string>}>|null */
    private ?array $nodes = null;

    public function __construct(private readonly KnowsTheStores $directory) {}

    /**
     * Магазины с признаками уровней.
     *
     * @return list<array{name: string, city: string|null, region: string|null, format: string|null, opened: string|null, is_dc: bool, aliases: list<string>}>
     */
    public function nodes(): array
    {
        if ($this->nodes !== null) {
            return $this->nodes;
        }

        $nodes = [];

        // Состав уровня раскрывается по полному справочнику: область пользователя применяется к результату, а не к нему.
        $stores = $this->directory instanceof KnowsAllStores ? $this->directory->allStores() : $this->directory->stores();

        foreach ($stores as $store) {
            $name = (string) ($store['name'] ?? '');

            if ($name === '') {
                continue;
            }

            $node = [
                'name' => $name,
                'city' => $this->filled((string) ($store['city'] ?? '')) ?? $this->cityFromName($name),
                'region' => null,
                'format' => $this->filled((string) ($store['format'] ?? '')),
                'opened' => null,
                'is_dc' => (bool) ($store['is_distribution_center'] ?? false),
                'aliases' => [],
            ];

            foreach ((array) config('semantic-layer.dimensions.store.overrides', []) as $override) {
                if (is_array($override) && $this->overrideMatches($override, $name)) {
                    $node = $this->applyOverride($node, $override);
                }
            }

            $node['region'] ??= $this->regionOf($node['city']);
            $nodes[] = $node;
        }

        return $this->nodes = $nodes;
    }

    /**
     * Названия магазинов, входящих в уровень. Пусто — уровень в справочнике не найден (и доступа не даёт).
     *
     * @return list<string>
     */
    public function expand(string $type, string $reference): array
    {
        $wanted = self::normalize($reference);
        $names = [];

        foreach ($this->nodes() as $node) {
            $matches = match ($type) {
                'network' => true,
                'region' => $node['region'] !== null && self::normalize($node['region']) === $wanted,
                'city' => $node['city'] !== null && self::normalize($node['city']) === $wanted,
                'store' => self::normalize($node['name']) === $wanted
                    || in_array($wanted, array_map(self::normalize(...), $node['aliases']), true),
                'group' => $this->inGroup($node['name'], $reference),
                default => false,
            };

            if ($matches) {
                $names[] = $node['name'];
            }
        }

        return $names;
    }

    /**
     * Магазины по значению уровня: значение => названия. Магазины без признака уровня — в группе «не задан».
     *
     * @return array<string, list<string>>
     */
    public function groups(string $level): array
    {
        $groups = [];

        foreach ($this->nodes() as $node) {
            $values = match ($level) {
                'region' => [$node['region']],
                'city' => [$node['city']],
                'format' => [$node['format']],
                'store' => [$node['name']],
                'group' => $this->groupsOf($node['name']) ?: [null],
                default => [null],
            };

            foreach ($values as $value) {
                $groups[$value ?? self::UNSET][] = $node['name'];
            }
        }

        return $groups;
    }

    /**
     * Уровни, по которым справочник сейчас что-то знает: «сеть» и «магазин» есть всегда, остальные — если задан признак хотя бы у одного.
     *
     * @return list<string>
     */
    public function knownLevels(): array
    {
        $known = ['network'];

        foreach (['region', 'city', 'group'] as $level) {
            $groups = $this->groups($level);

            if (array_diff(array_keys($groups), [self::UNSET]) !== []) {
                $known[] = $level;
            }
        }

        $known[] = 'store';

        return $known;
    }

    /**
     * Единый вид названия для сравнения: регистр, «ё», пробелы.
     */
    public static function normalize(string $value): string
    {
        $lower = mb_strtolower(trim($value));

        return (string) preg_replace('/\s+/u', ' ', str_replace('ё', 'е', $lower));
    }

    private function filled(string $value): ?string
    {
        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    private function cityFromName(string $name): ?string
    {
        foreach ((array) config('semantic-layer.dimensions.store.city_from_name', []) as $pattern) {
            if (is_string($pattern) && @preg_match($pattern, $name, $found) === 1 && isset($found[1]) && trim($found[1]) !== '') {
                return trim($found[1]);
            }
        }

        return null;
    }

    private function regionOf(?string $city): ?string
    {
        if ($city === null) {
            return null;
        }

        foreach ((array) config('semantic-layer.dimensions.store.regions', []) as $region => $cities) {
            if (in_array(self::normalize($city), array_map(fn ($item): string => self::normalize((string) $item), (array) $cities), true)) {
                return (string) $region;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $override
     */
    private function overrideMatches(array $override, string $name): bool
    {
        if (isset($override['name'])) {
            return self::normalize((string) $override['name']) === self::normalize($name);
        }

        return isset($override['pattern']) && @preg_match((string) $override['pattern'], $name) === 1;
    }

    /**
     * @param  array{name: string, city: string|null, region: string|null, format: string|null, opened: string|null, is_dc: bool, aliases: list<string>}  $node
     * @param  array<string, mixed>  $override
     * @return array{name: string, city: string|null, region: string|null, format: string|null, opened: string|null, is_dc: bool, aliases: list<string>}
     */
    private function applyOverride(array $node, array $override): array
    {
        foreach (['city', 'region', 'format', 'opened'] as $field) {
            if (isset($override[$field]) && trim((string) $override[$field]) !== '') {
                $node[$field] = trim((string) $override[$field]);
            }
        }

        if (array_key_exists('is_dc', $override)) {
            $node['is_dc'] = (bool) $override['is_dc'];
        }

        if (isset($override['aliases'])) {
            $node['aliases'] = array_values(array_unique(array_merge($node['aliases'], array_map('strval', (array) $override['aliases']))));
        }

        return $node;
    }

    private function inGroup(string $name, string $group): bool
    {
        foreach ((array) config('semantic-layer.dimensions.store.groups', []) as $title => $members) {
            if (self::normalize((string) $title) !== self::normalize($group)) {
                continue;
            }

            foreach ((array) $members as $member) {
                $member = (string) $member;

                if (str_starts_with($member, '~') ? @preg_match($member, $name) === 1 : self::normalize($member) === self::normalize($name)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function groupsOf(string $name): array
    {
        $titles = [];

        foreach (array_keys((array) config('semantic-layer.dimensions.store.groups', [])) as $title) {
            if ($this->inGroup($name, (string) $title)) {
                $titles[] = (string) $title;
            }
        }

        return $titles;
    }
}
