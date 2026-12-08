<?php

declare(strict_types=1);

namespace App\Drivers\LLM;

/**
 * Схема входа инструмента в виде, который принимают облачные API (Anthropic, OpenAI).
 *
 * Пустой массив PHP кодируется как `[]`, а не как `{}`, и API отвергает такую схему целиком —
 * вместе со всеми остальными инструментами запроса. Пустыми бывают верхний список свойств
 * (инструмент без аргументов) и схема отдельного поля «любой тип» (`'value' => []`): на втором
 * чат терял четыре инструмента сразу (analyze_trend, abc_xyz_analysis, explain_change,
 * detect_anomalies), а вопросы, на которых модели их предлагали, получали ошибку 400.
 */
final class ToolSchema
{
    /**
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    public static function forApi(array $schema): array
    {
        $schema['type'] = 'object';

        if (empty($schema['properties'])) {
            $schema['properties'] = new \stdClass;
        }

        if (empty($schema['required'])) {
            unset($schema['required']);
        }

        return self::normalize($schema);
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    private static function normalize(array $schema): array
    {
        foreach (['properties', '$defs', 'definitions'] as $key) {
            if (isset($schema[$key]) && is_array($schema[$key])) {
                foreach ($schema[$key] as $name => $sub) {
                    $schema[$key][$name] = self::node($sub);
                }
            }
        }

        if (isset($schema['items'])) {
            $schema['items'] = self::node($schema['items']);
        }

        foreach (['anyOf', 'oneOf', 'allOf'] as $key) {
            if (isset($schema[$key]) && is_array($schema[$key])) {
                $schema[$key] = array_map(self::node(...), $schema[$key]);
            }
        }

        return $schema;
    }

    private static function node(mixed $node): mixed
    {
        if (! is_array($node)) {
            return $node;
        }

        return $node === [] ? new \stdClass : self::normalize($node);
    }
}
