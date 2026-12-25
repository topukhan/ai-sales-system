#!/usr/bin/env bash
# Staging smoke: no secrets, read-only GETs. Usage: smoke.sh [base-url]
set -u
BASE="${1:-https://test-sales.topukhan.pro.bd}"
fail=0
check() { # path expected_status
  code=$(curl -s -o /dev/null -w "%{http_code}" "$BASE$1")
  if [ "$code" = "$2" ]; then echo "OK   $1 -> $code"; else echo "FAIL $1 -> $code (want $2)"; fail=1; fi
}
header() { # path header-name
  if curl -sI "$BASE$1" | grep -qi "^$2:"; then echo "OK   $1 has $2"; else echo "FAIL $1 missing $2"; fail=1; fi
}
check /up 200
check /login 200
check /register 200
check /widget.js 200
check / 302
header /login "x-content-type-options"
header /login "x-frame-options"
header /login "referrer-policy"
# Unknown widget must not leak: 403/404, never 200/500
code=$(curl -s -o /dev/null -w "%{http_code}" "$BASE/api/widget/nonexistent-public-id")
case "$code" in 403|404) echo "OK   unknown widget -> $code";; *) echo "FAIL unknown widget -> $code"; fail=1;; esac
exit $fail
