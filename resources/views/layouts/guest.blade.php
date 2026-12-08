<!DOCTYPE html>
<html lang="ru" class="scroll-smooth">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        <meta name="theme-color" content="#347f24">
        <meta name="color-scheme" content="light">
        <title>{{ config('app.name', 'АМИД AI') }} — вход</title>

        <link rel="preconnect" href="https://fonts.bunny.net" crossorigin>
        <link href="https://fonts.bunny.net/css?family=figtree:400,500,600,700,800&display=swap" rel="stylesheet">

        @vite(['resources/css/app.css', 'resources/js/app.js'])
    </head>
    <body class="bg-canvas">
        <main class="grid min-h-screen lg:grid-cols-[minmax(0,1fr)_minmax(0,1.05fr)]">
            {{--
                Левая половина — не украшение, а обещание: что это за система
                и почему ей можно доверить данные. Прежде здесь стояли два
                сиреневых пятна из стартового шаблона и текст в пять строк.
            --}}
            <section class="relative hidden overflow-hidden bg-gradient-to-br from-brand-800 via-brand-900 to-brand-950 p-12 text-white lg:flex lg:flex-col lg:justify-between xl:p-14">
                <div class="pointer-events-none absolute inset-0" aria-hidden="true">
                    <div class="absolute -left-24 -top-24 h-[28rem] w-[28rem] rounded-full bg-brand-400/20 blur-3xl"></div>
                    <div class="absolute -bottom-32 -right-16 h-96 w-96 rounded-full bg-brand-500/20 blur-3xl"></div>
                    {{-- Тонкая сетка задаёт масштаб плоскости; без неё крупный
                         тёмный прямоугольник читается как пустое место. --}}
                    <div class="absolute inset-0 opacity-[0.06]" style="background-image:linear-gradient(to right,#fff 1px,transparent 1px),linear-gradient(to bottom,#fff 1px,transparent 1px);background-size:56px 56px"></div>
                </div>

                <x-brand-lockup tone="light" size="lg" class="relative" />

                <div class="relative max-w-lg">
                    <p class="text-eyebrow uppercase text-brand-200">Рабочее пространство</p>
                    <h1 class="mt-5 text-[2.75rem] font-bold leading-[1.08] tracking-[-0.03em] xl:text-5xl">
                        Данные бизнеса —<br>в ясных ответах.
                    </h1>
                    <p class="mt-6 text-lg leading-8 text-brand-100/80">
                        Помощник отвечает на вопросы по внутренним данным, документам и операционным
                        показателям. Каждое число в ответе взято из витрины и проверено перед показом.
                    </p>

                    <dl class="mt-10 grid grid-cols-3 gap-6 border-t border-white/10 pt-8">
                        @foreach ([['22', 'инструмента анализа'], ['5', 'ролевых пространства'], ['0', 'выдуманных цифр']] as [$value, $label])
                            <div>
                                <dt class="text-2xl font-bold tabular-nums text-white">{{ $value }}</dt>
                                <dd class="mt-1 text-xs leading-5 text-brand-100/80">{{ $label }}</dd>
                            </div>
                        @endforeach
                    </dl>
                </div>

                <p class="relative inline-flex items-center gap-2.5 text-sm text-brand-100/80">
                    <span class="status-dot"></span> Защищённое соединение
                </p>
            </section>

            <section class="flex items-center justify-center bg-canvas px-5 py-12 sm:px-8">
                <div class="w-full max-w-[26rem] animate-fade-up rounded-surface border border-line bg-white p-6 shadow-e3 sm:p-8">
                    <x-brand-lockup :href="route('welcome')" class="mb-8 lg:hidden" />
                    {{ $slot }}
                </div>
            </section>
        </main>
    </body>
</html>
