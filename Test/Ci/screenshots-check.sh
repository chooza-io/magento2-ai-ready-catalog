#!/usr/bin/env bash
# Chooza AI-Ready Catalog (OSL-3.0).
#
# CI only: reads every screenshot with OCR (tesseract) before the screenshots are uploaded,
# and fails if any part of a secret is readable in one: the admin password ($ADMIN_PASSWORD),
# and the form keys and feed-address tokens that screenshots.mjs wrote to <secrets-file>.
#
#   bash Test/Ci/screenshots-check.sh <screenshot-dir> <secrets-file>
#
# A secret counts as readable when any 8 characters of it in a row appear in an image's text
# (case and spaces ignored), so a partly misread secret still fails. An image whose OCR text is
# nearly empty fails too: the check can't vouch for what it can't read. Secrets are never
# printed.
set -uo pipefail
dir="$1"
secrets_file="$2"
window=8

norm() { tr -d '[:space:]' | tr '[:upper:]' '[:lower:]'; }

mapfile -t secrets < <(
  { printf '%s\n' "${ADMIN_PASSWORD:-}"; cat "$secrets_file" 2> /dev/null; } |
    sed 's/[[:space:]]//g' | tr '[:upper:]' '[:lower:]' | grep -v '^$' | sort -u
)
if [ "${#secrets[@]}" -lt 2 ]; then
  # The password, plus at least one form key: fewer means the capture script recorded nothing.
  echo "FAIL only ${#secrets[@]} secrets to look for; expected the password, form keys and feed tokens"
  exit 1
fi
echo "Looking for ${#secrets[@]} secrets."

failures=0
checked=0
work=$(mktemp -d)
shopt -s nullglob
for img in "$dir"/*.png; do
  checked=$((checked + 1))
  name=$(basename "$img")
  # Twice the size: small admin text reads far better.
  convert "$img" -resize 200% "$work/big.png"
  text=$(tesseract "$work/big.png" - 2> /dev/null | norm)
  if [ "${#text}" -lt 50 ]; then
    echo "FAIL $name: OCR read almost nothing (${#text} characters)"
    failures=$((failures + 1))
    continue
  fi
  found=0
  for s in "${secrets[@]}"; do
    len=$window
    [ "${#s}" -lt "$len" ] && len=${#s}
    for ((i = 0; i + len <= ${#s}; i++)); do
      if [[ "$text" == *"${s:i:len}"* ]]; then
        found=1
        break 2
      fi
    done
  done
  if [ "$found" = 1 ]; then
    echo "FAIL $name: part of a secret is readable"
    failures=$((failures + 1))
  else
    echo "ok   $name (${#text} characters read)"
  fi
done
rm -rf "$work"

echo "Screenshots: $checked checked, $failures failed"
exit $((failures > 0 ? 1 : 0))
