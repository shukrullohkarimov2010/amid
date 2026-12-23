<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Exceptions\UnknownFilterNameException;
use App\Http\Controllers\Controller;
use App\Http\Requests\AlertRuleStoreRequest;
use App\Models\AlertRule;
use App\Models\User;
use App\Services\Alerts\AlertEvaluator;
use App\Services\Alerts\ScheduleSlots;
use App\Services\Dashboards\MeasureCatalog;
use App\Services\Dashboards\QuerySpecBuilder;
use App\Services\Dashboards\WidgetSpec;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Правила оповещений: создание, включение и выключение, проверка «прямо сейчас», удаление. Только свои.
 *
 * Правило проверяется по правам владельца: создавая его, пользователь выбирает только те показатели, что открыты
 * его роли, а область по категориям и магазинам ставит сам инструмент при каждой проверке.
 */
final class AlertsRulesController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly MeasureCatalog $catalog,
        private readonly QuerySpecBuilder $specs,
        private readonly AlertEvaluator $evaluator,
    ) {}

    public function create(Request $request): View
    {
        /** @var User $user */
        $user = $request->user();
        $measures = $this->catalog->measuresFor($user);

        return view('alerts.rule-form', [
            'measureCatalog' => $measures,
            'periods' => WidgetSpec::PERIOD_LABELS,
            'operators' => ['<' => 'меньше', '<=' => 'не больше', '>' => 'больше', '>=' => 'не меньше', '=' => 'равно', '!=' => 'не равно'],
            'timezone' => ScheduleSlots::timezoneTitle(),
        ]);
    }

    public function store(AlertRuleStoreRequest $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $data = $request->validated();

        try {
            // Правило сравнивает одно число: разреза нет, период и отбор — из формы.
            $spec = $this->specs->build([
                'measures' => [$data['measure']],
                'period' => $data['period'] ?? null,
                'store' => $data['store'] ?? null,
                'category' => $data['category'] ?? null,
                'title' => $data['name'],
            ], $user);
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages([$e instanceof UnknownFilterNameException ? $e->field : 'measure' => $e->getMessage()]);
        }

        [, $measure] = $this->catalog->parse($data['measure']);

        $rule = AlertRule::query()->create([
            'user_id' => $user->getKey(),
            'name' => trim($data['name']),
            'spec' => ['tool' => $spec['tool'], 'arguments' => $spec['arguments']],
            'measure' => $measure,
            'operator' => $data['operator'],
            'threshold' => (float) $data['threshold'],
            'schedule_kind' => $data['schedule_kind'],
            'schedule_time' => $data['schedule_kind'] === AlertRule::SCHEDULE_HOURLY ? null : $data['schedule_time'],
            'channels' => array_values(array_unique($data['channels'])),
            'is_active' => true,
            'cooldown_minutes' => (int) ($data['cooldown_minutes'] ?? 1440),
        ]);

        // Первая проверка сразу: так видно, работает ли правило (найден ли магазин, открыты ли данные), не дожидаясь расписания.
        $this->evaluator->check($rule);
        $rule->refresh();

        return redirect()->route('alerts.index')->with('toast', 'Правило создано. Состояние: '.mb_strtolower($rule->stateLabel()).'.')->with('tab', 'rules');
    }

    public function toggle(AlertRule $rule): RedirectResponse
    {
        $this->authorize('manage', $rule);

        $rule->forceFill(['is_active' => ! $rule->is_active])->save();

        return redirect()->route('alerts.index')->with('toast', $rule->is_active ? 'Правило включено.' : 'Правило выключено.')->with('tab', 'rules');
    }

    /**
     * Присылать ли уведомления по правилу на почту владельца. Канал «в приложении» не пропадает: хотя бы один канал остаётся всегда.
     */
    public function toggleMail(AlertRule $rule): RedirectResponse
    {
        $this->authorize('manage', $rule);

        $channels = array_values((array) $rule->channels);

        if ($rule->sendsMail()) {
            $channels = array_values(array_diff($channels, [AlertRule::CHANNEL_MAIL]));
            $channels = $channels === [] ? [AlertRule::CHANNEL_IN_APP] : $channels;
            $toast = 'Письма больше не приходят: только в приложении.';
        } else {
            $channels = array_values(array_unique([...$channels, AlertRule::CHANNEL_MAIL]));
            $email = trim((string) $rule->owner?->email);
            $toast = $email === '' ? 'Включено, но в учётной записи не указана почта — письмо отправить некуда.' : 'Теперь уведомления приходят и на почту '.$email.'.';
        }

        $rule->forceFill(['channels' => $channels])->save();

        return redirect()->route('alerts.index')->with('toast', $toast)->with('tab', 'rules');
    }

    public function check(AlertRule $rule): RedirectResponse
    {
        $this->authorize('manage', $rule);

        $this->evaluator->check($rule);
        $rule->refresh();

        return redirect()->route('alerts.index')->with('toast', 'Проверено. Состояние: '.mb_strtolower($rule->stateLabel()).'.')->with('tab', 'rules');
    }

    public function destroy(AlertRule $rule): RedirectResponse
    {
        $this->authorize('manage', $rule);

        $rule->delete();

        return redirect()->route('alerts.index')->with('toast', 'Правило удалено вместе с его событиями.')->with('tab', 'rules');
    }
}
