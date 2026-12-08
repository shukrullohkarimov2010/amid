/**
 * Поведение каркаса интерфейса: боковая панель, быстрый переход, уведомления.
 *
 * Всё держится на Alpine и не знает ни о ролях, ни о маршрутах: перечень
 * пунктов быстрого перехода собирается из самой боковой панели, поэтому
 * видимость разделов по-прежнему определяют серверные проверки в шаблоне.
 */

const STORAGE_KEY = 'amid.sidebar';

/** localStorage может быть закрыт (приватный режим, запрет сайта): любая ошибка — это «нет значения». */
const readStored = (key) => {
    try {
        return window.localStorage.getItem(key);
    } catch (e) {
        return null;
    }
};

const writeStored = (key, value) => {
    try {
        window.localStorage.setItem(key, value);
    } catch (e) {
        /* состояние просто не запомнится */
    }
};

/**
 * Показать уведомление. Доступно из любого скрипта страницы:
 *   window.toast('Сохранено');
 *   window.toast('Не удалось отправить', 'error');
 * Типы: success | error | warning | info.
 */
const pushToast = (Alpine) => (message, type = 'success', timeout = 5000) => {
    Alpine.store('toasts').add(String(message), type, timeout);
};

export function registerUi(Alpine) {
    Alpine.store('toasts', {
        items: [],
        seq: 0,

        add(message, type = 'success', timeout = 5000) {
            const id = ++this.seq;
            this.items.push({ id, message, type });
            // Ошибки не пропадают сами слишком быстро: их надо успеть прочитать.
            const ttl = type === 'error' ? Math.max(timeout, 8000) : timeout;
            if (ttl > 0) {
                setTimeout(() => this.remove(id), ttl);
            }

            return id;
        },

        remove(id) {
            this.items = this.items.filter((item) => item.id !== id);
        },
    });

    window.toast = pushToast(Alpine);

    Alpine.data('appShell', () => ({
        mobileOpen: false,
        collapsed: document.documentElement.dataset.sidebar === 'collapsed',

        toggleCollapse() {
            this.collapsed = !this.collapsed;
            if (this.collapsed) {
                document.documentElement.dataset.sidebar = 'collapsed';
            } else {
                delete document.documentElement.dataset.sidebar;
            }
            writeStored(STORAGE_KEY, this.collapsed ? 'collapsed' : 'expanded');
        },

        openMobile() {
            this.mobileOpen = true;
        },

        closeMobile() {
            this.mobileOpen = false;
        },
    }));

    /**
     * Быстрый переход: поиск по разделам, доступным пользователю.
     * Пункты берутся из элементов с data-nav-item в боковой панели.
     */
    Alpine.data('navSearch', () => ({
        query: '',
        open: false,
        index: 0,
        items: [],

        init() {
            this.items = [...document.querySelectorAll('[data-nav-item]')].map((node) => ({
                label: node.dataset.navItem,
                href: node.getAttribute('href'),
            }));
        },

        get results() {
            const needle = this.query.trim().toLowerCase();

            return needle === ''
                ? this.items
                : this.items.filter((item) => item.label.toLowerCase().includes(needle));
        },

        focus() {
            this.$refs.input.focus();
            this.$refs.input.select();
            this.open = true;
        },

        move(step) {
            const total = this.results.length;
            if (total === 0) {
                return;
            }
            this.index = (this.index + step + total) % total;
        },

        go() {
            const target = this.results[this.index];
            if (target) {
                window.location.href = target.href;
            }
        },

        close() {
            this.open = false;
            this.index = 0;
        },
    }));
}
