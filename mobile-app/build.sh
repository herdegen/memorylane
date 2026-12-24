#!/usr/bin/env bash
# Construit l'application Android sans Android Studio (Node, JDK et Gradle en
# conteneurs). Résultat : backend/resources/app/memorylane.apk, servi par
# /application.
#
#   ./build.sh            version à installer et à partager (signée)
#   ./build.sh bundle     fichier .aab pour le Play Store (build/, non publié)
#   ./build.sh debug      version d'essai (build/, console dans logcat)
#
# Prérequis (une fois) — SDK hors dépôt, ~/.cache/android-sdk (le même que tv-app) :
#   sdkmanager --sdk_root=/sdk "platforms;android-37.0" "build-tools;36.0.0"
# Clé de signature hors dépôt : ~/.memorylane-app/ (créée au premier passage).
# ⚠️ La sauvegarder : sans elle, plus de mise à jour par-dessus l'appli installée.
# Nouvelle version : versionCode + versionName dans android/app/build.gradle.
#
# Autre serveur (installation chez soi) : ML_URL=https://photos.mafamille.fr ./build.sh
# Site protégé par mot de passe : ML_URL=https://dev.memory-lane.fr \
#   ML_AUTH_FILE=~/.memorylane-dev-password ./build.sh debug   (jamais publiée)
set -euo pipefail
cd "$(dirname "$0")"
MODE=${1:-release}
SDK=${ANDROID_SDK:-$HOME/.cache/android-sdk}
KEYS=${APP_KEYS:-$HOME/.memorylane-app}
GRADLE_CACHE=$HOME/.cache/gradle-memorylane
OUT=../backend/resources/app
export ML_URL=${ML_URL:-https://memory-lane.fr}
NODE_IMAGE=node:24-bookworm-slim
JDK_IMAGE=eclipse-temurin:21-jdk

case "$MODE" in
  release) TASK=assembleRelease; FILE=app/build/outputs/apk/release/app-release.apk ;;
  bundle)  TASK=bundleRelease;   FILE=app/build/outputs/bundle/release/app-release.aab ;;
  debug)   TASK=assembleDebug;   FILE=app/build/outputs/apk/debug/app-debug.apk ;;
  *) echo "usage : ./build.sh [release|bundle|debug]"; exit 1 ;;
esac
[ -d "$SDK/platforms/android-37.0" ] || { echo "SDK Android 37 absent de $SDK (voir l'en-tête de ce script)."; exit 1; }

export ML_AUTH_USER="" ML_AUTH_PASSWORD=""
if [ -n "${ML_AUTH_FILE:-}" ]; then
  [ "$MODE" = debug ] || { echo "Identifiants intégrés : version d'essai seulement (./build.sh debug)."; exit 1; }
  ML_AUTH_USER=$(grep '^identifiant' "$ML_AUTH_FILE" | cut -d: -f2- | xargs)
  ML_AUTH_PASSWORD=$(grep '^mot de passe' "$ML_AUTH_FILE" | cut -d: -f2- | xargs)
fi

mkdir -p "$KEYS" "$GRADLE_CACHE" build && chmod 700 "$KEYS"
if [ ! -f "$KEYS/release.keystore" ]; then
  echo "▶ Nouvelle clé de signature dans $KEYS (à sauvegarder)"
  (umask 077; head -c 32 /dev/urandom | base64 | tr -d '/+=\n' > "$KEYS/password")
  docker run --rm -u "$(id -u):$(id -g)" -v "$KEYS:/keys" "$JDK_IMAGE" keytool -genkeypair \
    -keystore /keys/release.keystore -alias memorylane-app -keyalg RSA -keysize 4096 -validity 36500 \
    -storepass:file /keys/password -keypass:file /keys/password \
    -dname "CN=MemoryLane, O=MemoryLane, C=FR" >/dev/null
fi

echo "▶ Capacitor ($ML_URL)"
docker run --rm -u "$(id -u):$(id -g)" -v /etc/passwd:/etc/passwd:ro -e HOME=/tmp -e ML_URL \
  -v "$PWD:/app" -w /app "$NODE_IMAGE" bash -euc '
    [ node_modules/.package-lock.json -nt package-lock.json ] || npm ci --no-audit --no-fund --silent
    npx cap telemetry off >/dev/null
    npx cap sync android'

echo "▶ Gradle ($TASK)"
docker run --rm -u "$(id -u):$(id -g)" -v /etc/passwd:/etc/passwd:ro \
  -e HOME=/gradle -e GRADLE_USER_HOME=/gradle -e ANDROID_HOME=/sdk -e ANDROID_USER_HOME=/gradle/android \
  -e ML_URL -e ML_AUTH_USER -e ML_AUTH_PASSWORD -e ML_KEYS=/keys \
  -v "$SDK:/sdk" -v "$GRADLE_CACHE:/gradle" -v "$KEYS:/keys:ro" -v "$PWD:/app" -w /app/android \
  "$JDK_IMAGE" ./gradlew --no-daemon --console=plain -q "$TASK"

VNAME=$(grep -oP 'versionName "\K[^"]+' android/app/build.gradle)
VCODE=$(grep -oP 'versionCode \K\d+' android/app/build.gradle)
if [ "$MODE" != release ]; then
  cp "android/$FILE" "build/memorylane-$MODE.${FILE##*.}"
  echo "✅ mobile-app/build/memorylane-$MODE.${FILE##*.} ($VNAME, $ML_URL), non publiée"
  exit 0
fi
mkdir -p "$OUT"
cp "android/$FILE" "$OUT/memorylane.apk"
# Empreinte de la clé : /.well-known/assetlinks.json (liens ouverts dans l'appli).
CERT=$(docker run --rm -v "$KEYS:/keys:ro" "$JDK_IMAGE" keytool -list -v -keystore /keys/release.keystore \
  -storepass:file /keys/password -alias memorylane-app | grep -oP 'SHA256: \K[0-9A-F:]+' | head -1)
printf '{"version":"%s","code":%s,"size":%s,"url":"%s","cert":"%s"}\n' \
  "$VNAME" "$VCODE" "$(stat -c %s "$OUT/memorylane.apk")" "$ML_URL" "$CERT" > "$OUT/version.json"
echo "✅ $(du -h "$OUT/memorylane.apk" | cut -f1) → $OUT/memorylane.apk ($VNAME)"
