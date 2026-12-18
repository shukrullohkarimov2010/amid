<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\AlertEvent;
use App\Models\AlertRule;
use App\Models\ScheduledReport;
use App\Models\User;
use App\Services\Dashboards\MeasureCatalog;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Страница «Оповещения»: непрочитанные события, правила и отчёты по расписанию — только свои.
 */
final class AlertsController extends Controller
{
    use AuthorizesRequests;

    /** Сколько прошлых событий показывать под непрочитанными. */
    private const HISTORY = 20;

    public function __construct(private readonly MeasureCatalog $catalog) {}

    public function index(Request $request): View
    {
        /** @var User $user */
        $user = $request->user();

        $unread = AlertEvent::query()->ofUser($user)->unread()->with('rule')->orderByDesc('triggered_at')->orderByDesc('id')->get();
        $history = AlertEvent::query()->ofUser($user)->whereNotNull('read_at')->with('rule')->orderByDesc('triggered_at')->orderByDesc('id')->limit(self::HISTORY)->get();

        return view('alerts.index', [
            'unread' => $unread,
            'history' => $history,
            'rules' => AlertRule::query()->where('user_id', $user->getKey())->orderBy('name')->get(),
            'reports' => ScheduledReport::query()->where('user_id', $user->getKey())->with(['runs' => fn ($query) => $query->limit(1)])->orderBy('name')->get(),
            'canQuery' => $this->catalog->canQuery($user),
        ]);
    }

    public function read(AlertEvent $event): RedirectResponse
    {
        $this->authorize('manage', $event);

        if ($event->read_at === null) {
            $event->forceFill(['read_at' => now()])->save();
        }

        return redirect()->route('alerts.index');
    }

    public function readAll(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        AlertEvent::query()->ofUser($user)->unread()->update(['read_at' => now()]);

        return redirect()->route('alerts.index')->with('toast', 'Все события отмечены прочитанными.');
    }
}
