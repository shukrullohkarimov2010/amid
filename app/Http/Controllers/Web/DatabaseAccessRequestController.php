<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Enums\DatabaseAccessStatus;
use App\Http\Controllers\Controller;
use App\Models\DatabaseAccessRequest;
use App\Models\OneCSetting;
use App\Rules\SafeDatabaseHost;
use App\Services\Data\DatabaseAccessService;
use App\Services\Data\OneCMysqlProbe;
use App\Services\Data\SqlGrantService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Запросы на подключение базы данных: подача, ответ администратора, отзыв.
 *
 * Запрос видят только администратор и его автор: чужой запрос неотличим
 * от несуществующего (404). Отвечает только администратор, и только он вводит
 * логин и пароль — в запросе пароля нет.
 */
final class DatabaseAccessRequestController extends Controller
{
    private const MY_REQUESTS_PER_PAGE = 15;

    private const INBOX_PER_PAGE = 20;

    public function __construct(private readonly DatabaseAccessService $access) {}

    /** Мои запросы; администратору — входящие. */
    public function index(Request $request): View|RedirectResponse
    {
        $user = $request->user();

        if (Gate::forUser($user)->allows('manage-one-c')) {
            return redirect()->route('db-access.inbox');
        }

        DatabaseAccessRequest::expireOverdue();

        $requests = DatabaseAccessRequest::query()
            ->requestedBy($user)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(self::MY_REQUESTS_PER_PAGE);

        return view('db-access.index', [
            'requests' => $requests,
            'canRequest' => Gate::forUser($user)->allows('request-db-access'),
        ]);
    }

    public function create(): View
    {
        return view('db-access.create', ['drivers' => OneCSetting::SQL_DRIVERS]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'db_driver' => ['required', 'string', Rule::in(array_keys(OneCSetting::SQL_DRIVERS))],
            'host' => ['required', 'string', 'max:255', new SafeDatabaseHost],
            'port' => ['required', 'integer', 'between:1,65535'],
            // «;» и «=» в имени дописали бы свои параметры в строку подключения.
            'database' => ['required', 'string', 'max:'.OneCMysqlProbe::DATABASE_MAX_LENGTH, 'regex:'.OneCMysqlProbe::IDENTIFIER_PATTERN],
            'purpose' => ['nullable', 'string', 'max:1000'],
        ]);

        $created = $this->access->submit($request->user(), $validated);

        return redirect()
            ->route('db-access.show', $created)
            ->with('status', 'Запрос отправлен администратору. Ответ придёт сюда: значок в шапке покажет, когда он появится.');
    }

    /** Входящие запросы для администратора. */
    public function inbox(Request $request): View
    {
        DatabaseAccessRequest::expireOverdue();

        $allowed = [...array_map(static fn (DatabaseAccessStatus $case): string => $case->value, DatabaseAccessStatus::cases()), 'all'];
        $status = (string) $request->query('status', DatabaseAccessStatus::Pending->value);

        if (! in_array($status, $allowed, true)) {
            $status = DatabaseAccessStatus::Pending->value;
        }

        $requests = DatabaseAccessRequest::query()
            ->with('requester:id,name,email')
            ->when($status !== 'all', fn ($query) => $query->where('status', $status))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(self::INBOX_PER_PAGE)
            ->withQueryString();

        $byStatus = DatabaseAccessRequest::query()
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $counts = [];

        foreach (DatabaseAccessStatus::cases() as $case) {
            $counts[$case->value] = (int) ($byStatus[$case->value] ?? 0);
        }

        $counts['all'] = array_sum($counts);

        return view('db-access.inbox', [
            'requests' => $requests,
            'status' => $status,
            'counts' => $counts,
            'currentConnection' => $this->currentConnection(),
        ]);
    }

    public function show(Request $request, DatabaseAccessRequest $databaseAccessRequest): View
    {
        $user = $request->user();

        // Чужой запрос неотличим от несуществующего.
        abort_unless($user->can('view', $databaseAccessRequest), 404);

        $databaseAccessRequest->expireIfOverdue();

        $isAdmin = Gate::forUser($user)->allows('manage-one-c');
        $isAuthor = (int) $databaseAccessRequest->requester_id === (int) $user->getKey();

        // Ответ открыт автором — значок в шапке гаснет.
        if ($isAuthor && $databaseAccessRequest->requester_seen_at === null && $databaseAccessRequest->status->isAnswer()) {
            $databaseAccessRequest->forceFill(['requester_seen_at' => now()])->saveQuietly();
        }

        $databaseAccessRequest->load(['requester:id,name,email', 'decider:id,name']);

        $active = $isAdmin ? OneCSetting::getActive() : null;

        return view('db-access.show', [
            'requestModel' => $databaseAccessRequest,
            'currentConnection' => $isAdmin ? $this->currentConnection($active) : null,
            'canAnswer' => $isAdmin && $databaseAccessRequest->isPending(),
            'canCancel' => $user->can('cancel', $databaseAccessRequest),
            'canRevoke' => $isAdmin
                && $databaseAccessRequest->status === DatabaseAccessStatus::Approved
                && $active !== null
                && $databaseAccessRequest->one_c_setting_id !== null
                && (int) $active->getKey() === (int) $databaseAccessRequest->one_c_setting_id,
            'connectionWarnings' => (array) session('connectionWarnings', []),
            'drivers' => OneCSetting::SQL_DRIVERS,
        ]);
    }

    /** Проверить подключение с учётной записью, не сохраняя ничего. */
    public function test(Request $request, DatabaseAccessRequest $databaseAccessRequest): JsonResponse
    {
        $databaseAccessRequest->expireIfOverdue();

        if (! $databaseAccessRequest->isPending()) {
            return response()->json([
                'ok' => false,
                'message' => 'Запрос уже закрыт — проверять подключение незачем.',
                'warnings' => [],
                'hasWritePrivileges' => false,
                'tables' => null,
            ], 409);
        }

        $validator = Validator::make($request->all(), [
            'username' => ['required', 'string', 'max:'.OneCMysqlProbe::USERNAME_MAX_LENGTH, 'regex:'.OneCMysqlProbe::IDENTIFIER_PATTERN],
            'password' => ['required', 'string', 'max:500'],
        ], [], ['username' => 'логин', 'password' => 'пароль']);

        if ($validator->fails()) {
            return response()->json([
                'ok' => false,
                'message' => (string) $validator->errors()->first(),
                'warnings' => [],
                'hasWritePrivileges' => false,
                'tables' => null,
            ], 422);
        }

        $result = $this->access->check(
            $databaseAccessRequest,
            (string) $request->input('username'),
            (string) $request->input('password'),
        );

        return response()->json($result);
    }

    /**
     * «Выдать права здесь»: выдать право чтения учётной записи по этому запросу.
     *
     * Адрес, порт и база берутся из запроса, а не от формы. Учётная запись администратора СУБД вводится
     * один раз и нигде не сохраняется. Ответ всегда JSON, без возврата на форму с введёнными значениями.
     */
    public function grant(Request $request, DatabaseAccessRequest $databaseAccessRequest, SqlGrantService $grants): JsonResponse
    {
        $databaseAccessRequest->expireIfOverdue();

        if (! $databaseAccessRequest->isPending()) {
            return response()->json(['ok' => false, 'message' => 'Запрос уже закрыт — выдавать права по нему незачем.'], 409);
        }

        $validator = Validator::make($request->all(), [
            ...SqlGrantService::rules(),
            // Пароль учётной записи для чтения нужен только для проверки подключения после выдачи.
            'password' => ['nullable', 'string', 'max:500'],
        ], [], SqlGrantService::attributes());

        if ($validator->fails()) {
            return response()->json(['ok' => false, 'message' => (string) $validator->errors()->first(), 'errors' => $validator->errors()], 422);
        }

        $targetUser = (string) $request->input('target_username');
        $readerPassword = (string) $request->input('password', '');

        $outcome = $grants->grant(
            $request->user(),
            [
                'driver' => $databaseAccessRequest->db_driver,
                'host' => $databaseAccessRequest->host,
                'port' => $databaseAccessRequest->port,
                'database' => $databaseAccessRequest->database,
            ],
            $targetUser,
            (string) $request->input('account_host'),
            (string) $request->input('admin_username'),
            (string) $request->input('admin_password'),
            fn (): ?array => $readerPassword === ''
                ? null
                : Arr::only($this->access->check($databaseAccessRequest, $targetUser, $readerPassword), ['ok', 'message']),
        );

        return response()->json($outcome['body'], $outcome['status']);
    }

    public function approve(Request $request, DatabaseAccessRequest $databaseAccessRequest): RedirectResponse
    {
        $validated = $request->validate([
            'username' => ['required', 'string', 'max:'.OneCMysqlProbe::USERNAME_MAX_LENGTH, 'regex:'.OneCMysqlProbe::IDENTIFIER_PATTERN],
            'password' => ['required', 'string', 'max:500'],
            'confirm_replace' => ['nullable', 'boolean'],
            'accept_write_risk' => ['nullable', 'boolean'],
            'comment' => ['nullable', 'string', 'max:1000'],
        ]);

        $databaseAccessRequest->expireIfOverdue();

        if (! $databaseAccessRequest->isPending()) {
            abort(409, $databaseAccessRequest->status === DatabaseAccessStatus::Expired
                ? 'Срок запроса истёк.'
                : 'Запрос уже закрыт: '.mb_strtolower($databaseAccessRequest->status->label()).'.');
        }

        // Отказы идут исключением валидации: из формы — возврат с ошибками (пароль
        // в форму не возвращается: он в dontFlash), из JSON — 422.
        if (OneCSetting::getActive()?->hasMysqlConnection() && ! $request->boolean('confirm_replace')) {
            throw ValidationException::withMessages([
                'confirm_replace' => 'Подключение уже настроено: подтвердите, что новое заменит текущее.',
            ]);
        }

        $result = $this->access->check($databaseAccessRequest, $validated['username'], $validated['password']);

        if (! $result['ok']) {
            throw ValidationException::withMessages(['connection' => $result['message']]);
        }

        if ($result['hasWritePrivileges'] && ! $request->boolean('accept_write_risk')) {
            session()->flash('connectionWarnings', $result['warnings']);

            throw ValidationException::withMessages([
                'accept_write_risk' => 'У учётной записи есть права на запись: подтвердите риск или возьмите учётную запись только для чтения.',
            ]);
        }

        $this->access->grant(
            $databaseAccessRequest,
            $request->user(),
            $validated['username'],
            $validated['password'],
            $validated['comment'] ?? null,
        );

        return redirect()
            ->route('db-access.show', $databaseAccessRequest)
            ->with('status', 'Подключение сохранено вместо прежнего. Данные в чат автоматически не загружаются — запустите загрузку на странице «1С».');
    }

    public function reject(Request $request, DatabaseAccessRequest $databaseAccessRequest): RedirectResponse
    {
        $validated = $request->validate([
            'comment' => ['nullable', 'string', 'max:1000'],
        ]);

        $databaseAccessRequest->expireIfOverdue();

        $this->access->reject($databaseAccessRequest, $request->user(), $validated['comment'] ?? null);

        return redirect()
            ->route('db-access.show', $databaseAccessRequest)
            ->with('status', 'Запрос отклонён.');
    }

    public function revoke(Request $request, DatabaseAccessRequest $databaseAccessRequest): RedirectResponse
    {
        $validated = $request->validate([
            'comment' => ['nullable', 'string', 'max:1000'],
        ]);

        $this->access->revoke($databaseAccessRequest, $request->user(), $validated['comment'] ?? null);

        return redirect()
            ->route('db-access.show', $databaseAccessRequest)
            ->with('status', 'Подключение отозвано: SQL-доступ из настроек 1С убран.');
    }

    public function cancel(Request $request, DatabaseAccessRequest $databaseAccessRequest): RedirectResponse
    {
        $user = $request->user();

        abort_unless((int) $databaseAccessRequest->requester_id === (int) $user->getKey(), 404);

        $databaseAccessRequest->expireIfOverdue();

        abort_unless($user->can('cancel', $databaseAccessRequest), 409, 'Отменить можно только запрос, который ещё ждёт решения.');

        $this->access->cancel($databaseAccessRequest);

        return redirect()
            ->route('db-access.show', $databaseAccessRequest)
            ->with('status', 'Запрос отменён.');
    }

    /**
     * Что подключено сейчас: без пароля.
     *
     * @return array{host: string, database: string, username: string|null, port: int, driver: string}|null
     */
    private function currentConnection(?OneCSetting $active = null): ?array
    {
        $active ??= OneCSetting::getActive();

        if ($active === null || ! $active->hasMysqlConnection()) {
            return null;
        }

        return [
            'host' => (string) $active->mysql_host,
            'database' => (string) $active->mysql_database,
            'username' => $active->mysql_username,
            'port' => $active->sqlPort(),
            'driver' => $active->sqlDriver(),
        ];
    }
}
