@props(['paginator'])

{{--
    Постраничная навигация по-русски. Ссылки — те же, что отдаёт пагинатор Laravel
    (url(), previousPageUrl(), nextPageUrl()), логика страниц не меняется.
--}}
@if ($paginator->hasPages())
    @php
        $current = $paginator->currentPage();
        $last = $paginator->lastPage();
        $pages = collect(range(max(1, $current - 2), min($last, $current + 2)));
        $pageLink = 'inline-flex h-9 min-w-9 items-center justify-center rounded-control px-2.5 text-sm font-semibold tabular-nums transition-colors duration-150';
    @endphp
    <nav class="flex flex-col items-center justify-between gap-3 sm:flex-row" role="navigation" aria-label="Постраничная навигация">
        <p class="text-sm text-graphite-600">
            Показано <span class="font-semibold tabular-nums text-graphite-900">{{ $paginator->firstItem() }}–{{ $paginator->lastItem() }}</span>
            из <span class="font-semibold tabular-nums text-graphite-900">{{ $paginator->total() }}</span>
        </p>

        <div class="flex items-center gap-1">
            @if ($paginator->onFirstPage())
                <span class="{{ $pageLink }} cursor-not-allowed text-graphite-400" aria-disabled="true">← Назад</span>
            @else
                <a href="{{ $paginator->previousPageUrl() }}" rel="prev" class="{{ $pageLink }} text-graphite-700 hover:bg-graphite-100">← Назад</a>
            @endif

            @if ($pages->first() > 1)
                <a href="{{ $paginator->url(1) }}" class="{{ $pageLink }} hidden text-graphite-700 hover:bg-graphite-100 sm:inline-flex">1</a>
                @if ($pages->first() > 2)
                    <span class="hidden px-1 text-graphite-400 sm:inline">…</span>
                @endif
            @endif

            @foreach ($pages as $page)
                @if ($page === $current)
                    <span class="{{ $pageLink }} bg-brand-600 text-white" aria-current="page">{{ $page }}</span>
                @else
                    <a href="{{ $paginator->url($page) }}" class="{{ $pageLink }} hidden text-graphite-700 hover:bg-graphite-100 sm:inline-flex" aria-label="Страница {{ $page }}">{{ $page }}</a>
                @endif
            @endforeach

            @if ($pages->last() < $last)
                @if ($pages->last() < $last - 1)
                    <span class="hidden px-1 text-graphite-400 sm:inline">…</span>
                @endif
                <a href="{{ $paginator->url($last) }}" class="{{ $pageLink }} hidden text-graphite-700 hover:bg-graphite-100 sm:inline-flex">{{ $last }}</a>
            @endif

            @if ($paginator->hasMorePages())
                <a href="{{ $paginator->nextPageUrl() }}" rel="next" class="{{ $pageLink }} text-graphite-700 hover:bg-graphite-100">Вперёд →</a>
            @else
                <span class="{{ $pageLink }} cursor-not-allowed text-graphite-400" aria-disabled="true">Вперёд →</span>
            @endif
        </div>
    </nav>
@endif
