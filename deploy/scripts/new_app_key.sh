#!/usr/bin/env bash
# Generates a new Laravel APP_KEY and copies it to the Windows clipboard WITHOUT displaying it.
#
#   bash deploy/scripts/new_app_key.sh          # generate + copy to clipboard
#   bash deploy/scripts/new_app_key.sh --clear  # wipe the clipboard afterwards
#
# Then: Railway -> backend service -> Variables -> New Variable -> name APP_KEY, paste (Ctrl+V), save.
# The key is never written to a file, the terminal, the repository or any chat.
# It also signs the app's login tokens: changing it later logs everybody out (harmless).
set -euo pipefail
PHP="${PHP_BIN:-/c/xampp/php/php.exe}"
if [ "${1:-}" = "--clear" ]; then
  printf ' ' | clip.exe
  echo "Clipboard cleared."
  exit 0
fi
key="$("$PHP" -r 'echo "base64:" . base64_encode(random_bytes(32));')"
# Format check without revealing the key: "base64:" + 44 characters encoding 32 bytes.
[ "${#key}" -eq 51 ] || { echo "ABORT: unexpected key length"; exit 1; }
printf '%s' "$key" | clip.exe
unset key
echo "A new APP_KEY is on the clipboard (not shown). Paste it into Railway as APP_KEY, then run:"
echo "  bash deploy/scripts/new_app_key.sh --clear"
