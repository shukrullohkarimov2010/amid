<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Drivers\LLM\ToolSchema;
use App\Services\Tools\ToolRegistry;
use Tests\TestCase;

/**
 * Прогон 120 вопросов на облачной модели: пять вопросов получили ошибку 400. Причина — схема поля
 * «любой тип» (`'value' => []`) у четырёх инструментов: PHP кодирует пустой массив как `[]`, а не `{}`,
 * и OpenAI отвергает такую схему вместе со всеми инструментами запроса.
 */
class ToolSchemaForCloudTest extends TestCase
{
    public function test_an_empty_field_schema_becomes_an_object(): void
    {
        $schema = ToolSchema::forApi([
            'type' => 'object',
            'properties' => [
                'filters' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['value' => []]]],
            ],
        ]);

        $this->assertStringContainsString('"value":{}', (string) json_encode($schema));
    }

    public function test_a_tool_without_arguments_still_gets_an_object_of_properties(): void
    {
        $this->assertStringContainsString('"properties":{}', (string) json_encode(ToolSchema::forApi(['type' => 'object', 'properties' => [], 'required' => []])));
    }

    public function test_every_registered_tool_is_valid_for_the_cloud_apis(): void
    {
        $registry = app(ToolRegistry::class);
        $this->assertNotEmpty($registry->all());

        foreach ($registry->all() as $tool) {
            $definition = $tool->definition();
            $decoded = json_decode((string) json_encode(ToolSchema::forApi($definition->inputSchema)));

            $this->assertSame([], $this->nodesThatMustBeObjects($decoded, ''), "Схема инструмента {$definition->name} содержит пустой массив вместо объекта.");
        }
    }

    /**
     * @return list<string> пути узлов схемы, которые оказались массивами
     */
    private function nodesThatMustBeObjects(mixed $node, string $path): array
    {
        $bad = [];

        if (is_array($node)) {
            // Массив допустим там, где JSON Schema ждёт список (required, enum, anyOf…).
            foreach ($node as $i => $child) {
                $bad = [...$bad, ...$this->nodesThatMustBeObjects($child, $path.'/'.$i)];
            }

            return $bad;
        }

        if (! is_object($node)) {
            return [];
        }

        foreach (get_object_vars($node) as $key => $child) {
            if (in_array($key, ['properties', 'items', '$defs'], true) && is_array($child)) {
                $bad[] = $path.'/'.$key;
            }

            $bad = [...$bad, ...$this->nodesThatMustBeObjects($child, $path.'/'.$key)];
        }

        return $bad;
    }
}
