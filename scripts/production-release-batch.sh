#!/usr/bin/env bash
set -euo pipefail
umask 077
cd "$(git rev-parse --show-toplevel)"
live="$HOME/public_html"
logs="$HOME/softkom-logs"
manifest="${1:?Supply approved batch manifest}"
mkdir -p "$logs" "$HOME/softkom-backups"
exec 9>"$logs/production-release.lock"
flock -n 9
[ -s "$manifest" ]
backup=$(mktemp -d "$HOME/softkom-backups/batch.XXXXXX")
cp "$manifest" "$backup/manifest.tsv"
manifest="$backup/manifest.tsv"
awk -F '\t' 'NF!=3 || seen[$3]++ {bad=1} END {exit (bad || NR==0)}' "$manifest"
bash scripts/production-release-check.sh "$manifest"
declare -a paths=() temps=() applied=()
cleanup() {
  rc=$?
  trap - EXIT
  if [ "$rc" != 0 ]; then
    for ((i=${#applied[@]}-1;i>=0;i--)); do
      p="${applied[i]}"
      t=$(mktemp "$(dirname "$live/$p")/.softkom-rollback.XXXXXX") || exit 2
      cp -p "$backup/original/$p" "$t" && mv -f "$t" "$live/$p" || { echo "ROLLBACK FAILED: $backup" >&2; exit 2; }
    done
  fi
  for t in "${temps[@]}"; do rm -f "$t"; done
  echo "Recovery directory: $backup"
  exit "$rc"
}
trap cleanup EXIT
trap 'exit 1' HUP INT TERM
while IFS=$'\t' read -r expected target p; do
  mkdir -p "$backup/original/$(dirname "$p")"
  cp -p "$live/$p" "$backup/original/$p"
  [ "$(sha256sum "$backup/original/$p" | cut -d ' ' -f1)" = "$expected" ]
  t=$(mktemp "$(dirname "$live/$p")/.softkom-batch.XXXXXX")
  paths+=("$p"); temps+=("$t")
  cp "$p" "$t"
  chmod --reference="$live/$p" "$t"
  [ "$(sha256sum "$t" | cut -d ' ' -f1)" = "$target" ]
done < "$manifest"
bash scripts/production-release-check.sh "$manifest"
for i in "${!paths[@]}"; do
  p="${paths[i]}"
  [ "$(sha256sum "$live/$p" | cut -d ' ' -f1)" = "$(sha256sum "$backup/original/$p" | cut -d ' ' -f1)" ]
  applied+=("$p")
  mv -f "${temps[i]}" "$live/$p"
done
while IFS=$'\t' read -r expected target p; do
  [ "$(sha256sum "$live/$p" | cut -d ' ' -f1)" = "$target" ]
done < "$manifest"
for url in https://softkomsolutions.com/ https://softkomsolutions.com/assessment/; do
  /usr/bin/curl -fsSL --max-time 45 -o /dev/null "$url"
done
echo "Batch release passed HTTP smoke checks."
