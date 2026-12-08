<?php

declare(strict_types=1);

namespace App\Services\Uploads;

/**
 * Заголовки и строки файла → белый список столбцов.
 *
 * Ровно то же правило, что и у прямого SQL-подключения (SearchesTheSqlSource):
 * имена столбцов берутся из данных, а не придумываются моделью. Разница
 * в том, что у файла имена приходят как попало — «Выручка, руб.», «№»,
 * два одинаковых заголовка подряд, — и их сперва нужно свести к безопасным
 * идентификаторам. Само сведение делается один раз при загрузке и потом
 * не меняется: DatasetQueryTool знает только те имена, что здесь получились.
 *
 * Транслитерация — своей таблицей, не iconv(): в проекте уже стоило
 * диагностики то, что поведение с кириллицей зависит от системной
 * локали (см. память проекта про curl из Git Bash). Здесь результат
 * обязан быть одним и тем же на любой машине.
 */
final class DatasetSchemaBuilder
{
    private const TRANSLIT = [
        'а' => 'a', 'б' => 'b', 'в' => 'v', 'г' => 'g', 'д' => 'd', 'е' => 'e', 'ё' => 'e',
        'ж' => 'zh', 'з' => 'z', 'и' => 'i', 'й' => 'i', 'к' => 'k', 'л' => 'l', 'м' => 'm',
        'н' => 'n', 'о' => 'o', 'п' => 'p', 'р' => 'r', 'с' => 's', 'т' => 't', 'у' => 'u',
        'ф' => 'f', 'х' => 'h', 'ц' => 'c', 'ч' => 'ch', 'ш' => 'sh', 'щ' => 'sch', 'ъ' => '',
        'ы' => 'y', 'ь' => '', 'э' => 'e', 'ю' => 'yu', 'я' => 'ya',
    ];

    /**
     * @param  list<string>  $headers
     * @param  list<list<mixed>>  $rows
     * @return list<array{name: string, label: string, type: string}>
     */
    public function build(array $headers, array $rows): array
    {
        $used = [];
        $columns = [];

        foreach ($headers as $index => $label) {
            $name = $this->uniqueName($this->slugify($label), $used);
            $used[$name] = true;

            $columns[] = [
                'name' => $name,
                'label' => $label,
                'type' => $this->inferType($this->sampleColumn($rows, $index)),
            ];
        }

        return $columns;
    }

    private function slugify(string $label): string
    {
        $lower = mb_strtolower(trim($label));
        $translit = strtr($lower, self::TRANSLIT);
        $ascii = (string) preg_replace('/[^a-z0-9]+/u', '_', $translit);
        $ascii = trim($ascii, '_');
        $ascii = mb_substr($ascii, 0, 48);

        if ($ascii === '' || ! preg_match('/^[a-z]/', $ascii)) {
            $ascii = 'col_'.$ascii;
        }

        return rtrim($ascii, '_') === '' ? 'col' : $ascii;
    }

    /**
     * @param  array<string, true>  $used
     */
    private function uniqueName(string $name, array $used): string
    {
        if (! isset($used[$name])) {
            return $name;
        }

        for ($suffix = 2; ; $suffix++) {
            $candidate = $name.'_'.$suffix;

            if (! isset($used[$candidate])) {
                return $candidate;
            }
        }
    }

    /**
     * @param  list<list<mixed>>  $rows
     * @return list<string>
     */
    private function sampleColumn(array $rows, int $index): array
    {
        $limit = (int) config('uploads.type_sample_rows');
        $values = [];

        foreach ($rows as $row) {
            if (count($values) >= $limit) {
                break;
            }

            $value = $row[$index] ?? null;
            $text = trim((string) $value);

            if ($text !== '') {
                $values[] = $text;
            }
        }

        return $values;
    }

    /**
     * Число или дата — только если ими оказались хотя бы девять из десяти
     * непустых значений. Порог ниже единицы намеренно: одна ячейка
     * с опечаткой или примечанием не должна превращать весь столбец
     * в текст, где числа могло бы посчитать.
     *
     * @param  list<string>  $samples
     */
    private function inferType(array $samples): string
    {
        if ($samples === []) {
            return 'string';
        }

        $total = count($samples);
        $numeric = 0;
        $date = 0;

        foreach ($samples as $value) {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
                $date++;
            } elseif (is_numeric(str_replace(',', '.', $value))) {
                $numeric++;
            }
        }

        if ($date / $total >= 0.9) {
            return 'date';
        }

        if ($numeric / $total >= 0.9) {
            return 'number';
        }

        return 'string';
    }
}
