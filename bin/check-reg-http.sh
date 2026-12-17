#!/bin/sh
# Read-only release smoke test. No credentials, no cookie reuse, no OAuth completion.
set -eu
base=https://streops.ru
mode=${1:-open}
case "$mode" in open|closed) ;; *) echo 'Usage: check-reg-http.sh [open|closed]' >&2; exit 2;; esac
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
failed=0
probe() {
 label=$1; url=$2; expected=$3; needle=${4:-}; redirect=${5:-}
 if ! status=$(curl --proto '=http,https' --connect-timeout 8 --max-time 20 -sS -D "$tmp/headers" -o "$tmp/body" -w '%{http_code}' "$url"); then
  echo "FAIL $label — connection"; failed=1; return
 fi
 case " $expected " in *" $status "*) ;; *) echo "FAIL $label — HTTP $status (expected $expected)"; failed=1; return;; esac
 if [ -n "$needle" ] && ! grep -Fq "$needle" "$tmp/body"; then
  echo "FAIL $label — expected content missing"; failed=1; return
 fi
 if [ -n "$redirect" ] && ! awk 'tolower($1)=="location:" {print $2}' "$tmp/headers" | tr -d '\r' | grep -Fq "$redirect"; then
  echo "FAIL $label — redirect missing"; failed=1; return
 fi
 echo "OK $label — HTTP $status"
}
probe 'HTTPS landing' "$base/" '200' 'Твой стрим'
probe 'HTTP upgrade' 'http://streops.ru/' '301 302 307 308' '' 'https://streops.ru/'
if [ "$mode" = open ]; then
 probe 'Login' "$base/login" '200' 'Twitch'
 probe 'Guest panel' "$base/panel" '302 303' '' '/login'
 probe 'Guest live API' "$base/api/live" '401 403'
else
 probe 'Closed cabinet' "$base/panel" '302 303 503'
 probe 'Closed API' "$base/api/live" '503'
fi
probe 'Public stylesheet' "$base/assets/site.v5.css" '200'
# Do not retrieve any protected file contents.
for path in '/.env' '/app/bootstrap.php' '/db/001.sql'; do
 status=$(curl --proto '=https' --connect-timeout 8 --max-time 20 -sS -I -o /dev/null -w '%{http_code}' "$base$path") || status=000
 case "$status" in 403|404) echo "OK protected $path — HTTP $status";; *) echo "FAIL protected $path — HTTP $status"; failed=1;; esac
done
exit "$failed"
