@props(['eyebrow' => null, 'title' => null, 'description' => null, 'flush' => false])

{{--
    Раздел-карточка: заголовок с действием справа и тело.
    flush — тело без внутренних отступов (для таблиц и списков на всю ширину).
    Действие передаётся именованным слотом actions.
--}}
<section {{ $attributes->class(['card', 'overflow-hidden' => $flush]) }}>
    @if ($title)
        <div @class(['flex flex-wrap items-start justify-between gap-3 px-5 pt-5 sm:px-6', 'pb-4' => $flush])>
            <div class="min-w-0">
                @if ($eyebrow)
                    <p class="eyebrow">{{ $eyebrow }}</p>
                @endif
                <h2 @class(['card-title', 'mt-1.5' => $eyebrow])>{{ $title }}</h2>
                @if ($description)
                    <p class="mt-1 max-w-2xl text-sm leading-6 text-graphite-600">{{ $description }}</p>
                @endif
            </div>
            @isset($actions)
                <div class="flex flex-none flex-wrap items-center gap-2">{{ $actions }}</div>
            @endisset
        </div>
    @endif

    <div @class(['p-5 sm:p-6' => ! $flush, 'pt-4 sm:pt-5' => ! $flush && $title])>{{ $slot }}</div>
</section>
