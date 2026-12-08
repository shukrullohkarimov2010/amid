<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Contracts\KnowsTheDepartments;
use App\Exceptions\DataSourceUnavailableException;

/**
 * Справочник отделов для тестов разбора вопроса.
 *
 * Состав взят такой же, как в тестовых данных: отделов четыре, и каждый
 * объединяет несколько категорий. Именно это соотношение и проверяется —
 * отдел, состоящий из одной категории, зеленил бы тест там, где приложение
 * теряет две трети отдела.
 */
final class FakeDepartments implements KnowsTheDepartments
{
    /**
     * @param  array<string, list<string>>  $map
     * @param  bool  $available  недоступный источник обязан бросать исключение,
     *                           а не возвращать пустой справочник: пустой
     *                           справочник означает «такого отдела нет»
     */
    public function __construct(
        private readonly array $map = [
            'Бакалея и заморозка' => ['Бакалея', 'Замороженные продукты', 'Кондитерские изделия'],
            'Напитки и табак' => ['Алкогольная продукция', 'Напитки безалкогольные', 'Табачная продукция'],
            'Непродовольственные товары' => ['Бытовая химия', 'Гигиена и красота', 'Товары для дома'],
            'Свежие продукты' => ['Молочные продукты', 'Мясо и птица', 'Овощи и фрукты'],
        ],
        private readonly bool $available = true,
    ) {}

    public static function unavailable(): self
    {
        return new self(available: false);
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        $this->assertAvailable();

        return array_keys($this->map);
    }

    public function departmentOfCategory(string $category): ?string
    {
        $this->assertAvailable();

        $needle = $this->normalize($category);

        if ($needle === '') {
            return null;
        }

        $found = [];

        foreach ($this->map as $department => $categories) {
            foreach ($categories as $name) {
                if ($this->normalize($name) === $needle) {
                    $found[] = $department;
                    break;
                }
            }
        }

        // Категория в двух отделах отделом не разрешается — так же,
        // как неоднозначное имя самого отдела.
        return count($found) === 1 ? $found[0] : null;
    }

    /**
     * @return array{department: string, categories: list<string>}|null
     */
    public function categoriesOf(string $name): ?array
    {
        $this->assertAvailable();

        $needle = $this->normalize($name);

        if ($needle === '') {
            return null;
        }

        $partial = [];

        foreach ($this->map as $department => $categories) {
            $normalized = $this->normalize($department);

            if ($normalized === $needle) {
                return ['department' => $department, 'categories' => $categories];
            }

            if (str_contains($normalized, $needle) || str_contains($needle, $normalized)) {
                $partial[$department] = $categories;
            }
        }

        if (count($partial) !== 1) {
            return null;
        }

        $department = array_key_first($partial);

        return ['department' => $department, 'categories' => $partial[$department]];
    }

    private function normalize(string $value): string
    {
        return (string) preg_replace(
            '/\s+/u',
            ' ',
            str_replace('ё', 'е', mb_strtolower(trim($value))),
        );
    }

    private function assertAvailable(): void
    {
        if (! $this->available) {
            throw DataSourceUnavailableException::oneC();
        }
    }
}
