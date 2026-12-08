#!/usr/bin/env bash
#
# Установка и запуск ClickHouse внутри WSL для локальной разработки.
#
# Запускать из Windows одной командой:
#   wsl -d Ubuntu-24.04 -u root -e bash /mnt/c/OSPanel/home/Amid-AI/scripts/clickhouse-wsl-setup.sh
#
# Имя дистрибутива указано полностью: с коротким "Ubuntu" wsl отвечает
# WSL_E_DISTRO_NOT_FOUND. Запускать из PowerShell — Git Bash переписывает
# /mnt/c/... в путь Windows, и скрипт не находится.
#
# Скрипт идемпотентен: повторный запуск не ломает уже поднятый сервер,
# а лишь дополняет недостающее. Это важно, потому что WSL останавливает
# дистрибутив при простое, и запускать сервер приходится не один раз.
#
# Что делает:
#   1. ставит бинарник ClickHouse (без интерактивного установщика);
#   2. поднимает сервер на 8123, слушая все интерфейсы,
#      чтобы Windows видел его как localhost:8123;
#   3. заводит read-only учётную запись для инструментов агента —
#      тот самый рубеж на стороне СУБД, которого не хватало приёмке;
#   4. создаёт базу analytics.
#
# Схему таблиц скрипт НЕ создаёт: она описана в коде приложения
# (ClickHouseService::ensureTables) и должна создаваться оттуда,
# иначе появится второе определение схемы, расходящееся с первым.

set -euo pipefail

BIN_DIR=/opt/clickhouse
BIN="${BIN_DIR}/clickhouse"
LOG=/var/log/clickhouse-server.log
READONLY_USER=agent_readonly
READONLY_PASSWORD="${CLICKHOUSE_READONLY_PASSWORD:-preflight}"

echo "==> Проверка окружения"
if ! command -v curl >/dev/null 2>&1; then
    echo "    ставлю curl"
    apt-get update -qq
    apt-get install -y -qq curl ca-certificates
fi

echo "==> Установка бинарника ClickHouse"
if [ -x "${BIN}" ]; then
    echo "    уже установлен: $(${BIN} --version 2>/dev/null | head -1)"
else
    mkdir -p "${BIN_DIR}"
    cd "${BIN_DIR}"
    # Официальный установщик кладёт единственный самодостаточный бинарник.
    curl -sSL https://clickhouse.com/ | sh
    chmod +x "${BIN}"
    echo "    установлен: $(${BIN} --version 2>/dev/null | head -1)"
fi

echo "==> Конфигурация"
# Параметры сервера задаются файлом, а не ключами командной строки:
# самодостаточный бинарник отвергает --listen_host как неизвестную опцию.
CONF_DIR=/etc/clickhouse-server
mkdir -p "${CONF_DIR}" /var/lib/clickhouse /var/log

cat > "${CONF_DIR}/config.xml" <<'XML'
<clickhouse>
    <!-- 0.0.0.0 обязателен: слушая только петлю внутри WSL,
         сервер остаётся недостижимым со стороны Windows. -->
    <listen_host>0.0.0.0</listen_host>
    <http_port>8123</http_port>
    <tcp_port>9000</tcp_port>
    <path>/var/lib/clickhouse/</path>
    <tmp_path>/var/lib/clickhouse/tmp/</tmp_path>
    <user_files_path>/var/lib/clickhouse/user_files/</user_files_path>
    <users_config>users.xml</users_config>
    <default_profile>default</default_profile>
    <default_database>default</default_database>
    <mark_cache_size>1073741824</mark_cache_size>
    <logger>
        <level>information</level>
        <log>/var/log/clickhouse-server.log</log>
        <errorlog>/var/log/clickhouse-server.err.log</errorlog>
        <size>100M</size>
        <count>3</count>
    </logger>
</clickhouse>
XML

cat > "${CONF_DIR}/users.xml" <<XML
<clickhouse>
    <profiles>
        <default/>
        <!-- readonly=2 разрешает SELECT и изменение настроек, но запрещает
             DDL и DML. Именно это и проверяет приёмка попыткой CREATE TABLE. -->
        <readonly_profile><readonly>2</readonly></readonly_profile>
    </profiles>
    <users>
        <default>
            <password></password>
            <networks><ip>::/0</ip></networks>
            <profile>default</profile>
            <quota>default</quota>
        </default>
        <!-- Учётная запись инструментов агента объявляется здесь, а не через
             CREATE USER: SQL-управление доступом требует отдельного
             хранилища в user_directories, без которого CREATE USER молча
             не создаёт ничего. Объявление в файле работает с первого запуска
             сервера и не зависит от порядка команд. -->
        <${READONLY_USER}>
            <password>${READONLY_PASSWORD}</password>
            <networks><ip>::/0</ip></networks>
            <profile>readonly_profile</profile>
            <quota>default</quota>
        </${READONLY_USER}>
    </users>
    <quotas><default/></quotas>
</clickhouse>
XML
echo "    записана в ${CONF_DIR}, учётная запись ${READONLY_USER} объявлена"

echo "==> Запуск сервера"
if curl -s -m 3 http://127.0.0.1:8123/ping | grep -q "Ok"; then
    echo "    уже работает"
else
    nohup "${BIN}" server --config-file="${CONF_DIR}/config.xml" \
        >"${LOG}" 2>&1 &

    for _ in $(seq 1 30); do
        sleep 1
        if curl -s -m 2 http://127.0.0.1:8123/ping | grep -q "Ok"; then
            break
        fi
    done

    if ! curl -s -m 3 http://127.0.0.1:8123/ping | grep -q "Ok"; then
        echo "    НЕ ПОДНЯЛСЯ. Последние строки журнала:"
        tail -20 "${LOG}" || true
        exit 1
    fi
    echo "    поднят на 8123"
fi

# Ответ ClickHouse проверяется, а не отбрасывается: отправляя вывод
# в /dev/null, скрипт рапортовал об успехе там, где сервер возвращал
# исключение, и ошибка всплывала уже в приёмке, вдали от причины.
query() {
    local response
    response=$(curl -s -m 10 --data-binary "$1" http://127.0.0.1:8123/)

    if printf '%s' "${response}" | grep -q "DB::Exception"; then
        echo "    ОШИБКА ClickHouse на запросе: $1" >&2
        echo "    ${response}" >&2
        exit 1
    fi

    printf '%s' "${response}"
}

echo "==> База analytics"
query "CREATE DATABASE IF NOT EXISTS analytics" >/dev/null
echo "    готова"

echo "==> Проверка учётной записи только для чтения"
# Объявлена в users.xml выше; здесь подтверждается, что она действительно
# читает и действительно не пишет. Без этой проверки «настроено» и
# «работает» снова разъехались бы незаметно.
if ! curl -s -m 10 -u "${READONLY_USER}:${READONLY_PASSWORD}" \
        --data-binary "SELECT 1" http://127.0.0.1:8123/ | grep -q "^1$"; then
    echo "    ${READONLY_USER} не может читать — проверьте users.xml" >&2
    exit 1
fi

if curl -s -m 10 -u "${READONLY_USER}:${READONLY_PASSWORD}" \
        --data-binary "CREATE TABLE analytics.write_probe (a UInt8) ENGINE = Memory" \
        http://127.0.0.1:8123/ | grep -q "DB::Exception"; then
    echo "    ${READONLY_USER}: чтение работает, запись отклоняется"
else
    echo "    ${READONLY_USER} СМОГ СОЗДАТЬ ТАБЛИЦУ — профиль readonly не применён" >&2
    exit 1
fi

echo
echo "Готово. Проверка со стороны Windows:"
echo "  curl http://localhost:8123/ping"
echo
echo "Добавьте в .env:"
echo "  CLICKHOUSE_READONLY_USERNAME=${READONLY_USER}"
echo "  CLICKHOUSE_READONLY_PASSWORD=${READONLY_PASSWORD}"
echo
echo "Затем создайте таблицы из приложения и прогоните приёмку:"
echo "  php artisan tinker --execute=\"app(App\\Services\\Data\\ClickHouseService::class)->ensureTables();\""
echo "  php artisan analytics:preflight"
