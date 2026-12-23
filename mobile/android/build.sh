#!/usr/bin/env bash
# Собирает «build/Амид AI.apk» без Gradle. Сначала один раз: bash get_tools.sh
#
# Ключ подписи создаётся при первой сборке и лежит рядом с инструментами, не в проекте. Его нужно сохранить:
# обновление, подписанное другим ключом, телефон поверх прежней версии не установит.
set -euo pipefail

cd "$(dirname "$0")"

TOOLS="${AMID_ANDROID_TOOLS:-$HOME/amid-android-tools}"
JDK="$TOOLS/jdk/bin"
BT="$TOOLS/build-tools"
ANDROID="$TOOLS/platform/android.jar"
KEY="$TOOLS/amid-release.keystore"
# Путь в виде file:... Git Bash сам в виндовый не переводит.
PASS="$(cygpath -m "$TOOLS/amid-release.password")"
VERSION_CODE="${VERSION_CODE:-5}"
VERSION_NAME="${VERSION_NAME:-1.4}"

[ -x "$JDK/javac.exe" ] && [ -f "$ANDROID" ] || { echo "Нет инструментов: bash get_tools.sh" >&2; exit 1; }

rm -rf build && mkdir -p build/gen build/classes build/dex

"$BT/aapt2.exe" compile --dir res -o build/resources.zip
"$BT/aapt2.exe" link -o build/unsigned.apk -I "$ANDROID" --manifest AndroidManifest.xml --java build/gen \
    --min-sdk-version 24 --target-sdk-version 35 --version-code "$VERSION_CODE" --version-name "$VERSION_NAME" \
    build/resources.zip

"$JDK/javac.exe" -encoding UTF-8 -Xlint:-options -source 8 -target 8 -bootclasspath "$ANDROID" -d build/classes \
    src/tj/amid/ai/*.java build/gen/tj/amid/ai/R.java

"$JDK/java.exe" -cp "$BT/lib/d8.jar" com.android.tools.r8.D8 --release --lib "$ANDROID" --min-api 24 \
    --output build/dex $(find build/classes -name '*.class')

# Дозаписью, чтобы не перепаковать resources.arsc: он обязан остаться несжатым.
python -I -c "import zipfile; zipfile.ZipFile('build/unsigned.apk', 'a').write('build/dex/classes.dex', 'classes.dex', zipfile.ZIP_DEFLATED)"
"$BT/zipalign.exe" -f -p 4 build/unsigned.apk build/aligned.apk

if [ ! -f "$KEY" ]; then
    python -I -c "import secrets, sys; open(sys.argv[1], 'w').write(secrets.token_urlsafe(24))" "$PASS"
    "$JDK/keytool.exe" -genkeypair -keystore "$KEY" -storetype PKCS12 -alias amid -keyalg RSA -keysize 2048 \
        -validity 10000 -storepass:file "$PASS" -dname "CN=AMID AI, O=AMID, C=TJ"
fi

"$JDK/java.exe" -jar "$BT/lib/apksigner.jar" sign --ks "$KEY" --ks-pass "file:$PASS" \
    --out build/signed.apk build/aligned.apk
"$JDK/java.exe" -jar "$BT/lib/apksigner.jar" verify --print-certs build/signed.apk | head -2

# Русское имя даётся в конце: виндовым программам кириллица в аргументах доходит не всегда.
mv build/signed.apk "build/Амид AI.apk"
rm -f build/unsigned.apk build/aligned.apk build/signed.apk.idsig
ls -l "build/Амид AI.apk"
