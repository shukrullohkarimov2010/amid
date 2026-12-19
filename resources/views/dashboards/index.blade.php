@use('App\Services\Dashboards\DashboardPresenter')
@use('App\Support\DateLabel')
<x-app-layout>
    {{--
        Дашборды: карточки своих и открытых мне.
        Данные: $items — все доступные дашборды одним списком, новые первыми. У каждого: currentVersion, access_level
        (owner — свой; view или edit — открыт мне), у чужих ещё owner, у своих shares_count.
        Вкладки, поиск и переключатель «плитки / список» работают в браузере и ничего не запрашивают у сервера.
        В дашборде хранятся запросы к витрине, а не числа: цифры считаются при каждом открытии по правам смотрящего,
        поэтому миниатюра в карточке схематична и в витрину не ходит.
    --}}
    @php
        $mineCount = $mine->count();
        $sharedCount = $shared->count();
        $dialogErrors = in_array(old('_dialog'), ['create', 'design'], true) ? $errors->first() : '';
        $openDialog = in_array(old('_dialog'), ['create', 'design'], true) ? old('_dialog') : null;
        // Одиночные сохранения из чата, которые никто не менял и не открывал другим, сворачиваются в одну стопку, когда их три и больше.
        $isChatSave = fn ($dashboard): bool => $dashboard->access_level === 'owner'
            && (int) $dashboard->shares_count === 0
            && DashboardPresenter::isSingleChatSave($dashboard->currentVersion);
        $chatCount = $items->filter($isChatSave)->count();
        $groupChat = $chatCount >= 3;
        $listItems = $items->map(fn ($dashboard) => [
            'scope' => $dashboard->access_level === 'owner' ? 'mine' : 'shared',
            'title' => mb_strtolower((string) $dashboard->title),
            'chat' => $groupChat && $isChatSave($dashboard),
        ])->values();
    @endphp

    <x-slot name="header">
        <x-page.header title="Дашборды">
            <button type="button" x-data class="dx-btn" data-dx-open="design" @click="$dispatch('dx-open', 'design')">
                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3l1.8 5.2L19 10l-5.2 1.8L12 17l-1.8-5.2L5 10l5.2-1.8zM19 16l.8 2.2L22 19l-2.2.8L19 22l-.8-2.2L16 19l2.2-.8z"/></svg>
                Собрать с ИИ
            </button>
            <button type="button" x-data class="dx-btn dx-btn-primary" data-dx-open="create" @click="$dispatch('dx-open', 'create')">
                <x-page.icon name="plus" class="h-4 w-4" /> Создать
            </button>
        </x-page.header>
    </x-slot>

    <div class="g-page dx-page"
         x-data="{
            tab: 'all', q: '', view: 'grid', items: @js($listItems), expandChat: false, chatCount: {{ $groupChat ? $chatCount : 0 }},
            menuOpen: null,
            rename: { url: '', title: '', description: '' },
            init() {
                try { this.view = window.localStorage.getItem('amid.dashboards.view') === 'list' ? 'list' : 'grid'; } catch (e) {}
                @if ($openDialog) this.$nextTick(() => this.openDialog(@js($openDialog))); @endif
            },
            setView(value) { this.view = value; try { window.localStorage.setItem('amid.dashboards.view', value); } catch (e) {} },
            shows(index) {
                const item = this.items[index];
                if (item.chat && ! this.expandChat && this.q.trim() === '') { return false; }
                return (this.tab === 'all' || this.tab === item.scope) && (this.q.trim() === '' || item.title.includes(this.q.trim().toLowerCase()));
            },
            get visibleCount() { return this.items.filter((item, index) => this.shows(index)).length; },
            get stackShown() { return this.chatCount > 0 && this.tab !== 'shared' && this.q.trim() === ''; },
            openDialog(name) {
                const dialog = this.$refs[name + 'Dialog'];
                if (dialog && !dialog.open) { dialog.showModal(); this.$nextTick(() => dialog.querySelector('input:not([type=hidden]), textarea')?.focus()); }
            },
            closeDialog(name) { this.$refs[name + 'Dialog']?.close(); },
            openRename(data) { this.rename = data; this.openDialog('rename'); },
         }"
         @dx-open.window="openDialog($event.detail)">

        @if ($errors->any() && $dialogErrors === '')
            <x-page.alert type="error">{{ $errors->first() }}</x-page.alert>
        @endif

        <div class="dx-toolbar">
            <div class="dx-tabs" role="tablist" aria-label="Какие дашборды показать">
                <button type="button" role="tab" class="dx-tab" :class="{ 'is-on': tab === 'all' }" :aria-selected="tab === 'all'" @click="tab = 'all'" data-dx-tab="all">Все <span class="dx-count">{{ $items->count() }}</span></button>
                <button type="button" role="tab" class="dx-tab" :class="{ 'is-on': tab === 'mine' }" :aria-selected="tab === 'mine'" @click="tab = 'mine'" data-dx-tab="mine">Мои <span class="dx-count">{{ $mineCount }}</span></button>
                <button type="button" role="tab" class="dx-tab" :class="{ 'is-on': tab === 'shared' }" :aria-selected="tab === 'shared'" @click="tab = 'shared'" data-dx-tab="shared">Доступные мне <span class="dx-count">{{ $sharedCount }}</span></button>
            </div>
            <div class="dx-tools">
                <label class="dx-search">
                    <x-page.icon name="search" class="h-4 w-4" />
                    <span class="sr-only">Поиск по названию</span>
                    <input type="search" x-model="q" placeholder="Поиск по названию" autocomplete="off" data-dx-search>
                </label>
                <div class="dx-view" role="group" aria-label="Вид списка">
                    <button type="button" :class="{ 'is-on': view === 'grid' }" :aria-pressed="view === 'grid'" @click="setView('grid')" title="Плитки" aria-label="Плитки" data-dx-view="grid"><x-page.icon name="grid" class="h-4 w-4" /></button>
                    <button type="button" :class="{ 'is-on': view === 'list' }" :aria-pressed="view === 'list'" @click="setView('list')" title="Список" aria-label="Список" data-dx-view="list">
                        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><path d="M8 6h13M8 12h13M8 18h13M3 6h.01M3 12h.01M3 18h.01"/></svg>
                    </button>
                </div>
            </div>
        </div>

        @if ($items->isEmpty())
            <x-page.empty icon="layers" title="Дашбордов пока нет" text="Нажмите «Создать» или «Собрать с ИИ». Ещё можно сохранить виджет из чата кнопкой «В дашборд»." />
        @else
            <div class="dx-grid" :class="{ 'is-list': view === 'list' }" data-dx-grid>
                @foreach ($items as $dashboard)
                    @php
                        $isMine = $dashboard->access_level === 'owner';
                        $version = $dashboard->currentVersion;
                        $widgetCount = count((array) ($version?->widgets ?? []));
                        $access = $isMine ? DashboardPresenter::accessLabel((int) $dashboard->user_shares_count, (int) $dashboard->role_shares_count) : '';
                    @endphp
                    <article class="dx-card" x-show="shows({{ $loop->index }})" @if ($groupChat && $isChatSave($dashboard)) x-cloak @endif data-dashboard-id="{{ $dashboard->getKey() }}" data-scope="{{ $isMine ? 'mine' : 'shared' }}">
                        <a href="{{ route('dashboards.show', $dashboard) }}" class="dx-thumb" tabindex="-1" aria-hidden="true">
                            @include('dashboards.partials.thumb', ['layout' => DashboardPresenter::thumbLayout($version)])
                        </a>

                        <div class="dx-card-body">
                            <div class="dx-card-top">
                                <a href="{{ route('dashboards.show', $dashboard) }}" class="dx-card-title">{{ $dashboard->title }}</a>

                                <div class="dx-menu" x-data="{ open: false }" @click.outside="open = false" @keydown.escape.window="open = false">
                                    <button type="button" class="dx-more" @click="open = !open" :aria-expanded="open" aria-haspopup="menu" aria-label="Действия с дашбордом «{{ $dashboard->title }}»" data-dx-menu>
                                        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><circle cx="5" cy="12" r="1.6"/><circle cx="12" cy="12" r="1.6"/><circle cx="19" cy="12" r="1.6"/></svg>
                                    </button>
                                    <div class="dx-menu-list" x-show="open" x-cloak role="menu">
                                        <a href="{{ route('dashboards.show', $dashboard) }}" class="dx-menu-item" role="menuitem"><x-page.icon name="eye" class="h-4 w-4" /> Открыть</a>
                                        @if ($widgetCount > 0)
                                            <a href="{{ route('dashboards.export', $dashboard) }}" class="dx-menu-item" role="menuitem" title="Книга Excel: лист на виджет. Числа посчитаны по вашим правам."><x-page.icon name="download" class="h-4 w-4" /> Скачать в Excel</a>
                                        @endif
                                        @if ($isMine)
                                            <a href="{{ route('dashboards.show', ['dashboard' => $dashboard, 'share' => 1]) }}" class="dx-menu-item" role="menuitem"><x-page.icon name="share" class="h-4 w-4" /> Поделиться</a>
                                            <button type="button" class="dx-menu-item" role="menuitem" @click="open = false; openRename({ url: @js(route('dashboards.update', $dashboard)), title: @js($dashboard->title), description: @js((string) $dashboard->description) })"><x-page.icon name="pencil" class="h-4 w-4" /> Переименовать</button>
                                            <form method="POST" action="{{ route('dashboards.destroy', $dashboard) }}" onsubmit="return confirm('Удалить дашборд «{{ addslashes($dashboard->title) }}» вместе со всей историей версий? Это нельзя отменить.')">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit" class="dx-menu-item dx-menu-danger" role="menuitem"><x-page.icon name="trash" class="h-4 w-4" /> Удалить</button>
                                            </form>
                                        @endif
                                    </div>
                                </div>
                            </div>

                            <p class="dx-card-desc">{{ $dashboard->description }}</p>

                            <p class="dx-card-meta">
                                {{ DashboardPresenter::widgetsLabel($widgetCount) }}
                                <span aria-hidden="true">·</span> версия {{ $version?->number ?? 1 }}
                                <span aria-hidden="true">·</span> {{ DateLabel::inline($dashboard->updated_at) }}
                            </p>

                            <div class="dx-card-tags">
                                @if ($isMine)
                                    <span class="dx-tag {{ $access !== '' ? 'dx-tag-blue' : '' }}">{{ $access !== '' ? $access : 'только мне' }}</span>
                                @else
                                    <span class="dx-tag dx-tag-blue" title="Владелец: {{ $dashboard->owner?->name ?? 'коллега' }}">{{ $dashboard->owner?->name ?? 'Коллега' }}@if ($dashboard->access_level === 'edit'), правка@endif</span>
                                @endif
                                <span class="dx-kinds">{{ DashboardPresenter::kindsLabel($version) }}</span>
                            </div>

                            <div class="dx-card-actions">
                                <a href="{{ route('dashboards.show', $dashboard) }}" class="dx-btn dx-btn-primary dx-btn-sm" data-dx-card-open>Открыть</a>
                                @if ($isMine)
                                    <a href="{{ route('dashboards.show', ['dashboard' => $dashboard, 'share' => 1]) }}" class="dx-btn dx-btn-sm" data-dx-card-share><x-page.icon name="share" class="h-3.5 w-3.5" /> Поделиться</a>
                                @endif
                                @if ($widgetCount > 0)
                                    <a href="{{ route('dashboards.export', $dashboard) }}" class="dx-btn dx-btn-sm" data-dx-card-excel title="Книга Excel: лист на виджет. Числа посчитаны по вашим правам."><x-page.icon name="download" class="h-3.5 w-3.5" /> Excel</a>
                                @endif
                            </div>
                        </div>
                    </article>
                @endforeach

                @if ($groupChat)
                    <div class="dx-stack" x-show="stackShown || expandChat" x-cloak data-dx-stack>
                        <div class="dx-stack-tiles" aria-hidden="true"><i></i><i></i><i></i></div>
                        <div>
                            <p class="dx-stack-title">Из чата — {{ $chatCount }} сохранённых</p>
                            <p class="dx-stack-text">Одиночные виджеты, сохранённые из чата кнопкой «В дашборд». Каждый можно открыть, скачать или удалить.</p>
                        </div>
                        <button type="button" class="dx-btn dx-btn-sm" @click="expandChat = ! expandChat" :aria-expanded="expandChat" data-dx-stack-toggle><span x-text="expandChat ? 'Свернуть' : 'Показать все {{ $chatCount }}'">Показать все {{ $chatCount }}</span></button>
                    </div>
                @endif
            </div>

            <div class="dx-empty" x-show="visibleCount === 0 && ! stackShown" x-cloak data-dx-nothing>
                <p class="dx-empty-title">Ничего не найдено</p>
                <p class="dx-empty-text" x-show="tab === 'shared' && q.trim() === ''">Вам пока ничего не открыли. Когда коллега откроет вам свой дашборд, он появится здесь.</p>
                <p class="dx-empty-text" x-show="!(tab === 'shared' && q.trim() === '')">Измените запрос или откройте вкладку «Все».</p>
                <button type="button" class="dx-btn" x-show="q.trim() !== '' || tab !== 'all'" @click="q = ''; tab = 'all'">Сбросить</button>
            </div>
        @endif

        {{-- Новый пустой дашборд. --}}
        <dialog class="dv-dialog dx-dialog" x-ref="createDialog" aria-labelledby="dx-create-title" @click="if ($event.target === $el) $el.close()">
            <form method="POST" action="{{ route('dashboards.store') }}" class="dx-dialog-form">
                @csrf
                <input type="hidden" name="_dialog" value="create">
                <div class="dx-dialog-head">
                    <h2 id="dx-create-title" class="dx-dialog-title">Новый дашборд</h2>
                    <button type="button" class="dx-close" @click="closeDialog('create')" aria-label="Закрыть">×</button>
                </div>
                <p class="dx-dialog-hint">Назовите дашборд, а виджеты добавьте на его странице или сохраните из чата.</p>
                @if ($openDialog === 'create' && $dialogErrors !== '')
                    <x-page.alert type="error">{{ $dialogErrors }}</x-page.alert>
                @endif
                <div>
                    <label for="dx-create-name" class="label">Название</label>
                    <input id="dx-create-name" name="title" type="text" required maxlength="160" value="{{ old('_dialog') === 'create' ? old('title') : '' }}" class="input" placeholder="Например, Утренняя сводка">
                </div>
                <div>
                    <label for="dx-create-description" class="label">Описание (необязательно)</label>
                    <input id="dx-create-description" name="description" type="text" maxlength="2000" value="{{ old('_dialog') === 'create' ? old('description') : '' }}" class="input" placeholder="Для кого и зачем">
                </div>
                <div class="dx-dialog-actions">
                    <button type="button" class="dx-btn" @click="closeDialog('create')">Отмена</button>
                    <button type="submit" class="dx-btn dx-btn-primary" data-dx-submit="create"><x-page.icon name="plus" class="h-4 w-4" /> Создать</button>
                </div>
            </form>
        </dialog>

        {{-- Сборка по описанию: модель предлагает состав, но каждый виджет проверяется по данным и по правам. --}}
        <dialog class="dv-dialog dx-dialog" x-ref="designDialog" aria-labelledby="dx-design-title" @click="if ($event.target === $el) $el.close()">
            <form method="POST" action="{{ route('dashboards.design') }}" class="dx-dialog-form" x-data="{ busy: false }" @submit="busy = true">
                @csrf
                <input type="hidden" name="_dialog" value="design">
                <div class="dx-dialog-head">
                    <h2 id="dx-design-title" class="dx-dialog-title">Собрать дашборд по описанию</h2>
                    <button type="button" class="dx-close" @click="closeDialog('design')" aria-label="Закрыть" :disabled="busy">×</button>
                </div>
                <p class="dx-dialog-hint">Состав предлагает модель, но каждый виджет проверяется по данным и вашим правам. Что не прошло проверку, в дашборд не попадёт — причина будет названа.</p>
                @if ($openDialog === 'design' && $dialogErrors !== '')
                    <x-page.alert type="error">{{ $dialogErrors }}</x-page.alert>
                @endif
                <div>
                    <label for="dx-design-text" class="label">Что показать</label>
                    <textarea id="dx-design-text" x-ref="designText" name="description" rows="4" required maxlength="800" class="input" placeholder="Например: продажи магазина 5 за месяц, топ категорий и динамика по дням">{{ old('_dialog') === 'design' ? old('description') : '' }}</textarea>
                </div>
                <div class="dx-presets">
                    <span class="dx-dialog-hint">Быстрый старт:</span>
                    @foreach ([
                        'Продажи сети за месяц: выручка, маржа, чеки, магазины и категории',
                        'Остатки по магазинам и категориям',
                        'Продажи за прошлую неделю по магазинам и динамика по дням',
                    ] as $preset)
                        <button type="button" class="dx-chip" data-dx-preset @click="$refs.designText.value = @js($preset); $refs.designText.focus()">{{ \Illuminate\Support\Str::before($preset, ':') }}</button>
                    @endforeach
                </div>
                <div class="dx-dialog-actions">
                    <button type="button" class="dx-btn" @click="closeDialog('design')" :disabled="busy">Отмена</button>
                    <button type="submit" class="dx-btn dx-btn-primary" :disabled="busy" data-dx-submit="design"><span x-text="busy ? 'Собираю и проверяю виджеты…' : 'Собрать дашборд'">Собрать дашборд</span></button>
                </div>
            </form>
        </dialog>

        {{-- Переименование из списка: после сохранения возвращает в список. --}}
        <dialog class="dv-dialog dx-dialog" x-ref="renameDialog" aria-labelledby="dx-rename-title" @click="if ($event.target === $el) $el.close()">
            <form method="POST" :action="rename.url" class="dx-dialog-form">
                @csrf
                @method('PATCH')
                <input type="hidden" name="from" value="index">
                <div class="dx-dialog-head">
                    <h2 id="dx-rename-title" class="dx-dialog-title">Переименовать дашборд</h2>
                    <button type="button" class="dx-close" @click="closeDialog('rename')" aria-label="Закрыть">×</button>
                </div>
                <div>
                    <label for="dx-rename-name" class="label">Название</label>
                    <input id="dx-rename-name" name="title" type="text" required maxlength="160" x-model="rename.title" class="input">
                </div>
                <div>
                    <label for="dx-rename-description" class="label">Описание (необязательно)</label>
                    <input id="dx-rename-description" name="description" type="text" maxlength="2000" x-model="rename.description" class="input">
                </div>
                <div class="dx-dialog-actions">
                    <button type="button" class="dx-btn" @click="closeDialog('rename')">Отмена</button>
                    <button type="submit" class="dx-btn dx-btn-primary" data-dx-submit="rename"><x-page.icon name="check" class="h-4 w-4" /> Сохранить</button>
                </div>
            </form>
        </dialog>
    </div>
</x-app-layout>
