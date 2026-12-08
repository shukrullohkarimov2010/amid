@props(['user' => null, 'roles', 'departments'])

{{--
    Форма пользователя: одна на создание и правку.
    Создание — POST admin.users.store; правка — PUT admin.users.update (@method).
    Имена полей (name, email, role, department_id, password, password_confirmation)
    и маршруты те же, что были; значения при ошибке берутся из old().
--}}
@php
    $editing = $user !== null;
    $cancelUrl = $editing ? route('admin.users.show', $user) : route('admin.users.index');
    $control = fn (string $field): string => $errors->has($field) ? 'input input-invalid' : 'input';
@endphp

<form method="POST" action="{{ $editing ? route('admin.users.update', $user) : route('admin.users.store') }}" class="card">
    @csrf
    @if ($editing)
        @method('PUT')
    @endif

    <div class="divide-y divide-line">
        @if ($editing)
            <div class="flex items-center gap-4 bg-brand-50/60 px-5 py-4 sm:px-6">
                <x-page.avatar :name="$user->name" size="lg" />
                <div class="min-w-0">
                    <p class="truncate text-sm font-semibold text-graphite-950">{{ $user->name }}</p>
                    <p class="mt-0.5 text-xs text-graphite-600">
                        Уникальный ID: <span class="font-mono font-semibold text-brand-800">{{ $user->unique_id ?? '—' }}</span>
                        <span class="mx-1 text-graphite-400">·</span> ID в системе: #{{ $user->id }}
                    </p>
                </div>
            </div>
        @endif

        <fieldset class="p-5 sm:p-6">
            <legend class="sr-only">Учётная запись</legend>
            <div class="mb-5">
                <h2 class="card-title">Учётная запись</h2>
                <p class="field-hint !mt-1">Имя видно в интерфейсе, email используется для входа.</p>
            </div>

            <div class="grid gap-5 sm:grid-cols-2">
                <div>
                    <label class="label" for="name">Имя пользователя</label>
                    <input id="name" class="{{ $control('name') }}" type="text" name="name" value="{{ old('name', $user?->name) }}" required autofocus placeholder="Иван Иванов" @error('name') aria-invalid="true" @enderror>
                    <x-input-error :messages="$errors->get('name')" />
                </div>

                <div>
                    <label class="label" for="email">Email</label>
                    <input id="email" class="{{ $control('email') }}" type="email" name="email" value="{{ old('email', $user?->email) }}" required placeholder="user@company.com" @error('email') aria-invalid="true" @enderror>
                    <x-input-error :messages="$errors->get('email')" />
                </div>
            </div>
        </fieldset>

        <fieldset class="p-5 sm:p-6">
            <legend class="sr-only">Доступ</legend>
            <div class="mb-5">
                <h2 class="card-title">Доступ</h2>
                <p class="field-hint !mt-1">Роль определяет разделы и данные, доступные пользователю.</p>
            </div>

            <div class="grid gap-5 sm:grid-cols-2">
                <div>
                    <label class="label" for="role">Роль в системе</label>
                    <select id="role" class="{{ $control('role') }}" name="role" required @error('role') aria-invalid="true" @enderror>
                        <option value="">Выберите роль</option>
                        @foreach ($roles as $role)
                            <option value="{{ $role->value }}" @selected(old('role', $user?->getRoleNames()->first()) === $role->value)>{{ $role->label() }}</option>
                        @endforeach
                    </select>
                    <x-input-error :messages="$errors->get('role')" />
                </div>

                <div>
                    <label class="label" for="department_id">Отдел</label>
                    <select id="department_id" class="{{ $control('department_id') }}" name="department_id" @error('department_id') aria-invalid="true" @enderror>
                        <option value="">— Не привязан к отделу —</option>
                        @foreach ($departments as $department)
                            <option value="{{ $department->id }}" @selected((string) old('department_id', $user?->department_id) === (string) $department->id)>{{ $department->name }}</option>
                        @endforeach
                    </select>
                    <p class="field-hint">{{ $editing ? 'Для администраторов отдел не требуется и будет сброшен.' : 'Для администраторов отдел не требуется.' }}</p>
                    <x-input-error :messages="$errors->get('department_id')" />
                </div>
            </div>
        </fieldset>

        {{-- Закреплённые категории: действуют, когда у роли нет права «Все категории». Список ищется в витрине. --}}
        <fieldset
            class="p-5 sm:p-6"
            x-data="{
                selected: {{ \Illuminate\Support\Js::from(array_values((array) old('categories', $user?->assignedCategories()->orderBy('category')->pluck('category')->all() ?? []))) }},
                query: '',
                results: [],
                loading: false,
                failed: '',
                timer: null,
                seq: 0,
                url: '{{ route('admin.categories.search') }}',
                async search() {
                    // Ответ на более ранний запрос может прийти позже нового и затереть его: берётся только последний.
                    const mine = ++this.seq;
                    this.loading = true;
                    this.failed = '';
                    try {
                        const response = await fetch(this.url + '?q=' + encodeURIComponent(this.query), {
                            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                            credentials: 'same-origin',
                        });
                        const body = await response.json().catch(() => ({}));
                        if (mine !== this.seq) return;
                        if (!response.ok) {
                            this.failed = body.message || 'Не удалось получить список категорий.';
                            this.results = [];
                        } else {
                            this.results = body.categories || [];
                        }
                    } catch (e) {
                        if (mine !== this.seq) return;
                        this.failed = 'Нет связи с сервером.';
                        this.results = [];
                    } finally {
                        if (mine === this.seq) this.loading = false;
                    }
                },
                typed() {
                    clearTimeout(this.timer);
                    this.timer = setTimeout(() => this.search(), 300);
                },
                add(name) {
                    if (!this.selected.includes(name)) this.selected.push(name);
                },
                remove(name) {
                    this.selected = this.selected.filter((n) => n !== name);
                },
            }"
        >
            <legend class="sr-only">Закреплённые категории</legend>
            <div class="mb-5">
                <h2 class="card-title">Закреплённые категории</h2>
                <p class="field-hint !mt-1">
                    Если у роли нет права «Все категории», пользователь видит данные только этих категорий, а без закреплённых — ничего.
                    Ограничение действует на аналитику продаж, остатки, номенклатуру, нехватку и залежавшееся.
                    Администратору категории не закрепляются.
                </p>
            </div>

            <div class="flex flex-wrap gap-2" aria-live="polite">
                <template x-for="name in selected" :key="name">
                    <span class="inline-flex items-center gap-1.5 rounded-full bg-brand-50 px-3 py-1 text-sm font-medium text-brand-800">
                        <span x-text="name"></span>
                        <button type="button" class="text-brand-700 hover:text-brand-950" @click="remove(name)" :aria-label="'Убрать категорию ' + name">&times;</button>
                        <input type="hidden" name="categories[]" :value="name">
                    </span>
                </template>
                <p x-show="selected.length === 0" class="text-sm text-graphite-600">Категории не закреплены.</p>
            </div>

            <div class="mt-4">
                <label class="label" for="category-search">Найти категорию в витрине</label>
                <input
                    id="category-search"
                    class="input"
                    type="search"
                    x-model="query"
                    @input="typed()"
                    @focus="if (results.length === 0 && !loading) search()"
                    placeholder="Например: игрушки"
                    autocomplete="off"
                >
                <p x-show="loading" class="field-hint">Поиск…</p>
                <p x-show="failed" x-text="failed" class="mt-1 text-sm text-red-700"></p>

                <ul x-show="results.length > 0" class="mt-2 max-h-64 divide-y divide-line overflow-y-auto rounded-lg border border-line">
                    <template x-for="item in results" :key="item.name">
                        <li class="flex items-center justify-between gap-3 px-3 py-2 text-sm">
                            <span class="min-w-0 break-words">
                                <span x-text="item.name"></span>
                                <span class="ml-1 text-xs text-graphite-500" x-text="'товаров: ' + item.products"></span>
                            </span>
                            <button
                                type="button"
                                class="btn-secondary !px-2 !py-1 text-xs"
                                :disabled="selected.includes(item.name)"
                                @click="add(item.name)"
                                x-text="selected.includes(item.name) ? 'Закреплена' : 'Закрепить'"
                            ></button>
                        </li>
                    </template>
                </ul>
            </div>
            <x-input-error :messages="$errors->get('categories')" />
        </fieldset>

        <fieldset class="p-5 sm:p-6">
            <legend class="sr-only">{{ $editing ? 'Смена пароля' : 'Пароль' }}</legend>
            <div class="mb-5">
                <h2 class="card-title">{{ $editing ? 'Смена пароля' : 'Пароль' }}</h2>
                <p class="field-hint !mt-1">{{ $editing ? 'Оставьте поля пустыми, чтобы не менять пароль.' : 'Пользователь сможет сменить его в профиле.' }}</p>
            </div>

            <div class="grid gap-5 sm:grid-cols-2">
                <div>
                    <label class="label" for="password">{{ $editing ? 'Новый пароль' : 'Пароль' }}</label>
                    <input id="password" class="{{ $control('password') }}" type="password" name="password" @unless ($editing) required @endunless autocomplete="new-password" placeholder="{{ $editing ? 'Оставьте пустым' : 'Минимум 8 символов' }}" @error('password') aria-invalid="true" @enderror>
                    <x-input-error :messages="$errors->get('password')" />
                </div>

                <div>
                    <label class="label" for="password_confirmation">Подтверждение пароля</label>
                    <input id="password_confirmation" class="{{ $control('password_confirmation') }}" type="password" name="password_confirmation" @unless ($editing) required @endunless autocomplete="new-password" placeholder="Повторите пароль" @error('password_confirmation') aria-invalid="true" @enderror>
                    <x-input-error :messages="$errors->get('password_confirmation')" />
                </div>
            </div>
        </fieldset>
    </div>

    <div class="card-footer !justify-between">
        <a href="{{ $cancelUrl }}" class="btn-ghost">Отмена</a>
        <button type="submit" class="btn-primary">
            <x-page.icon :name="$editing ? 'check' : 'plus'" class="h-4 w-4" />
            {{ $editing ? 'Сохранить изменения' : 'Создать пользователя' }}
        </button>
    </div>
</form>
