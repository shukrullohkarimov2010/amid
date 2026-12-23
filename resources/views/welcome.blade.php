<!DOCTYPE html>
<html lang="ru" class="scroll-smooth">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="theme-color" content="#347f24">
        <meta name="color-scheme" content="light">
        <title>{{ config('app.name', 'Амид AI') }} — помощник по данным компании</title>
        <meta name="description" content="Помощник отвечает на вопросы по продажам, остаткам и документам компании. Каждое число берётся из витрины данных и проверяется перед показом.">

        <link rel="preconnect" href="https://fonts.bunny.net" crossorigin>
        <link href="https://fonts.bunny.net/css?family=figtree:400,500,600,700,800&display=swap" rel="stylesheet">

        @vite(['resources/css/app.css', 'resources/js/app.js'])
    </head>
    <body class="bg-canvas">
        <a href="#content" class="sr-only focus:not-sr-only focus:fixed focus:left-4 focus:top-4 focus:z-[100] focus:rounded-control focus:bg-graphite-900 focus:px-4 focus:py-2.5 focus:text-sm focus:font-semibold focus:text-white">Перейти к содержимому</a>

        <header class="sticky top-0 z-50 border-b border-graphite-200/70 bg-white/80 backdrop-blur-xl backdrop-saturate-150">
            <div class="mx-auto flex h-[68px] max-w-6xl items-center justify-between px-4 sm:px-6 lg:px-8">
                <x-brand-lockup href="/" size="sm" />
                <nav class="flex items-center gap-2">
                    @auth
                        <a href="{{ route('dashboard') }}" class="button-primary button-sm">В рабочее пространство</a>
                    @else
                        <a href="{{ route('login') }}" class="button-ghost button-sm">Войти</a>
                        @if (Route::has('register'))
                            <a href="{{ route('register') }}" class="button-primary button-sm">Создать аккаунт</a>
                        @endif
                    @endauth
                </nav>
            </div>
        </header>

        <main id="content">
            {{-- ==== Первый экран ==================================== --}}
            <section class="relative overflow-hidden">
                <div class="pointer-events-none absolute inset-0" aria-hidden="true">
                    <div class="absolute inset-x-0 top-0 h-[34rem]" style="background:radial-gradient(56rem 22rem at 50% -6rem, rgb(52 127 36 / 0.12), transparent 70%)"></div>
                </div>

                <div class="relative mx-auto max-w-6xl px-4 pb-20 pt-16 sm:px-6 lg:px-8 lg:pb-28 lg:pt-24">
                    <div class="mx-auto max-w-3xl text-center">
                        <span class="badge-brand">
                            <span class="h-1.5 w-1.5 rounded-full bg-brand-600"></span>
                            Внутренний контур · данные не покидают компанию
                        </span>

                        <h1 class="mt-7 text-4xl font-bold leading-[1.06] tracking-[-0.035em] text-graphite-950 sm:text-6xl">
                            Вопрос по данным —<br class="hidden sm:block"> ответ с числами
                        </h1>

                        <p class="lede mx-auto mt-6 max-w-2xl text-base sm:text-lg sm:leading-8">
                            Спросите про выручку, остатки, маржинальность или состав чеков обычными словами.
                            Помощник посчитает по витрине компании и покажет ответ вместе с источником —
                            без пересказа по памяти и без выдуманных цифр.
                        </p>

                        <div class="mt-9 flex flex-col items-center justify-center gap-3 sm:flex-row">
                            @auth
                                <a href="{{ route('chat') }}" class="button-primary button-lg">Открыть чат <span aria-hidden="true">→</span></a>
                                <a href="{{ route('dashboard') }}" class="button-secondary button-lg">Рабочее пространство</a>
                            @else
                                <a href="{{ route('login') }}" class="button-primary button-lg">Войти в пространство <span aria-hidden="true">→</span></a>
                                @if (Route::has('register'))
                                    <a href="{{ route('register') }}" class="button-secondary button-lg">Создать аккаунт</a>
                                @endif
                            @endauth
                        </div>
                    </div>

                    {{--
                        Вместо снимка экрана — образец ответа.
                        Скриншот на первом экране устаревает с первой же правкой
                        интерфейса, а этот блок собран из тех же компонентов,
                        что и сам чат, и устареть не может.
                    --}}
                    <div class="mx-auto mt-16 max-w-3xl animate-fade-up">
                        <div class="surface-raised overflow-hidden">
                            <div class="flex items-center gap-2 border-b border-graphite-200/70 bg-graphite-50 px-4 py-3">
                                <span class="h-2.5 w-2.5 rounded-full bg-graphite-300"></span>
                                <span class="h-2.5 w-2.5 rounded-full bg-graphite-300"></span>
                                <span class="h-2.5 w-2.5 rounded-full bg-graphite-300"></span>
                                <span class="ml-2 text-xs font-semibold text-graphite-600">Чат с помощником</span>
                                <span class="badge-neutral ml-auto">Пример ответа</span>
                            </div>

                            <div class="space-y-5 p-5 text-left sm:p-7">
                                <div class="flex justify-end">
                                    <p class="max-w-[85%] rounded-surface rounded-br-md bg-gradient-to-br from-brand-600 to-brand-800 px-4 py-3 text-sm leading-6 text-white">
                                        Сравни подразделения по среднему чеку и объясни разрыв
                                    </p>
                                </div>

                                <div class="flex gap-3">
                                    <span class="grid h-8 w-8 flex-none place-items-center rounded-control bg-brand-100 text-brand-800">
                                        <x-application-logo class="h-4 w-4" />
                                    </span>
                                    <div class="min-w-0">
                                        <p class="rounded-surface rounded-tl-md bg-graphite-50 px-4 py-3 text-sm leading-6 text-graphite-800">
                                            Средний чек за 30 дней — <span class="font-semibold text-graphite-950">3 441,23 ₽</span>.
                                            Наименьший у «Гипермаркета Новосибирск» — 3 268,15 ₽, наибольший у «Гипермаркета
                                            Подольск» — 3 725,14 ₽. Разрыв между крайними: 456,98 ₽ (14 %).
                                        </p>
                                        <div class="mt-2.5 flex flex-wrap items-center gap-x-3 gap-y-1.5 text-xs text-graphite-600">
                                            <span class="inline-flex items-center gap-1.5 font-semibold text-brand-700">
                                                <svg class="h-3.5 w-3.5" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M16.7 5.3a1 1 0 0 1 0 1.4l-7.5 7.5a1 1 0 0 1-1.4 0L3.3 9.7a1 1 0 1 1 1.4-1.4l3.8 3.8 6.8-6.8a1 1 0 0 1 1.4 0Z" clip-rule="evenodd"/></svg>
                                                Все цифры подтверждены данными
                                            </span>
                                            <span class="text-graphite-600" aria-hidden="true">·</span>
                                            <span>источник: витрина продаж</span>
                                            <span class="text-graphite-600" aria-hidden="true">·</span>
                                            <span class="tabular-nums">1,2 с</span>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </section>

            {{-- ==== Что умеет ====================================== --}}
            <section class="border-t border-graphite-200/70 bg-brand-50/60 py-20 lg:py-24">
                <div class="mx-auto max-w-6xl px-4 sm:px-6 lg:px-8">
                    <div class="max-w-2xl">
                        <p class="eyebrow">Что можно спросить</p>
                        <h2 class="page-title">Не отчёты, а ответы</h2>
                        <p class="lede mt-4">
                            Формулировка обычная, без названий таблиц и выгрузок. Приложение само
                            выбирает нужный инструмент из двадцати двух и считает по витрине.
                        </p>
                    </div>

                    <div class="mt-12 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                        @foreach ([
                            ['Продажи и маржа', 'Выручка, маржинальность и количество — итогом, по категориям, товарам, складам и по времени.', 'M3 3v16a2 2 0 0 0 2 2h16M7 15l3.5-4 3 3L21 7'],
                            ['Причины изменений', 'За счёт чего показатель вырос или упал: цена, объём, структура ассортимента, ушедшие и новые позиции.', 'M12 6v6l4 2m5-2a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z'],
                            ['Состав чеков', 'Что покупают вместе и что заменяет друг друга. Считается по номерам документов, а не по догадке.', 'M3 3h2l.4 2M7 13h10l3-8H5.4M7 13 5.4 5M7 13l-2 5h13m-8 3a1 1 0 1 1-2 0 1 1 0 0 1 2 0Zm9 0a1 1 0 1 1-2 0 1 1 0 0 1 2 0Z'],
                            ['Остатки и запас', 'Что залежалось, сколько в этом заморожено денег и чего скоро не хватит при текущем темпе.', 'M20 7 12 3 4 7m16 0-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4'],
                            ['Ассортимент', 'ABC и XYZ по всему ассортименту: что держать в наличии и что пора выводить.', 'M4 6h16M4 12h10M4 18h6'],
                            ['Клиенты', 'Удержание, отток и повторные заказы — с оговоркой, что клиент известен только в заказах.', 'M17 20h5v-2a3 3 0 0 0-5.4-1.8M17 20H7m10 0v-2c0-.7-.1-1.3-.4-1.8M7 20H2v-2a3 3 0 0 1 5.4-1.8M7 20v-2c0-.7.1-1.3.4-1.8m0 0a5 5 0 0 1 9.2 0M15 7a3 3 0 1 1-6 0 3 3 0 0 1 6 0Zm6 3a2 2 0 1 1-4 0 2 2 0 0 1 4 0ZM7 10a2 2 0 1 1-4 0 2 2 0 0 1 4 0Z'],
                        ] as [$title, $text, $path])
                            <article class="surface h-full p-6 transition-shadow duration-200 ease-swift hover:shadow-e2">
                                <span class="grid h-10 w-10 place-items-center rounded-control bg-brand-100 text-brand-700">
                                    <svg class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24" aria-hidden="true"><path d="{{ $path }}"/></svg>
                                </span>
                                <h3 class="mt-5 font-bold text-graphite-950">{{ $title }}</h3>
                                <p class="mt-2 text-sm leading-6 text-graphite-600">{{ $text }}</p>
                            </article>
                        @endforeach
                    </div>
                </div>
            </section>

            {{-- ==== Почему можно верить ============================ --}}
            <section class="py-20 lg:py-24">
                <div class="mx-auto max-w-6xl px-4 sm:px-6 lg:px-8">
                    <div class="grid gap-12 lg:grid-cols-2 lg:items-center lg:gap-16">
                        <div>
                            <p class="eyebrow">Почему числам можно верить</p>
                            <h2 class="page-title">Ответ проходит проверку до показа</h2>
                            <p class="lede mt-4">
                                Языковая модель не пишет запросы к базе и не считает сама. Она излагает
                                словами то, что посчитало приложение. Число, которого нет в результатах
                                инструмента, блокирует ответ целиком.
                            </p>

                            <dl class="mt-9 space-y-5">
                                @foreach ([
                                    ['Только чтение', 'Ни один инструмент не умеет писать в 1С или в витрину. Это проверяется тестом на каждой сборке.'],
                                    ['Доступ по роли', 'Ответ строится из данных, доступных именно вашей роли. Расширить их вопросом нельзя.'],
                                    ['Происхождение числа', 'Каждая цифра сверяется с результатом инструмента. Не сошлось — ответ не показывается.'],
                                ] as [$title, $text])
                                    <div class="flex gap-4">
                                        <span class="mt-0.5 grid h-6 w-6 flex-none place-items-center rounded-full bg-brand-100 text-brand-800">
                                            <svg class="h-3.5 w-3.5" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M16.7 5.3a1 1 0 0 1 0 1.4l-7.5 7.5a1 1 0 0 1-1.4 0L3.3 9.7a1 1 0 1 1 1.4-1.4l3.8 3.8 6.8-6.8a1 1 0 0 1 1.4 0Z" clip-rule="evenodd"/></svg>
                                        </span>
                                        <div>
                                            <dt class="font-semibold text-graphite-900">{{ $title }}</dt>
                                            <dd class="mt-1 text-sm leading-6 text-graphite-600">{{ $text }}</dd>
                                        </div>
                                    </div>
                                @endforeach
                            </dl>
                        </div>

                        <div class="surface-dark relative overflow-hidden p-7 sm:p-9">
                            <div class="pointer-events-none absolute -right-20 -top-20 h-64 w-64 rounded-full bg-brand-400/20 blur-3xl" aria-hidden="true"></div>
                            <div class="relative">
                                <p class="text-eyebrow uppercase text-brand-200">Путь ответа</p>
                                <ol class="mt-6 space-y-5">
                                    @foreach ([
                                        ['Разбор вопроса', 'Что именно посчитать, за какой период и в каком разрезе.'],
                                        ['Расчёт по витрине', 'Инструмент выполняет запрос только на чтение и возвращает числа.'],
                                        ['Проверка', 'Каждое число ответа сверяется с результатом инструмента.'],
                                        ['Ответ', 'Модель излагает готовый результат словами и называет источник.'],
                                    ] as $i => [$title, $text])
                                        <li class="flex gap-4">
                                            <span class="grid h-7 w-7 flex-none place-items-center rounded-full bg-white/10 text-xs font-bold tabular-nums text-brand-100 ring-1 ring-inset ring-white/15">{{ $i + 1 }}</span>
                                            <div>
                                                <p class="font-semibold text-white">{{ $title }}</p>
                                                <p class="mt-1 text-sm leading-6 text-brand-100/80">{{ $text }}</p>
                                            </div>
                                        </li>
                                    @endforeach
                                </ol>
                            </div>
                        </div>
                    </div>
                </div>
            </section>

            {{-- ==== Призыв ========================================= --}}
            <section class="border-t border-graphite-200/70 bg-brand-50/60 py-20">
                <div class="mx-auto max-w-3xl px-4 text-center sm:px-6">
                    <h2 class="text-3xl font-bold tracking-[-0.02em] text-graphite-950 sm:text-4xl">Спросите так, как спросили бы коллегу</h2>
                    <p class="lede mt-4">Доступ выдаёт администратор. Роль определяет, какие данные попадут в ответ.</p>
                    <div class="mt-8 flex flex-col items-center justify-center gap-3 sm:flex-row">
                        @auth
                            <a href="{{ route('chat') }}" class="button-primary button-lg">Открыть чат <span aria-hidden="true">→</span></a>
                        @else
                            <a href="{{ route('login') }}" class="button-primary button-lg">Войти <span aria-hidden="true">→</span></a>
                        @endauth
                    </div>
                </div>
            </section>
        </main>

        <footer class="border-t border-graphite-200/70 bg-white">
            <div class="mx-auto flex max-w-6xl flex-col gap-4 px-4 py-10 text-sm text-graphite-600 sm:flex-row sm:items-center sm:justify-between sm:px-6 lg:px-8">
                <x-brand-lockup size="sm" />
                <p class="text-xs">© {{ now()->companyTime()->year }} {{ config('app.name', 'Амид AI') }}. Внутренняя система компании.</p>
            </div>
        </footer>
    </body>
</html>
