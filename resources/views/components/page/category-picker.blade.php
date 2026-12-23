@props(['name', 'selected' => [], 'id', 'missing' => [], 'emptyText' => 'Категории не выбраны.', 'addLabel' => 'Выбрать', 'addedLabel' => 'Выбрана'])

{{--
    Выбор категорий витрины: найденные в поиске добавляются в список, выбранные уходят скрытыми полями $name.
    Список — все категории витрины на сейчас. $missing — выбранные раньше названия, которых в витрине уже нет:
    они помечаются, а не убираются сами (пустой выбор открыл бы роли все категории).
--}}
<div
    x-data="{
        selected: {{ \Illuminate\Support\Js::from(array_values($selected)) }},
        query: '',
        results: [],
        loaded: false,
        missing: {{ \Illuminate\Support\Js::from(array_values($missing)) }},
        loading: false,
        failed: '',
        timer: null,
        seq: 0,
        url: '{{ route('admin.categories.search') }}',
        async search() {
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
                    this.failed = window.readableText(body.message, 'Не удалось получить список категорий.');
                    this.results = [];
                } else {
                    this.results = body.categories || [];
                    this.loaded = true;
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
    {{ $attributes }}
>
    <div class="flex flex-wrap gap-2" aria-live="polite">
        <template x-for="name in selected" :key="name">
            <span class="inline-flex items-center gap-1.5 rounded-full px-3 py-1 text-sm font-medium" :class="missing.includes(name) ? 'bg-red-50 text-red-800' : 'bg-brand-50 text-brand-800'">
                <span class="whitespace-pre-wrap" x-text="name"></span>
                <span class="text-xs font-semibold" x-show="missing.includes(name)">— нет в витрине</span>
                <button type="button" class="text-brand-700 hover:text-brand-950" @click="remove(name)" :aria-label="'Убрать категорию ' + name">&times;</button>
                <input type="hidden" name="{{ $name }}" :value="name">
            </span>
        </template>
        <p x-show="selected.length === 0" class="text-sm text-graphite-600">{{ $emptyText }}</p>
    </div>

    <div class="mt-3">
        <label class="label" for="{{ $id }}">Найти категорию в витрине</label>
        <input id="{{ $id }}" class="input" type="search" x-model="query" @input="typed()" @keydown.enter.prevent="search()" @focus="if (results.length === 0 && !loading) search()" placeholder="Например: молочные" autocomplete="off">
        <p x-show="loading" class="field-hint">Поиск…</p>
        <p x-show="failed" x-text="failed" class="mt-1 text-sm text-red-700"></p>

        <p x-show="loaded && !loading && !failed" class="field-hint" x-text="results.length === 0 ? 'Таких категорий в витрине нет.' : (query.trim() === '' ? 'Всего категорий в витрине: ' : 'Найдено: ') + results.length"></p>

        <ul x-show="results.length > 0" class="mt-2 max-h-56 divide-y divide-line overflow-y-auto rounded-lg border border-line">
            <template x-for="item in results" :key="item.name">
                <li class="flex items-center justify-between gap-3 px-3 py-2 text-sm">
                    <span class="min-w-0 break-words">
                        <span x-text="item.name"></span>
                        <span class="ml-1 text-xs text-graphite-500" x-text="item.products > 0 ? 'товаров: ' + item.products : 'есть в продажах, в справочнике товаров нет'"></span>
                    </span>
                    <button type="button" class="btn-secondary !px-2 !py-1 text-xs" :disabled="selected.includes(item.name)" @click="add(item.name)" x-text="selected.includes(item.name) ? {{ \Illuminate\Support\Js::from($addedLabel) }} : {{ \Illuminate\Support\Js::from($addLabel) }}"></button>
                </li>
            </template>
        </ul>
    </div>
</div>
