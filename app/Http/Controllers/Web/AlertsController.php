<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\AlertEvent;
use App\Models\AlertRule;
use App\Models\ScheduledReport;
use App\Models\ScheduledReportRun;
use App\Models\User;
use App\Services\Alerts\Notices;
use App\Services\Dashboards\MeasureCatalog;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

/**
 * Страница «Оповещения»: правила, события и отчёты по расписанию — только свои.
 */
final class AlertsController extends Controller
{
    use AuthorizesRequests;

    /** Вкладки страницы. После действия страница открывается на той вкладке, где оно было сделано. */
    public const TABS = ['rules', 'events', 'reports'];

    /** Сколько прошлых событий показывать среди прочитанных. */
    private const HISTORY = 20;

    /** Сколько последних событий правила показывать в раскрытой строке. */
    private const RECENT_PER_RULE = 3;

    public function __construct(private readonly MeasureCatalog $catalog) {}

    public function index(Request $request): View
    {
        /** @var User $user */
        $user = $request->user();

        $unread = AlertEvent::query()->ofUser($user)->unread()->with('rule')->orderByDesc('triggered_at')->orderByDesc('id')->get();
        $history = AlertEvent::query()->ofUser($user)->whereNotNull('read_at')->with('rule')->orderByDesc('triggered_at')->orderByDesc('id')->limit(self::HISTORY)->get();

        // Последние события на правило — для раскрытой строки. Одним запросом, без запроса на каждое правило.
        $recent = AlertEvent::query()->ofUser($user)->orderByDesc('triggered_at')->orderByDesc('id')->limit(300)->get()
            ->groupBy('rule_id')
            ->map(fn ($events) => $events->take(self::RECENT_PER_RULE)->values());

        // Готовые отчёты по расписанию — на той же вкладке «События», что и срабатывания правил.
        $withNotices = Notices::reportNoticesAvailable();
        $reportNotices = $withNotices ? Notices::unreadReports($user)->with('report')->orderByDesc('ran_at')->orderByDesc('id')->get() : new Collection;
        $readNotices = $withNotices
            ? ScheduledReportRun::query()->ofUser($user)->where('notify', true)->whereNotNull('read_at')->with('report')->orderByDesc('ran_at')->orderByDesc('id')->limit(self::HISTORY)->get()
            : new Collection;

        $requested = $request->query('tab', $request->session()->get('tab'));

        return view('alerts.index', [
            'unread' => $unread,
            'history' => $history,
            'reportNotices' => $reportNotices,
            'readNotices' => $readNotices,
            'recent' => $recent,
            'unreadByRule' => $unread->groupBy('rule_id'),
            'rules' => AlertRule::query()->where('user_id', $user->getKey())->orderBy('name')->get(),
            'reports' => ScheduledReport::query()->where('user_id', $user->getKey())->with(['runs' => fn ($query) => $query->limit(1)])->orderBy('name')->get(),
            'canQuery' => $this->catalog->canQuery($user),
            'tab' => is_string($requested) && in_array($requested, self::TABS, true) ? $requested : 'rules',
            // Вкладка назначена сервером (действие или ссылка с колокольчика): тогда запомненная в адресе (#events) её не перебивает.
            'tabForced' => is_string($requested) && in_array($requested, self::TABS, true),
        ]);
    }

    public function read(AlertEvent $event): RedirectResponse
    {
        $this->authorize('manage', $event);

        if ($event->read_at === null) {
            $event->forceFill(['read_at' => now()])->save();
        }

        return redirect()->route('alerts.index')->with('tab', $this->returnTab('events'));
    }

    /**
     * Отметить прочитанными выбранные события: повтор из свёрнутой строки или все события одного правила.
     * Чужое или несуществующее — 404, как у одиночного «Прочитано»: проверяется каждый номер, а не только первый.
     */
    public function readMany(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $ids = array_values(array_unique(array_map('intval', (array) $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:500'],
            'ids.*' => ['integer'],
        ])['ids'])));

        $own = AlertEvent::query()->ofUser($user)->whereIn('id', $ids)->pluck('id')->all();
        abort_if(count($own) !== count($ids), 404);

        AlertEvent::query()->whereIn('id', $own)->whereNull('read_at')->update(['read_at' => now()]);

        return redirect()->route('alerts.index')->with('tab', $this->returnTab('events'));
    }

    /**
     * «Прочитано» у уведомления об отчёте. Чужой запуск — 404, как и всё чужое на этой странице.
     */
    public function readReportRun(ScheduledReportRun $run): RedirectResponse
    {
        $this->authorize('manage', $run);

        if ($run->read_at === null) {
            $run->forceFill(['read_at' => now()])->save();
        }

        return redirect()->route('alerts.index')->with('tab', 'events');
    }

    public function readAll(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        AlertEvent::query()->ofUser($user)->unread()->update(['read_at' => now()]);
        Notices::markAllReportsRead($user);

        return redirect()->route('alerts.index')->with('toast', 'Все события отмечены прочитанными.')->with('tab', 'events');
    }

    /**
     * Вкладка, на которую вернуться: из формы (`return_tab`), иначе заданная по умолчанию.
     */
    private function returnTab(string $default): string
    {
        $tab = request()->input('return_tab');

        return is_string($tab) && in_array($tab, self::TABS, true) ? $tab : $default;
    }
}
