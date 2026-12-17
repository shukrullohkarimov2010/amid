<?php

declare(strict_types=1);

namespace App\Services\Agent;

use App\Support\EditDistance;

/** Подсказки для поиска по доступным названиям, без назначения категорий отделам. */
final class CatalogMatcher
{
    /** @var array<string, string> */
    private const FAMILIES = [
        'химия|бытовая химия|хозхимия|химия бытовая|средства для уборки' => 'бытов\p{L}* хим|хими\p{L}* бытов|стиральн\p{L}* порош|(?:гел|средств)\p{L}* для стир|отбеливател|пятновыводител|чистящ\p{L}* (?:средств|порош|крем)|средств\p{L}* для чистк|(?:гел|жидкост|средств)\p{L}* для (?:мытья )?посуд|капсул\p{L}* для посудомоеч',
        'молочка|молочная продукция|молочные продукты|молочный' => 'молочн\p{L}* (?:продукт|продукц)|^молоко\b|^кефир|^йогурт|^сметан|^ряженк|^творог|^простокваш',
        'кондитерка|кондитерские изделия|сладости' => 'кондитерск\p{L}* издел|^шоколад\b|^конфет|^мармелад|^зефир|^печенье|^вафл|^пряник',
        'безалкогольные напитки|напитки безалкогольные|прохладительные напитки' => 'напитк\p{L}* безалкогольн|безалкогольн\p{L}* напитк|^сок\b|^нектар|^лимонад|газированн\p{L}* напитк|^ягодно фруктовые газирован',
        'стирка|средства для стирки' => 'стиральн\p{L}* порош|(?:гел|средств)\p{L}* для стир|отбеливател|пятновыводител',
        'канцтовары|канцелярия|школьные принадлежности' => 'канцеляр|^тетрад|^блокнот|^карандаш|^ручк\p{L}* (?:шариков|гелев)|^фломастер',
        'зоотовары|товары для животных|товары для питомцев' => 'зоотовар|для (?:кошек|собак|котят|щенков|животных|питомцев)',
        'бытовая техника|электробытовая техника' => 'бытов\p{L}* техник|^электрическ\p{L}* чайник|^микроволнов|^пылесос|^тостер|^блендер',
    ];

    /** @return array{kind:string, name:string}|null */
    public static function request(string $question): ?array
    {
        $q = mb_strtolower($question);
        if (preg_match('/\b(?:товар(?:а|у|ом)?|позици[ияю]|продукт(?:а|у|ом)?)\s+(?:«([^»]{6,90})»|[“"]([^”"]{6,90})[”"])/u', $q, $product)) {
            return ['kind' => 'product', 'name' => trim($product[1] !== '' ? $product[1] : $product[2])];
        }
        if (! preg_match('/\b(отдел(?:а|у|ом|е)?|секци[яиюе]|категори[яиюе]|товарн\p{L}* групп[аыуе])\s+(?:[«“"]([^»”"]+)[»”"]|([\p{L}\d][\p{L}\d -]*))/u', $q, $m)) {
            return null;
        }
        $name = $m[2] !== '' ? $m[2] : preg_split('/\s+(?:за|в|на|по|из|с|со|для магазина|у|от|до|лучше|хуже|самые|имели|прода\p{L}*|пользу\p{L}*|которые|сравн\p{L}*|покажи|какие|топ|и дай|и покажи|и сравни|вчера|сегодня|январ\p{L}*|феврал\p{L}*|март\p{L}*|апрел\p{L}*|ма[йяе]|ию[нл]\p{L}*|август\p{L}*|сентябр\p{L}*|октябр\p{L}*|ноябр\p{L}*|декабр\p{L}*)\b/u', $m[3])[0];
        $name = trim($name);
        if (mb_strlen($name) < 3 || mb_strlen($name) > 90 || preg_match('/^(?:с\s|в\s|на\s|по\s|для\s|кроме\b|где\b|котор|самы|все|магазин|есть|товары?$|выручк|продаж|за |больше|меньше|был|как|сколько|подраздел)/u', $name)) {
            return null;
        }

        return ['kind' => preg_match('/^(?:отдел|секци)/u', $m[1]) ? 'department' : 'category', 'name' => $name];
    }

    /**
     * @param  list<string>  $labels
     * @return array{type:string, names:list<string>}
     */
    public static function match(string $name, array $labels, bool $families = true): array
    {
        $needle = self::normalize($name);
        $tokens = self::tokens($needle);
        if ($tokens === []) {
            return ['type' => 'missing', 'names' => []];
        }
        $best = [];
        $raw = mb_strtolower(trim($name));
        $exact = array_values(array_filter(array_unique($labels), static fn (string $label): bool => mb_strtolower(trim($label)) === $raw));
        if ($exact !== []) {
            return ['type' => count($exact) === 1 ? 'exact' : 'ambiguous', 'names' => $exact];
        }
        $score = PHP_INT_MAX;
        $related = [];
        $pattern = null;
        $mapped = $families ? ProductGroups::categoriesForLookup($name) : [];
        if ($families) {
            foreach (self::FAMILIES as $aliases => $expression) {
                foreach (explode('|', $aliases) as $alias) {
                    if (self::tokens($alias) === $tokens) {
                        $pattern = $expression;
                        break 2;
                    }
                }
            }
        }
        foreach (array_unique($labels) as $label) {
            $text = self::normalize($label);
            if ($text === '' || $needle === '') {
                continue;
            }
            $candidate = self::tokens($text);
            if ($tokens === $candidate) {
                $distance = $needle === $text ? 0 : 1;
            } elseif (mb_strlen($needle) >= 6 && count($candidate) === count($tokens)
                && self::oneEdit($needle, $text)) {
                $distance = self::oneEdit($raw, mb_strtolower(trim($label))) ? 2 : 3;
            } else {
                if ($pattern !== null && preg_match('/(?:^|\s)(?:'.$pattern.')/u', $text)) {
                    $related[] = $label;
                } elseif ($pattern === null && $tokens !== [] && ! array_diff($tokens, $candidate)) {
                    $related[] = $label;
                }

                continue;
            }
            if ($distance < $score) {
                $score = $distance;
                $best = [];
            }
            if ($distance === $score) {
                $best[] = $label;
            }
        }
        if ($best !== []) {
            return ['type' => count($best) === 1 ? 'variant' : 'ambiguous', 'names' => $best];
        }

        if ($mapped !== []) {
            $visible = array_values(array_intersect($labels, array_merge(...array_values($mapped))));
            if ($visible !== []) {
                $additional = array_values(array_diff($related, $visible));

                return ['type' => $additional === [] ? 'family' : 'ambiguous', 'names' => [...$visible, ...$additional]];
            }
        }

        return ['type' => match (true) {
            $related === [] => 'missing',
            $pattern !== null => 'family',
            count($related) === 1 => 'variant',
            default => 'ambiguous',
        }, 'names' => $related];
    }

    private static function normalize(string $text): string
    {
        return trim((string) preg_replace('/[^\p{L}\d]+/u', ' ', str_replace('ё', 'е', mb_strtolower($text))));
    }

    /** @return list<string> */
    private static function tokens(string $text): array
    {
        $words = array_values(array_diff(explode(' ', $text), ['', 'и', 'для', 'в', 'на']));
        foreach ($words as &$word) {
            if (preg_match('/^(?:ча[йяюе]|чаем)$/u', $word)) {
                $word = 'чай';

                continue;
            }
            $word = (string) preg_replace('/^(\p{L}{3,}?)(?:ыми|ими|ого|его|ому|ему|ая|ое|ые|ие|ый|ой|ий|ых|их|ую|ов|ам|ах|ии|ия|а|я|у|ы|и|е|о)$/u', '$1', $word);
        }
        unset($word);
        sort($words);

        return $words;
    }

    /** Одна вставка, пропуск, замена или перестановка соседних букв. Цифры должны совпадать. */
    private static function oneEdit(string $a, string $b): bool
    {
        if (abs(mb_strlen($a) - mb_strlen($b)) > 1 || preg_replace('/\D/u', '', $a) !== preg_replace('/\D/u', '', $b)) {
            return false;
        }

        return EditDistance::between($a, $b) === 1;
    }

    /** @param array{kind:string,name:string} $request */
    public static function withoutSelection(string $q, array $request): ?string
    {
        $name = preg_quote($request['name'], '/');
        $noun = match ($request['kind']) {
            'department' => 'отдел(?:а|у|ом|е)?|секци[яиюе]',
            'category' => 'категори[яиюе]|товарн\p{L}* групп[аыуе]',
            default => 'товар(?:а|у|ом)?|позици[ияю]|продукт(?:а|у|ом)?',
        };
        $rest = preg_replace('/\b(?:(?:на|в|из|у|по|для)\s+)?(?:'.$noun.')\s+[«“"]?'.$name.'[»”"]?(?!\p{L})/iu', ' ', $q, 1, $count);

        return $count === 1 ? trim((string) preg_replace('/\s+/u', ' ', (string) $rest)) : null;
    }

    public static function spellingVariant(string $requested, string $known): bool
    {
        $a = self::normalize($requested);
        $b = self::normalize($known);

        return mb_strlen($a) >= 6 && preg_replace('/\D+/u', '|', $a) === preg_replace('/\D+/u', '|', $b)
            && ($a === $b || self::oneEdit($a, $b));
    }
}
