#!/usr/bin/env bash
#
# Reelmap local dev — one command to run the whole stack on a Mac.
#
#   ./scripts/dev.sh                Boot backend + build & launch the iOS app (default)
#   ./scripts/dev.sh start          Boot backend + Metro only for iOS (fast; after a first build)
#   ./scripts/dev.sh android        Boot backend + build & launch on a connected Android device
#   ./scripts/dev.sh android-start  Boot backend + Metro only for Android (fast; after a first build)
#   ./scripts/dev.sh android-emulator        Same, on an Android emulator (boots it; REELMAP_AVD names it)
#   ./scripts/dev.sh android-emulator-start  Boot backend + Metro only for the emulator
#   ./scripts/dev.sh backend        Boot backend services + a FRESH queue worker (re-run after code changes to reload it)
#   ./scripts/dev.sh stop           Stop the backend stack
#
# Backend runs in Docker (Postgres/PostGIS, Redis, Meilisearch, Mailpit, PHP 8.4).
# The API is at http://localhost:8080, Mailpit (captured emails) at http://localhost:8025.
# The mobile app is a custom dev client, so a build runs natively (~2-3 min the first
# time); use the `*-start` modes afterwards for fast JS refresh.
#
# iOS points at localhost. A PHYSICAL Android device can't reach localhost, so
# `android` points it at this Mac's LAN IP (phone + Mac must share Wi-Fi). An
# emulator reaches this Mac at 10.0.2.2, whatever network the Mac is on.
# The Android map also needs GOOGLE_MAPS_ANDROID_KEY set (see app.config.ts).

set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
API_DIR="$ROOT/apps/api"
MOBILE_DIR="$ROOT/apps/mobile"
CONTAINER="api-laravel.test-1"
API_URL="${EXPO_PUBLIC_API_URL:-http://localhost:8080}"
MODE="${1:-run}"

log() { printf '\n\033[1;36m▶ %s\033[0m\n' "$1"; }
die() { printf '\033[1;31m✗ %s\033[0m\n' "$1" >&2; exit 1; }

stop_backend() {
  log "Stopping backend services…"
  ( cd "$API_DIR" && docker compose down )
}

# yt-dlp powers the video SourceAdapter (T-074): it downloads a reel's real
# video so the pipeline extracts scene keyframes + audio, not just the caption.
# The Sail image ships python3 but not yt-dlp, so drop in the standalone binary
# once per container (idempotent). Not fatal if it fails — the pipeline then
# falls back to the caption-only oEmbed path. Prod bakes yt-dlp into the image.
ensure_yt_dlp() {
  if docker exec "$CONTAINER" sh -lc 'command -v yt-dlp >/dev/null 2>&1'; then
    return
  fi
  log "Installing yt-dlp in the API container (video ingestion)…"
  # -f: fail on an HTTP error instead of writing the error body into the binary
  # (which would pass the command -v check next run and silently stay broken).
  docker exec "$CONTAINER" sh -lc \
    'curl -fsSL https://github.com/yt-dlp/yt-dlp/releases/latest/download/yt-dlp -o /usr/local/bin/yt-dlp && chmod a+rx /usr/local/bin/yt-dlp' \
    || echo "  (heads up: yt-dlp install failed — video posts fall back to the caption-only path)"
}

boot_backend() {
  docker info >/dev/null 2>&1 || die "Docker isn't running — start Docker Desktop first."

  log "Booting backend services (Postgres, Redis, Meilisearch, Mailpit, API)…"
  ( cd "$API_DIR" && WWWUSER="$(id -u)" WWWGROUP="$(id -g)" docker compose up -d )

  log "Waiting for the API container…"
  for _ in $(seq 1 45); do
    if docker exec "$CONTAINER" php artisan --version >/dev/null 2>&1; then break; fi
    sleep 2
  done
  docker exec "$CONTAINER" php artisan --version >/dev/null 2>&1 || die "API container never came up."

  log "Running database migrations…"
  docker exec "$CONTAINER" php artisan migrate --force

  ensure_yt_dlp

  # The queue worker drives the share/analysis pipeline AND sends the queued
  # emails (verification, invites). It boots the Laravel app ONCE and holds the
  # code in memory, so a worker left running from a previous branch/edit keeps
  # executing STALE pipeline/job code (a top cause of "the fix didn't work").
  # Always cycle it — stop any running worker, then start a fresh one on the
  # current code. (A bare `queue:restart` would just stop this unsupervised
  # worker without respawning it, so we kill + start instead.)
  log "Starting a fresh queue worker…"
  # `[q]ueue:work` (a regex that matches "queue:work") keeps pkill from matching
  # its OWN wrapper shell — whose command line literally contains "[q]ueue:work",
  # which the regex does not match — so it kills only the real worker. The `|| true`
  # keeps a no-match (or a self-terminated shell) from tripping `set -e`.
  docker exec "$CONTAINER" sh -lc 'pkill -f "[q]ueue:work" 2>/dev/null; sleep 1' || true
  docker exec -d "$CONTAINER" sh -lc \
    'php artisan queue:work redis --queue=ingest,fetch,media,transcribe,analyze,resolve,publish,notifications,default,housekeeping --sleep=1 --tries=2 --timeout=600 >> storage/logs/worker.log 2>&1'

  printf '\n  API health : %s/api/v1/health\n  Mailpit    : http://localhost:8025\n' "$API_URL"
}

use_node() {
  # Expo SDK 57 tooling needs Node >= 20.19; prefer a modern nvm install if present.
  for v in v22.22.2 v22; do
    if [ -d "$HOME/.nvm/versions/node/$v/bin" ]; then
      export PATH="$HOME/.nvm/versions/node/$v/bin:$PATH"; return
    fi
  done
}

lan_ip() { ipconfig getifaddr en0 2>/dev/null || ipconfig getifaddr en1 2>/dev/null || true; }

launch_ios() {
  use_node; cd "$MOBILE_DIR"
  if [ "${1:-}" = start ]; then
    # --clear wipes Metro's transform cache on startup. Git preserves file mtimes
    # across a branch switch, so Metro can otherwise serve a STALE (or broken
    # half-applied) transform of a changed file — a crash the app's ErrorBoundary
    # silently swallows. Costs a one-time cache rebuild; Fast Refresh stays fast.
    log "Starting Metro with a clean cache (press i to open iOS). API: $API_URL"
    EXPO_PUBLIC_API_URL="$API_URL" npx expo start --dev-client --clear
  else
    log "Building & launching the iOS app (first run ~2-3 min). API: $API_URL"
    EXPO_PUBLIC_API_URL="$API_URL" npx expo run:ios
  fi
}

# $1 = API URL, $2 = `start` for Metro only, $3 = device for `expo run:android`
# (empty: Expo asks).
run_android() {
  local url="$1" mode="${2:-}" device="${3:-}"
  [ -n "${GOOGLE_MAPS_ANDROID_KEY:-}" ] || echo "  (heads up: GOOGLE_MAPS_ANDROID_KEY is unset — the map screen will be blank on Android. After setting it, run: npx expo prebuild --platform android --clean)"
  use_node; cd "$MOBILE_DIR"
  if [ "$mode" = start ]; then
    # --clear: fresh Metro cache (see the iOS note) so a branch switch can't leave
    # the device running a stale JS bundle.
    EXPO_PUBLIC_API_URL="$url" npx expo start --dev-client --clear
  else
    log "Building & launching on Android…"
    EXPO_PUBLIC_API_URL="$url" npx expo run:android --device ${device:+"$device"}
  fi
}

launch_android() {
  local ip url; ip="$(lan_ip)"
  [ -n "$ip" ] || die "Couldn't detect this Mac's LAN IP (en0/en1) — connect to Wi-Fi first."
  url="http://$ip:8080"
  log "Android points at $url — make sure your phone is on the SAME Wi-Fi (a physical device can't reach localhost) and shows up in: adb devices."
  run_android "$url" "${1:-}"
}

# The serial of the running emulator whose virtual device is $2.
emulator_serial() {
  local serial
  for serial in $("$1" devices | awk '/^emulator-/ { print $1 }'); do
    [ "$("$1" -s "$serial" emu avd name 2>/dev/null | head -n 1 | tr -d '\r')" = "$2" ] && { echo "$serial"; return; }
  done
  return 0
}

# Boot the emulator unless it is already up, and wait until Android answers.
# By NAME, never "whichever is running": that one may belong to another project.
# The same name goes to `expo run:android --device`, so a phone that is also
# plugged in is never picked by accident.
ensure_emulator() {
  export ANDROID_HOME="${ANDROID_HOME:-$HOME/Library/Android/sdk}"
  local adb="$ANDROID_HOME/platform-tools/adb" emulator="$ANDROID_HOME/emulator/emulator" avds serial booted=""
  [ -x "$adb" ] && [ -x "$emulator" ] \
    || die "Android SDK not found in $ANDROID_HOME — install platform-tools and emulator with Android Studio, or set ANDROID_HOME."
  export PATH="$ANDROID_HOME/platform-tools:$PATH"

  EMULATOR_AVD="${REELMAP_AVD:-}"
  if [ -z "$EMULATOR_AVD" ]; then
    # Names have no spaces; the emulator also prints log lines here, which do.
    avds="$("$emulator" -list-avds | grep -v ' ' || true)"
    [ -n "$avds" ] || die "No Android virtual device — create one in Android Studio (Device Manager)."
    [ "$(echo "$avds" | wc -l)" -eq 1 ] || die "Several Android virtual devices; pick one with REELMAP_AVD=<name>: $(echo "$avds" | tr '\n' ' ')"
    EMULATOR_AVD="$avds"
  fi

  if [ -z "$(emulator_serial "$adb" "$EMULATOR_AVD")" ]; then
    log "Starting the Android emulator ($EMULATOR_AVD)…"
    nohup "$emulator" -avd "$EMULATOR_AVD" >/dev/null 2>&1 &
  fi
  for _ in $(seq 1 90); do
    serial="$(emulator_serial "$adb" "$EMULATOR_AVD")"
    if [ -n "$serial" ] && [ "$("$adb" -s "$serial" shell getprop sys.boot_completed 2>/dev/null | tr -d '\r')" = 1 ]; then
      booted=1; break
    fi
    sleep 2
  done
  [ -n "$booted" ] || die "The emulator $EMULATOR_AVD did not finish starting in 3 minutes."
}

launch_android_emulator() {
  log "The Android emulator reaches the API at http://10.0.2.2:8080"
  run_android "http://10.0.2.2:8080" "${1:-}" "${EMULATOR_AVD:-}"
}

case "$MODE" in
  stop)          stop_backend ;;
  backend)       boot_backend ;;
  run)           boot_backend; launch_ios ;;
  start)         boot_backend; launch_ios start ;;
  android)       boot_backend; launch_android ;;
  android-start) boot_backend; launch_android start ;;
  # The emulator first: a missing SDK should fail before the backend boots.
  android-emulator)       ensure_emulator; boot_backend; launch_android_emulator ;;
  android-emulator-start) ensure_emulator; boot_backend; launch_android_emulator start ;;
  *) die "Unknown mode '$MODE'. Use: run | start | android | android-start | android-emulator | android-emulator-start | backend | stop" ;;
esac
