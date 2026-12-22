#!/usr/bin/env bash
# Скачивает инструменты сборки в отдельную папку (около 315 МБ) и проверяет контрольные суммы.
# В систему ничего не устанавливается: чтобы убрать, достаточно удалить папку.
# Android SDK распространяется по лицензии Google: https://developer.android.com/studio/terms
set -euo pipefail

TOOLS="${AMID_ANDROID_TOOLS:-$HOME/amid-android-tools}"
mkdir -p "$TOOLS/downloads"

fetch() { # ссылка, имя файла, программа проверки, контрольная сумма
    local file="$TOOLS/downloads/$2"
    [ -f "$file" ] || curl -fL --retry 3 -o "$file.part" "$1"
    [ -f "$file" ] || mv "$file.part" "$file"
    echo "$4  $file" | "$3" -c - >/dev/null || { echo "Контрольная сумма не сошлась: $2" >&2; rm -f "$file"; exit 1; }
}

unpack() { # архив, куда
    [ -d "$TOOLS/$2" ] && return
    rm -rf "$TOOLS/unpack" && mkdir -p "$TOOLS/unpack"
    unzip -q "$TOOLS/downloads/$1" -d "$TOOLS/unpack"
    mv "$TOOLS"/unpack/* "$TOOLS/$2"
    rm -rf "$TOOLS/unpack"
}

# Java — сборка Amazon Corretto: с GitHub, где лежит Temurin, она качалась по 22 КБ/с.
fetch 'https://corretto.aws/downloads/resources/17.0.21.1.2/amazon-corretto-17.0.21.1.2-windows-x64-jdk.zip' \
    jdk.zip sha256sum 2c8f079d861a42574718085186dccd0a15376dd6922f6abd395b4be436d780c2
fetch 'https://dl.google.com/android/repository/build-tools_r35_windows.zip' \
    build-tools.zip sha1sum af059bb67cf7786f45ee0db85e2d24985df1b4b6
fetch 'https://dl.google.com/android/repository/platform-35_r02.zip' \
    platform.zip sha1sum 0bb560a90a7a2cbd0dd8348224d518b638fe7949

unpack jdk.zip jdk
unpack build-tools.zip build-tools
unpack platform.zip platform

echo "Инструменты готовы: $TOOLS"
