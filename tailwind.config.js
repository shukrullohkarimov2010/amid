import defaultTheme from 'tailwindcss/defaultTheme';
import forms from '@tailwindcss/forms';

/**
 * Тема оформления AMID AI.
 *
 * Единый источник цвета — зелёная гамма проекта:
 *   Primary   #347F24   главный акцент (кнопки, активные пункты)
 *   Dark      #285F20   наведение, тёмные градиенты
 *   Light     #EAF4E6   заливки активных пунктов и значков
 *   Soft      #F3F8F1   самые тихие подложки
 *   Canvas    #F7F8F7   фон приложения
 *   Surface   #FFFFFF   карточки
 *   Ink       #202820   основной текст
 *   Muted     #737D73   вторичный текст
 *   Line      #E5EAE3   границы
 *
 * Шкалы `brand` и `graphite` сохранены под прежними именами ступеней:
 * шаблоны, написанные до редизайна, не переписываются, а перекрашиваются
 * вместе с палитрой. Новые шаблоны берут семантические токены (canvas, ink,
 * line) или компонентные классы из app.css.
 *
 * Контраст текста на белом: 600 (#347F24) — 5.3:1, 700 и темнее — выше.
 * Светлые ступени (50–300) — только заливки и границы, не текст.
 * Вторичный текст на белом берётся со ступени 600 графита (#5c665c, 5.9:1):
 * «чистый» #737D73 (ступень 500) даёт 4.3:1 и годится для крупных подписей
 * и значков.
 *
 * @type {import('tailwindcss').Config}
 */
export default {
    content: [
        './vendor/laravel/framework/src/Illuminate/Pagination/resources/views/*.blade.php',
        './storage/framework/views/*.php',
        './resources/views/**/*.blade.php',
        './resources/js/**/*.js',
    ],

    theme: {
        extend: {
            colors: {
                brand: {
                    50: '#f3f8f1',
                    100: '#eaf4e6',
                    200: '#d3e7cc',
                    300: '#aacfa0',
                    400: '#76ae67',
                    500: '#4c9a3b',
                    600: '#347f24',
                    700: '#2d6c20',
                    800: '#285f20',
                    900: '#1f4a19',
                    950: '#10290d',
                },

                /**
                 * Нейтральная шкала с едва заметным зелёным подтоном —
                 * чтобы серый рядом с зелёным не уходил в холодный синий.
                 */
                graphite: {
                    50: '#f7f8f7',
                    100: '#eff2ee',
                    200: '#e5eae3',
                    300: '#cfd6cd',
                    400: '#a2ada1',
                    500: '#737d73',
                    600: '#5c665c',
                    700: '#434c43',
                    800: '#2e372e',
                    900: '#202820',
                    950: '#121812',
                },

                // Семантические токены.
                canvas: '#f7f8f7',
                surface: '#ffffff',
                ink: { DEFAULT: '#202820', muted: '#737d73', soft: '#5c665c' },
                line: { DEFAULT: '#e5eae3', strong: '#cfd6cd' },
            },

            fontFamily: {
                sans: ['Figtree', ...defaultTheme.fontFamily.sans],
            },

            fontSize: {
                // Надзаголовок раздела: мелкий, разрядка вместо размера.
                eyebrow: ['0.6875rem', { lineHeight: '1rem', letterSpacing: '0.14em', fontWeight: '700' }],
            },

            borderRadius: {
                // Три ступени: плоскость, элемент управления, пилюля.
                control: '0.625rem',
                surface: '1rem',
            },

            boxShadow: {
                /**
                 * Тень из двух слоёв: волосяная граница и мягкое рассеивание,
                 * оба цветом чернил (#202820), а не чистым чёрным.
                 */
                hairline: '0 0 0 1px rgb(32 40 32 / 0.06)',
                e1: '0 0 0 1px rgb(32 40 32 / 0.05), 0 1px 2px rgb(32 40 32 / 0.04)',
                e2: '0 0 0 1px rgb(32 40 32 / 0.05), 0 2px 4px rgb(32 40 32 / 0.04), 0 8px 16px -6px rgb(32 40 32 / 0.08)',
                e3: '0 0 0 1px rgb(32 40 32 / 0.06), 0 4px 8px rgb(32 40 32 / 0.04), 0 16px 32px -12px rgb(32 40 32 / 0.12)',
                e4: '0 0 0 1px rgb(32 40 32 / 0.06), 0 8px 16px rgb(32 40 32 / 0.06), 0 32px 64px -24px rgb(32 40 32 / 0.18)',
                brand: '0 1px 2px rgb(16 41 13 / 0.14), 0 6px 14px -6px rgb(52 127 36 / 0.45)',
            },

            transitionTimingFunction: {
                // Одна кривая на весь интерфейс.
                swift: 'cubic-bezier(0.32, 0.72, 0, 1)',
            },

            keyframes: {
                'fade-up': {
                    from: { opacity: '0', transform: 'translateY(6px)' },
                    to: { opacity: '1', transform: 'none' },
                },
                'fade-in': {
                    from: { opacity: '0' },
                    to: { opacity: '1' },
                },
                'toast-in': {
                    from: { opacity: '0', transform: 'translateY(8px) scale(0.98)' },
                    to: { opacity: '1', transform: 'none' },
                },
                shimmer: {
                    '100%': { transform: 'translateX(100%)' },
                },
            },

            animation: {
                'fade-up': 'fade-up 0.28s cubic-bezier(0.32, 0.72, 0, 1) both',
                'fade-in': 'fade-in 0.2s ease-out both',
                'toast-in': 'toast-in 0.24s cubic-bezier(0.32, 0.72, 0, 1) both',
            },
        },
    },

    plugins: [forms],
};
