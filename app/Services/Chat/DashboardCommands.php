<?php

declare(strict_types=1);

namespace App\Services\Chat;

use App\Models\User;
use App\Services\Dashboards\DashboardDesigner;

/**
 * «Собери дашборд по продажам магазина 5 за месяц» в чате: просьба создать дашборд, а не вопрос к данным.
 *
 * Исполняет её код до агента (как WidgetCommands): состав предлагает модель, но каждый виджет проверяется по данным и по
 * правам автора (DashboardDesigner), а дашборд создаётся сразу версией 1 и принадлежит тому, кто спросил. В ответе — ссылка,
 * состав и то, что не вошло. Грамматика узкая: сообщение начинается с глагола «собери / создай / сделай / построй …»
 * и слова «дашборд»; вопрос («как собрать дашборд?») командой не считается.
 */
final class DashboardCommands
{
    private const MAX_LENGTH = 900;

    private const REQUEST = '/^(?:(?:пожалуйста|ну|а|и|давай|давайте|можешь|можете|можно|мне|нам|теперь)[\s,]+)*'
        .'(?:собер\p{L}*|созда\p{L}*|сдела\p{L}*|постро\p{L}*|подготов\p{L}*|нарису\p{L}*|сформиру\p{L}*|собра\p{L}*)\s+'
        .'(?:(?:мне|нам|для\s+меня)\s+)?(?:(?:новый|один|простой|небольшой|свой|интерактивный|красивый)\s+)*дашборд\p{L}*\s*(.*)$/isu';

    public function __construct(private readonly DashboardDesigner $designer) {}

    /**
     * @return array{reply: string, widgets: list<array<string, mixed>>, hidden: list<array<string, mixed>>, changed: bool, source: string}|null
     */
    public function handle(User $user, string $query): ?array
    {
        $text = trim($query);

        if ($text === '' || mb_strlen($text) > self::MAX_LENGTH || str_contains($text, '?') || preg_match(self::REQUEST, $text, $found) !== 1) {
            return null;
        }

        $description = trim((string) preg_replace('/^(?:по|для|про|о|об|на\s+тему|с|со|:|-|—)\s*/iu', '', trim($found[1], " \t.:;,-—")));

        if (mb_strlen($description) < 3) {
            return $this->reply('Опишите, что показать в дашборде, и я его соберу. Например: «собери дашборд по продажам магазина 5 за месяц» или «сделай дашборд по остаткам».');
        }

        try {
            $design = $this->designer->design($description, $user);
        } catch (\InvalidArgumentException $e) {
            return $this->reply('Не получилось собрать дашборд. '.$e->getMessage());
        }

        $dashboard = $this->designer->create($design, $user);
        $lines = array_map(static fn (array $widget): string => '- '.$widget['title'], $design->widgets);
        $reply = 'Собрала дашборд **«'.$dashboard->title.'»**: '.count($design->widgets).' '.self::widgets(count($design->widgets)).".\n\n"
            .implode("\n", $lines)."\n\n"
            .'['.'Открыть дашборд'.'](/dashboards/'.$dashboard->getKey().")\n\n"
            .($design->source === 'model' ? 'Состав предложила модель, но каждый виджет проверен по данным и вашим правам.' : 'Взят стандартный набор виджетов, каждый проверен по данным и вашим правам.')
            .' Числа дашборд пересчитывает при каждом открытии.';

        if ($design->notes !== []) {
            $reply .= "\n\nЧто не вошло или исправлено:\n".implode("\n", array_map(static fn (string $note): string => '- '.$note, $design->notes));
        }

        return $this->reply($reply);
    }

    /**
     * @return array{reply: string, widgets: list<array<string, mixed>>, hidden: list<array<string, mixed>>, changed: bool, source: string}
     */
    private function reply(string $text): array
    {
        return ['reply' => $text, 'widgets' => [], 'hidden' => [], 'changed' => false, 'source' => 'dashboard'];
    }

    private static function widgets(int $count): string
    {
        $last = $count % 10;
        $tens = $count % 100;

        return $tens >= 11 && $tens <= 14 ? 'виджетов' : match (true) {
            $last === 1 => 'виджет',
            $last >= 2 && $last <= 4 => 'виджета',
            default => 'виджетов',
        };
    }
}
