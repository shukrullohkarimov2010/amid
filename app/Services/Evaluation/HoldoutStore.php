<?php

declare(strict_types=1);

namespace App\Services\Evaluation;

use RuntimeException;

/**
 * Замороженный holdout: деление по хэшу, хранение и проверка целостности.
 *
 * Сценарий попадает в holdout по детерминированному хэшу своего идентификатора, поэтому принадлежность не
 * меняется, когда набор растёт вместе с данными; сценарии, чей нормализованный текст есть и в рабочем наборе,
 * переносятся в рабочий набор (см. split). Заморозка записывает тексты holdout в storage/app/eval/holdout/
 * (каталог закрыт от git и не читается агентами №1 и №2), а манифест — список идентификаторов, seed, версию
 * генератора и отпечаток данных — фиксируется SHA-256. Хэш можно публиковать, тексты вопросов — нет.
 */
final class HoldoutStore
{
    /** Доля holdout в каждом классе, в процентах. */
    public const SHARE_PERCENT = 30;

    public function __construct(private readonly string $root) {}

    public static function default(): self
    {
        return new self(storage_path('app/eval'));
    }

    /** Версия правила деления: меняется, когда меняется состав наборов (кэш рабочего набора учитывает её). */
    public const SPLIT_VERSION = 'split-2-normalized-text';

    /**
     * Нормализованный текст вопроса: регистр, «ё», знаки по краям и пробелы не различают формулировки.
     */
    public static function normalize(string $text): string
    {
        $text = mb_strtolower($text);
        $text = str_replace('ё', 'е', $text);
        $text = (string) preg_replace('/\s+/u', ' ', $text);

        return trim($text, " \t\n\r.,;:!?«»\"'");
    }

    /**
     * Тексты вопросов сценария в нормализованном виде.
     *
     * @return list<string>
     */
    public static function normalizedTexts(Scenario $scenario): array
    {
        return array_values(array_unique(array_map(static fn (array $turn): string => self::normalize((string) $turn['question']), $scenario->turns)));
    }

    /**
     * Делит сценарии на рабочий набор и holdout: сначала по хэшу идентификатора, затем сценарий holdout, у которого
     * хотя бы один нормализованный текст совпал с текстом рабочего набора, уходит в рабочий набор (и так до
     * неподвижности: перенесённый сценарий приносит свои тексты). Ни один нормализованный текст не бывает в обоих наборах.
     *
     * @param  list<Scenario>  $scenarios
     * @return array{working: list<Scenario>, holdout: list<Scenario>}
     */
    public static function split(array $scenarios): array
    {
        $working = [];
        $holdout = [];

        foreach ($scenarios as $scenario) {
            if (self::isHoldout($scenario->id)) {
                $holdout[$scenario->id] = $scenario;
            } else {
                $working[$scenario->id] = $scenario;
            }
        }

        do {
            $workingTexts = [];

            foreach ($working as $scenario) {
                foreach (self::normalizedTexts($scenario) as $text) {
                    $workingTexts[$text] = true;
                }
            }

            $moved = false;

            foreach ($holdout as $id => $scenario) {
                if (array_filter(self::normalizedTexts($scenario), static fn (string $text): bool => isset($workingTexts[$text])) !== []) {
                    $working[$id] = $scenario;
                    unset($holdout[$id]);
                    $moved = true;
                }
            }
        } while ($moved);

        return ['working' => array_values($working), 'holdout' => array_values($holdout)];
    }

    /**
     * Принадлежит ли сценарий holdout по хэшу идентификатора (до дедупликации по тексту; итог даёт split()).
     */
    public static function isHoldout(string $scenarioId): bool
    {
        return hexdec(substr(hash('sha256', 'holdout|'.$scenarioId), 0, 8)) % 100 < self::SHARE_PERCENT;
    }

    public function directory(): string
    {
        return $this->root.'/holdout';
    }

    public function privateDirectory(): string
    {
        return $this->root.'/holdout-private';
    }

    public function exists(): bool
    {
        return is_file($this->directory().'/scenarios.json') && is_file($this->directory().'/manifest.json');
    }

    /**
     * Заморозить holdout. Повторная заморозка запрещена без явного разрешения.
     *
     * @param  list<Scenario>  $holdout
     * @param  array<string, mixed>  $context  seed, версия генератора, отпечаток данных
     * @return array{manifest_sha256: string, scenarios_sha256: string, count: int, by_class: array<string, int>}
     */
    public function freeze(array $holdout, array $context, bool $force = false): array
    {
        if ($this->exists() && ! $force) {
            throw new RuntimeException('Holdout уже заморожен: повторная заморозка разрешена только с --force (и меняет хэш манифеста).');
        }

        if (! is_dir($this->directory()) && ! mkdir($this->directory(), 0775, true) && ! is_dir($this->directory())) {
            throw new RuntimeException('Не удалось создать каталог holdout.');
        }

        $ids = array_map(static fn (Scenario $s): string => $s->id, $holdout);
        sort($ids);
        $byClass = [];

        foreach ($holdout as $scenario) {
            $byClass[$scenario->class] = ($byClass[$scenario->class] ?? 0) + 1;
        }

        ksort($byClass);
        $manifest = [
            'frozen_at' => date('c'),
            'generator_version' => $context['generator_version'] ?? ScenarioGenerator::VERSION,
            'seed' => $context['seed'] ?? null,
            'data_fingerprint' => $context['data_fingerprint'] ?? null,
            'share_percent' => self::SHARE_PERCENT,
            'count' => count($ids),
            'by_class' => $byClass,
            'ids' => $ids,
        ];
        $manifestJson = json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
        $scenariosJson = json_encode(array_map(static fn (Scenario $s): array => $s->toArray(), $holdout), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        file_put_contents($this->directory().'/manifest.json', $manifestJson);
        file_put_contents($this->directory().'/scenarios.json', $scenariosJson);

        return [
            'manifest_sha256' => hash('sha256', $manifestJson),
            'scenarios_sha256' => hash('sha256', $scenariosJson),
            'count' => count($ids),
            'by_class' => $byClass,
        ];
    }

    /**
     * Загрузить замороженный holdout и убедиться, что он не менялся с заморозки.
     *
     * @return list<Scenario>
     */
    public function load(?string $expectedManifestSha = null): array
    {
        if (! $this->exists()) {
            throw new RuntimeException('Holdout не заморожен: сначала php artisan eval:freeze-holdout.');
        }

        $manifestJson = (string) file_get_contents($this->directory().'/manifest.json');

        if ($expectedManifestSha !== null && ! hash_equals($expectedManifestSha, hash('sha256', $manifestJson))) {
            throw new RuntimeException('Манифест holdout изменён после заморозки: хэш не совпадает с зафиксированным.');
        }

        $manifest = json_decode($manifestJson, true, 512, JSON_THROW_ON_ERROR);
        $scenarios = json_decode((string) file_get_contents($this->directory().'/scenarios.json'), true, 512, JSON_THROW_ON_ERROR);
        $loaded = array_map(static fn (array $row): Scenario => Scenario::fromArray($row), $scenarios);
        $ids = array_map(static fn (Scenario $s): string => $s->id, $loaded);
        sort($ids);

        if ($ids !== $manifest['ids']) {
            throw new RuntimeException('Состав holdout не совпадает с манифестом.');
        }

        return $loaded;
    }

    public function manifestSha(): ?string
    {
        $path = $this->directory().'/manifest.json';

        return is_file($path) ? hash('sha256', (string) file_get_contents($path)) : null;
    }
}
