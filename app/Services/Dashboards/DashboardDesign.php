<?php

declare(strict_types=1);

namespace App\Services\Dashboards;

/**
 * Результат сборки дашборда по описанию: что вошло, что не вошло и почему.
 *
 * @phpstan-type Widget array{title: string, tool: string, arguments: array<string, mixed>, chart_type: string}
 */
final readonly class DashboardDesign
{
    public const SOURCE_MODEL = 'model';

    public const SOURCE_TEMPLATE = 'template';

    /**
     * @param  list<array{title: string, tool: string, arguments: array<string, mixed>, chart_type: string}>  $widgets  проверенные виджеты
     * @param  list<string>  $notes  что отброшено или исправлено — человеку это показывается, а не прячется
     * @param  string  $source  кто предложил состав: модель или стандартный набор
     */
    public function __construct(
        public string $title,
        public array $widgets,
        public array $notes,
        public string $source,
    ) {}
}
