<?php

declare(strict_types=1);

namespace App\Services\Evaluation;

/**
 * Сценарий оценки: один вопрос или цепочка вопросов диалога с эталоном для каждого шага.
 *
 * Эталон шага — либо числа/строки, посчитанные собственным SQL оценки, либо ожидаемое поведение
 * (уточнить, отказать, сообщить об отсутствии данных, нулевой результат), когда «правильного числа» нет.
 *
 * @phpstan-type Expectation array{
 *     kind: string,
 *     behavior: string,
 *     items: list<array{label: ?string, value: float, unit: string}>,
 *     ordered: bool,
 *     total_rows: ?int,
 *     table: ?string,
 *     period: ?array{start: string, end: string},
 *     literals: list<string>,
 *     widgets: list<string>,
 *     any_of: list<list<array{label: ?string, value: float, unit: string}>>,
 *     text_has: list<string>,
 *     notes: string,
 *     sql: list<string>
 * }
 */
final class Scenario
{
    /**
     * @param  list<array{question: string, expect: array<string, mixed>}>  $turns
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        public readonly string $id,
        public readonly string $class,
        public readonly string $template,
        public readonly string $language,
        public readonly array $turns,
        public readonly string $role = 'admin',
        public readonly array $meta = [],
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'class' => $this->class,
            'template' => $this->template,
            'language' => $this->language,
            'role' => $this->role,
            'turns' => $this->turns,
            'meta' => $this->meta,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            (string) $data['id'],
            (string) $data['class'],
            (string) $data['template'],
            (string) $data['language'],
            (array) $data['turns'],
            (string) ($data['role'] ?? 'admin'),
            (array) ($data['meta'] ?? []),
        );
    }
}
