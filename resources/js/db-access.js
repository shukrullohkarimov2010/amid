/**
 * Запросы на подключение базы данных: поведение форм и панели решения.
 *
 * Пароль учётной записи вводит только администратор. Он уходит на сервер
 * одним запросом проверки или при согласовании и нигде в странице не
 * выводится и не сохраняется в браузере.
 */

import { readableText } from './readable';

const DEFAULT_PORTS = { mysql: '3306', pgsql: '5432', sqlsrv: '1433' };

const csrfToken = () => document.querySelector('meta[name="csrf-token"]')?.content ?? '';

/** Показать уведомление, если оно доступно (на странице всегда есть, но не падаем без него). */
const notify = (message, type = 'success') => {
    if (typeof window.toast === 'function') {
        window.toast(message, type);
    }
};

/** Блок «Нет прав на базу» слушает эти события: проверка и блок живут в разных частях страницы. */
const clearGrantHelp = () => window.dispatchEvent(new CustomEvent('dba-grant-clear'));

const offerGrantHelp = (data) => {
    const grant = data?.grant ?? data?.details?.grant ?? null;

    if ((data?.needs_grant ?? data?.details?.needs_grant) && grant) {
        window.dispatchEvent(new CustomEvent('dba-grant-needed', { detail: grant }));
    }
};

// Страницы со своим скриптом проверки (например «1С») пользуются теми же событиями.
window.dbaGrantHelp = { clear: clearGrantHelp, offer: offerGrantHelp };

export function registerDbAccess(Alpine) {
    /**
     * Защита от двойной отправки: после первого нажатия кнопка недоступна.
     * При возврате на страницу кнопкой «Назад» (кэш браузера) состояние сбрасывается.
     */
    Alpine.data('dbaForm', () => ({
        busy: false,

        init() {
            window.addEventListener('pageshow', (event) => {
                if (event.persisted) {
                    this.busy = false;
                }
            });
        },

        submit() {
            this.busy = true;
        },
    }));

    /**
     * Форма запроса: порт подставляется по выбранной СУБД, пока человек не ввёл свой.
     */
    Alpine.data('dbaCreateForm', ({ driver = '', port = '' } = {}) => ({
        busy: false,
        driver,
        port,

        init() {
            window.addEventListener('pageshow', (event) => {
                if (event.persisted) {
                    this.busy = false;
                }
            });
        },

        syncPort() {
            const knownDefaults = Object.values(DEFAULT_PORTS);
            const suggested = DEFAULT_PORTS[this.driver] ?? '';

            if (this.port === '' || knownDefaults.includes(String(this.port))) {
                this.port = suggested;
            }
        },

        submit() {
            this.busy = true;
        },
    }));

    /**
     * Панель решения администратора: проверка учётной записи без перезагрузки страницы
     * и условные чекбоксы подтверждения.
     */
    Alpine.data('dbaDecision', ({ testUrl, writeRisk = false, hasCurrent = false } = {}) => ({
        testUrl,
        hasCurrent,
        testing: false,
        busy: false,
        result: null,
        writeRisk,
        riskAccepted: writeRisk,

        init() {
            window.addEventListener('pageshow', (event) => {
                if (event.persisted) {
                    this.busy = false;
                    this.testing = false;
                }
            });
        },

        /** Любое изменение логина или пароля обесценивает прошлую проверку. */
        resetResult() {
            this.result = null;
            this.writeRisk = false;
            this.riskAccepted = false;
            clearGrantHelp();
        },

        get tableCount() {
            const tables = this.result?.tables;

            if (Array.isArray(tables)) {
                return tables.length;
            }

            return Number.isFinite(Number(tables)) && tables !== null ? Number(tables) : null;
        },

        get tableNames() {
            return Array.isArray(this.result?.tables) ? this.result.tables.slice(0, 12).map(String) : [];
        },

        get hiddenTables() {
            return Array.isArray(this.result?.tables) ? Math.max(0, this.result.tables.length - 12) : 0;
        },

        async check({ afterGrant = false } = {}) {
            const username = this.$refs.username.value.trim();
            const password = this.$refs.password.value;

            if (username === '' || password === '') {
                this.result = {
                    ok: false,
                    message: 'Введите логин и пароль учётной записи, затем нажмите «Проверить».',
                    warnings: [],
                    hasWritePrivileges: false,
                    tables: null,
                };
                return;
            }

            this.testing = true;
            this.result = null;
            // Результат выдачи прав остаётся на экране, пока идёт повторная проверка после неё.
            if (!afterGrant) {
                clearGrantHelp();
            }

            try {
                const response = await fetch(this.testUrl, {
                    method: 'POST',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': csrfToken(),
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    body: JSON.stringify({ username, password }),
                });

                let data = {};
                try {
                    data = await response.json();
                } catch (e) {
                    data = {};
                }

                if (!response.ok && data.ok === undefined) {
                    const firstError = Object.values(data.errors ?? {}).flat()[0];
                    const fallback = response.status === 419
                        ? 'Сессия устарела. Обновите страницу и повторите проверку.'
                        : (response.status === 403 ? 'Недостаточно прав для проверки подключения.' : 'Не удалось выполнить проверку. Попробуйте ещё раз.');
                    this.result = { ok: false, message: readableText(firstError ?? data.message, fallback), warnings: [], hasWritePrivileges: false, tables: null };
                    return;
                }

                this.result = {
                    ok: Boolean(data.ok),
                    message: readableText(data.message, data.ok ? 'Подключение работает.' : 'Подключиться не удалось.'),
                    warnings: Array.isArray(data.warnings) ? data.warnings.map(String) : [],
                    hasWritePrivileges: Boolean(data.hasWritePrivileges),
                    tables: data.tables ?? null,
                };
                this.writeRisk = this.result.hasWritePrivileges;
                if (!this.writeRisk) {
                    this.riskAccepted = false;
                }
                offerGrantHelp(data);
            } catch (error) {
                this.result = {
                    ok: false,
                    message: 'Не удалось связаться с сервером. Проверьте соединение и повторите.',
                    warnings: [],
                    hasWritePrivileges: false,
                    tables: null,
                };
            } finally {
                this.testing = false;
            }
        },

        submit() {
            this.busy = true;
        },
    }));

    /**
     * Готовый SQL для учётной записи только на чтение: выбор СУБД и копирование.
     */
    Alpine.data('dbaSqlHint', ({ driver = 'mysql' } = {}) => ({
        driver,
        copied: false,

        async copy() {
            const node = this.$refs[this.driver];
            const text = node ? node.innerText.trim() : '';

            if (text === '') {
                return;
            }

            try {
                if (navigator.clipboard && window.isSecureContext) {
                    await navigator.clipboard.writeText(text);
                } else {
                    const area = document.createElement('textarea');
                    area.value = text;
                    area.setAttribute('readonly', '');
                    area.style.position = 'fixed';
                    area.style.opacity = '0';
                    document.body.appendChild(area);
                    area.select();
                    const done = document.execCommand('copy');
                    document.body.removeChild(area);
                    if (!done) {
                        throw new Error('copy failed');
                    }
                }
                this.copied = true;
                notify('SQL скопирован в буфер обмена');
                setTimeout(() => { this.copied = false; }, 2000);
            } catch (e) {
                notify('Не удалось скопировать. Выделите текст вручную.', 'error');
            }
        },
    }));

    /**
     * «Нет прав на базу»: SQL для администратора СУБД и выдача права SELECT прямо из платформы.
     * Логин и пароль администратора СУБД уходят одним запросом и в странице не остаются:
     * поле пароля очищается сразу после ответа, в хранилище браузера и консоль ничего не пишется.
     */
    Alpine.data('dbaGrantHelp', ({ grantUrl = null, readPasswordField = null } = {}) => ({
        grantUrl,
        readPasswordField,
        createSql: '',
        grant: null,
        granted: null,
        showSql: false,
        copied: false,
        busy: false,
        error: '',
        adminUsername: '',
        accountHost: '',
        confirmed: false,

        get canExecute() {
            return Boolean(this.grantUrl) && this.grant?.driver === 'mysql';
        },

        get statement() {
            if (!this.grant) {
                return '';
            }

            const host = this.accountHost.trim() || this.grant.account_host || '%';

            return "GRANT SELECT ON `" + this.grant.database + "`.* TO '" + this.grant.username + "'@'" + host + "'";
        },

        onNeeded(grant) {
            this.grant = grant;
            this.createSql = '';
            this.granted = null;
            this.showSql = false;
            this.accountHost = '';
            this.error = '';
            this.confirmed = false;
        },

        clear() {
            this.grant = null;
            this.createSql = '';
            this.granted = null;
            this.showSql = false;
            this.error = '';
            this.confirmed = false;
            this.wipePassword();
        },

        wipePassword() {
            const field = document.getElementById('dba-grant-admin-password');
            if (field) {
                field.value = '';
            }
        },

        openModal() {
            this.error = '';
            window.dispatchEvent(new CustomEvent('open-modal', { detail: 'dba-grant' }));
        },

        async copySql(which = 'grant') {
            const text = (which === 'create' ? this.createSql : this.grant?.sql) ?? '';

            if (text === '') {
                return;
            }

            try {
                if (navigator.clipboard && window.isSecureContext) {
                    await navigator.clipboard.writeText(text);
                } else {
                    const area = document.createElement('textarea');
                    area.value = text;
                    area.setAttribute('readonly', '');
                    area.style.position = 'fixed';
                    area.style.opacity = '0';
                    document.body.appendChild(area);
                    area.select();
                    const done = document.execCommand('copy');
                    document.body.removeChild(area);
                    if (!done) {
                        throw new Error('copy failed');
                    }
                }
                this.copied = true;
                notify('SQL скопирован в буфер обмена');
                setTimeout(() => { this.copied = false; }, 2000);
            } catch (e) {
                notify('Не удалось скопировать. Выделите текст вручную.', 'error');
            }
        },

        /** Поля запроса. Пароль учётки чтения (если он введён рядом) нужен серверу только для проверки после выдачи. */
        payload(password) {
            const body = {
                admin_username: this.adminUsername.trim(),
                admin_password: password,
                target_username: this.grant.username,
                account_host: this.accountHost.trim() || this.grant.account_host || '',
                confirm: true,
            };
            const readPassword = this.readPasswordField ? document.getElementById(this.readPasswordField)?.value : '';

            if (readPassword) {
                body.password = readPassword;
            }

            return body;
        },

        async submitGrant() {
            if (!this.canExecute || this.busy) {
                return;
            }

            const field = document.getElementById('dba-grant-admin-password');
            const password = field ? field.value : '';

            if (this.adminUsername.trim() === '' || password === '') {
                this.error = 'Введите логин и пароль администратора СУБД.';
                return;
            }

            if (!this.confirmed) {
                this.error = 'Отметьте, что вы понимаете, что будет выполнено.';
                return;
            }

            this.busy = true;
            this.error = '';
            let succeeded = false;

            try {
                const response = await fetch(this.grantUrl, {
                    method: 'POST',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': csrfToken(),
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    body: JSON.stringify(this.payload(password)),
                });

                let data = {};
                try {
                    data = await response.json();
                } catch (e) {
                    data = {};
                }

                if (response.ok && data.ok) {
                    succeeded = true;
                    this.granted = {
                        message: readableText(data.message, 'Права выданы.'),
                        executed: data.executed_sql ? String(data.executed_sql) : '',
                        probe: data.probe ? { ok: Boolean(data.probe.ok), message: String(data.probe.message ?? '') } : null,
                    };
                } else {
                    const firstError = Object.values(data.errors ?? {}).flat()[0];
                    const serverText = response.status === 422 ? (firstError ?? data.message) : (data.message ?? firstError);
                    this.error = readableText(serverText, response.status === 419
                        ? 'Сессия устарела. Обновите страницу и повторите.'
                        : 'Не удалось выдать права. Попробуйте ещё раз.');
                    // Нет учётной записи или права не выдать: администратору остаётся готовый SQL.
                    this.showSql = true;
                    if (data.needs_create_user && data.create_user_sql) {
                        this.createSql = String(data.create_user_sql);
                    }
                }
            } catch (e) {
                this.error = 'Не удалось связаться с сервером. Проверьте соединение и повторите.';
            } finally {
                // Пароль администратора СУБД не остаётся в странице ни при каком ответе.
                this.wipePassword();
                this.busy = false;
            }

            if (succeeded) {
                this.confirmed = false;
                window.dispatchEvent(new CustomEvent('close-modal', { detail: 'dba-grant' }));
                // Подключение перепроверяется само: блок результата проверки обновится.
                setTimeout(() => window.dispatchEvent(new CustomEvent('dba-grant-done')), 150);
            }
        },
    }));
}
