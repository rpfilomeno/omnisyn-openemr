#!/usr/bin/env bash
# Live checks for plan omnisyn-demo-login-picker criteria 14 to 19 and 21 (curl only; 20 is a Selenium checklist).
# The orchestrator brings the stack up with the matching environment first, then runs one phase:
#
#   BASE=https://localhost:8443 ./demo-login-picker-live.sh <phase> [password]
#
# phases:
#   off        flag unset (OMNISYN_SEED_DEMO=1): no picker (14)          [also use for 16 and 21: picker flag set, seed unset / module inactive]
#   username   OMNISYN_DEMO_LOGIN_PICKER=1: picker, no password (15); [password] is the distinctive OMNISYN_DEMO_PASSWORD
#   prefill    OMNISYN_DEMO_LOGIN_PICKER=prefill: password once in the container attribute, warning text (17); [password] required
#   login      end to end sign in with the picker usernames, admin, and a wrong password (18); [password] is the effective demo password
#   noleak     no alice_real in the page (19); create the user by hand first
#
# Selenium (20) and the stop-the-database check of (19) are manual: see the plan.
set -u
BASE=${BASE:-https://localhost:8443}
SITE=${SITE:-default}
PHASE=${1:-}
PASSWORD=${2:-}
FAILS=0
JAR=$(mktemp)
trap 'rm -f "$JAR"' EXIT

fail() { echo "FAIL: $*"; FAILS=$((FAILS + 1)); }
pass() { echo "ok:   $*"; }

page() { curl -sk -c "$JAR" -b "$JAR" -w '\n%{http_code}' "$BASE/interface/login/login.php?site=$SITE"; }

fetch_page() {
    local out
    out=$(page)
    CODE=${out##*$'\n'}
    BODY=${out%$'\n'*}
    [ "$CODE" = 200 ] && pass "login page returns 200" || fail "login page returned $CODE"
}

count() { printf '%s' "$BODY" | grep -o -- "$1" | wc -l | tr -d ' '; }

expect_absent() {
    [ "$(count 'omnisyn-demo-login')" = 0 ] && pass "no picker container or script" || fail "picker markup present"
}

option_once() {
    local n
    n=$(count "<option value=\"$1\"")
    [ "$n" = 1 ] && pass "option $1 exactly once" || fail "option $1 occurs $n times"
}

case "$PHASE" in
off)
    fetch_page
    expect_absent
    ;;
username|prefill)
    [ -n "$PASSWORD" ] || { echo "the $PHASE phase needs the distinctive password as argument 2"; exit 2; }
    fetch_page
    [ "$(count 'id="omnisyn-demo-login"')" = 1 ] && pass "one picker container" || fail "container count is not 1"
    for u in demo_clerk demo_doctor demo_billing; do option_once "$u"; done
    [ "$(count '<option value="admin"')" = 0 ] && pass "admin is not an option" || fail "admin is listed"
    SELECT=$(printf '%s' "$BODY" | tr '\n' ' ' | grep -o '<select[^>]*id="omnisyn-demo-login-select"[^>]*>')
    case "$SELECT" in *'name='*) fail "the select has a name: $SELECT" ;; *) pass "the select has no name" ;; esac
    SCRIPT=$(printf '%s' "$BODY" | grep -o 'src="[^"]*omnisyn-demo-login.js[^"]*"' | head -1 | sed 's/^src="//; s/"$//')
    if [ -n "$SCRIPT" ]; then
        HEADERS=$(curl -sk -D - -o /dev/null "$BASE${SCRIPT#"$BASE"}" -H 'Cookie:')
        printf '%s' "$HEADERS" | head -1 | grep -q ' 200' && pass "script returns 200" || fail "script status: $(printf '%s' "$HEADERS" | head -1)"
        printf '%s' "$HEADERS" | grep -qi '^content-type:.*javascript' && pass "script is JavaScript" || fail "script content type"
        printf '%s' "$HEADERS" | grep -qi '^set-cookie:' && fail "script response sets a cookie" || pass "script sets no cookie"
    else
        fail "script URL not found in the page"
    fi
    if [ "$PHASE" = username ]; then
        [ "$(printf '%s' "$BODY" | grep -cF -- "$PASSWORD")" = 0 ] && pass "password absent from the page" || fail "password found in the page"
        printf '%s' "$BODY" | grep -q 'data-password' && fail "data-password present in username mode" || pass "no data-password attribute"
    else
        n=$(printf '%s' "$BODY" | grep -oF -- "$PASSWORD" | wc -l | tr -d ' ')
        [ "$n" = 1 ] && pass "password occurs exactly once" || fail "password occurs $n times"
        printf '%s' "$BODY" | tr '\n' ' ' | grep -q "<div id=\"omnisyn-demo-login\"[^>]*data-password=\"$PASSWORD\"" && pass "password sits in the container attribute" || fail "password is not in the container attribute"
        printf '%s' "$BODY" | grep -qi 'publishes the demo password' && pass "warning banner present" || fail "warning banner missing"
    fi
    ;;
noleak)
    fetch_page
    [ "$(count 'alice_real')" = 0 ] && pass "alice_real never appears" || fail "alice_real appears"
    printf '%s' "$BODY" | grep -q 'OmniSyn.Modules\|Fatal error\|Stack trace' && fail "module class name or error text in the page" || pass "no module class name or error text"
    ;;
login)
    [ -n "$PASSWORD" ] || { echo "the login phase needs the effective demo password as argument 2"; exit 2; }
    attempt() { # user password expect(ok|refused)
        local jar out code
        jar=$(mktemp)
        curl -sk -c "$jar" -b "$jar" "$BASE/interface/login/login.php?site=$SITE" -o /dev/null
        # No -L: a successful sign in is a 302 to the tabs main page; a failure is a 200 (JS redirect to login_screen.php?error=1).
        out=$(curl -sk -o /dev/null -c "$jar" -b "$jar" -w '%{http_code} %{redirect_url}' \
            --data-urlencode "new_login_session_management=1" --data-urlencode "languageChoice=1" \
            --data-urlencode "authUser=$1" --data-urlencode "clearPass=$2" \
            "$BASE/interface/main/main_screen.php?auth=login&site=$SITE")
        code=${out%% *}
        location=${out#* }
        rm -f "$jar"
        if [ "$code" = 302 ] && printf '%s' "$location" | grep -q '/interface/main/tabs/main.php'; then got=ok; else got=refused; fi
        [ "$got" = "$3" ] && pass "$1 is $3 (HTTP $code $location)" || fail "$1 expected $3, got $got (HTTP $code $location)"
    }
    fetch_page
    FORM=$(printf '%s' "$BODY" | tr '\n' ' ' | grep -o '<form[^>]*id="login_form".*</form>')
    printf '%s' "$FORM" | grep -q 'omnisyn-demo-login-select' && pass "the select sits inside the form" || echo "note: select is outside the form until the browser moves it (script)"
    printf '%s' "$FORM" | grep -o '<select[^>]*id="omnisyn-demo-login-select"[^>]*>' | grep -q 'name=' && fail "the picker select has a name" || pass "the picker select is nameless"
    for u in demo_clerk demo_doctor demo_billing; do attempt "$u" "$PASSWORD" ok; done
    attempt admin pass ok
    attempt demo_clerk "definitely-wrong-$$" refused
    ;;
*)
    echo "usage: BASE=https://host:port $0 off|username|prefill|noleak|login [password]"
    exit 2
    ;;
esac

[ "$FAILS" = 0 ] && echo "ALL OK" || echo "$FAILS FAILED"
exit "$FAILS"
