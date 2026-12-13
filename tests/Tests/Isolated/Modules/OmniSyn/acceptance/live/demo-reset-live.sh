#!/usr/bin/env bash
# Live checks for plan omnisyn-reset-demo-button criteria 25 to 28 and 30 (curl only; 29 is a Selenium checklist).
# The orchestrator brings the stack up first, then runs one phase:
#
#   BASE=https://localhost:8443 DBCMD='docker compose exec -T mysql mysql -uroot -proot openemr -N -B -e' \
#     ./demo-reset-live.sh <phase> [effective-demo-password]
#
# DBCMD is a command prefix that takes one SQL string as its last argument and prints raw rows (no header).
# LOGCMD (optional) is a command that prints the container logs, for the no-secret check in the reset phase.
#
# phases:
#   on        stack with OMNISYN_SEED_DEMO=1: admin sees the reset form on settings.php (25)
#   off       stack without the flag: no form, no "Reset demo", POST with token and confirm gives 404 (25)
#   refusals  demo_clerk POST 403; admin GET 405; admin POST without or with a wrong token 403; confirm=wrong 422;
#             a lower case or padded confirm 422; the database checksums are unchanged after every one (26, 27)
#   prepare   makes the dirty state of criterion 28 by SQL (DOB, demo_doctor inactive, clerk password, real patient)
#   reset     admin POST with token and confirm=RESET DEMO: 200, counts only, then the state checks of 28
#   double    two simultaneous valid POSTs: one 200 and one 409 (29, curl part)
#   asdemo    DEMO_ADMIN_PASSWORD env: demo_doctor was granted the admin group by hand; POST gives 409 and nothing changes (30)
#
# A sign in succeeds only on HTTP 302 to /interface/main/tabs/main.php, never on a text match.
set -u
BASE=${BASE:-https://localhost:8443}
SITE=${SITE:-default}
PHASE=${1:-}
PASSWORD=${2:-}
DBCMD=${DBCMD:-}
LOGCMD=${LOGCMD:-}
ADMIN_USER=${ADMIN_USER:-admin}
ADMIN_PASSWORD=${ADMIN_PASSWORD:-pass}
MODULE="$BASE/interface/modules/custom_modules/oe-module-omnisyn/public"
FAILS=0
TMPDIR_LIVE=$(mktemp -d)
trap 'rm -rf "$TMPDIR_LIVE"' EXIT

fail() { echo "FAIL: $*"; FAILS=$((FAILS + 1)); }
pass() { echo "ok:   $*"; }

sql() {
    [ -n "$DBCMD" ] || { echo "DBCMD is required for this phase"; exit 2; }
    # shellcheck disable=SC2086
    $DBCMD "$1"
}

# login <jar> <user> <password>: prints the HTTP code and redirect target; returns 0 only for a 302 to main.php.
login() {
    local jar=$1 out code location
    curl -sk -c "$jar" -b "$jar" "$BASE/interface/login/login.php?site=$SITE" -o /dev/null
    out=$(curl -sk -o /dev/null -c "$jar" -b "$jar" -w '%{http_code} %{redirect_url}' \
        --data-urlencode "new_login_session_management=1" --data-urlencode "languageChoice=1" \
        --data-urlencode "authUser=$2" --data-urlencode "clearPass=$3" \
        "$BASE/interface/main/main_screen.php?auth=login&site=$SITE")
    code=${out%% *}
    location=${out#* }
    LOGIN_RESULT="HTTP $code $location"
    [ "$code" = 302 ] && printf '%s' "$location" | grep -q '/interface/main/tabs/main.php'
}

login_ok() { # label jar user password
    if login "$2" "$3" "$4"; then pass "$1 signs in ($LOGIN_RESULT)"; else fail "$1 did not sign in ($LOGIN_RESULT)"; fi
}

login_refused() {
    if login "$2" "$3" "$4"; then fail "$1 signed in but must not ($LOGIN_RESULT)"; else pass "$1 is refused ($LOGIN_RESULT)"; fi
}

status_of() { curl -sk -o /dev/null -w '%{http_code}' "$@"; }

expect_status() { # label expected actual
    [ "$3" = "$2" ] && pass "$1 returns $2" || fail "$1 returned $3, expected $2"
}

# token <jar>: the csrf_token_form of the reset form on the settings page, empty when there is no reset form.
token() {
    curl -sk -b "$1" -c "$1" "$MODULE/settings.php" | tr '\n' ' ' \
        | grep -o '<form[^>]*action="[^"]*reset_demo.php"[^>]*>.*' | sed 's/<\/form>.*//' \
        | grep -o 'name="csrf_token_form"[^>]*' | head -1 | sed 's/.*value="\([^"]*\)".*/\1/'
}

# any_token <jar>: the csrf token of the settings form itself (same session token, present with or without the reset form).
any_token() {
    curl -sk -b "$1" -c "$1" "$MODULE/settings.php" | tr '\n' ' ' | grep -o 'name="csrf_token_form"[^>]*' | head -1 | sed 's/.*value="\([^"]*\)".*/\1/'
}

post_reset() { # jar outfile [curl args...]  prints the status
    local jar=$1 out=$2
    shift 2
    curl -sk -o "$out" -b "$jar" -c "$jar" -w '%{http_code}' -X POST "$@" "$MODULE/reset_demo.php"
}

checksum() { # a stable fingerprint of everything a reset could change
    {
        sql "SELECT pid, pubpid, fname, lname, DOB FROM patient_data ORDER BY pid"
        sql "SELECT id, username, active, info FROM users ORDER BY id"
        sql "SELECT username, password, last_update_password FROM users_secure ORDER BY username"
        sql "SELECT id, username, \`groups\` FROM \`groups\` ORDER BY id"
        sql "SELECT COUNT(*) FROM form_encounter"
        sql "SELECT COUNT(*) FROM billing"
        sql "SELECT setting_key, setting_value FROM omnisyn_settings ORDER BY setting_key"
    } | md5sum | cut -d' ' -f1
}

count_syn() { sql "SELECT COUNT(*) FROM patient_data WHERE pubpid LIKE 'SYN-P%'"; }

case "$PHASE" in
on)
    JAR=$TMPDIR_LIVE/admin
    login_ok admin "$JAR" "$ADMIN_USER" "$ADMIN_PASSWORD"
    BODY=$(curl -sk -b "$JAR" -c "$JAR" -w '\n%{http_code}' "$MODULE/settings.php")
    expect_status "settings.php as admin" 200 "${BODY##*$'\n'}"
    FORM=$(printf '%s' "$BODY" | tr '\n' ' ' | grep -o '<form[^>]*action="[^"]*reset_demo.php"[^>]*>.*' | sed 's/<\/form>.*//')
    [ -n "$FORM" ] && pass "reset form present" || fail "no reset form on the page"
    printf '%s' "$FORM" | grep -q 'method="post"' && pass "form posts" || fail "form is not a post form"
    printf '%s' "$FORM" | grep -q 'name="csrf_token_form"' && pass "hidden csrf_token_form" || fail "no csrf_token_form"
    printf '%s' "$FORM" | grep -q 'name="confirm"' && pass "confirm field" || fail "no confirm field"
    [ -n "$(token "$JAR")" ] && pass "csrf token is not empty" || fail "csrf token is empty"
    ;;
off)
    JAR=$TMPDIR_LIVE/admin
    login_ok admin "$JAR" "$ADMIN_USER" "$ADMIN_PASSWORD"
    BODY=$(curl -sk -b "$JAR" -c "$JAR" "$MODULE/settings.php")
    printf '%s' "$BODY" | grep -q 'reset_demo.php' && fail "reset form markup present with the flag off" || pass "no reset form markup"
    printf '%s' "$BODY" | grep -qi 'Reset demo' && fail "the words Reset demo are present with the flag off" || pass "no Reset demo text"
    TOKEN=$(any_token "$JAR")
    [ -n "$TOKEN" ] || fail "no csrf token to use for the POST"
    BEFORE=$([ -n "$DBCMD" ] && checksum || echo n/a)
    CODE=$(post_reset "$JAR" /dev/null --data-urlencode "csrf_token_form=$TOKEN" --data-urlencode "confirm=RESET DEMO")
    expect_status "POST reset_demo.php with a valid token and confirm, flag off" 404 "$CODE"
    [ -z "$DBCMD" ] || { [ "$(checksum)" = "$BEFORE" ] && pass "database unchanged" || fail "database changed"; }
    ;;
refusals)
    ADMIN=$TMPDIR_LIVE/admin
    CLERK=$TMPDIR_LIVE/clerk
    login_ok admin "$ADMIN" "$ADMIN_USER" "$ADMIN_PASSWORD"
    login_ok demo_clerk "$CLERK" demo_clerk "${PASSWORD:-demo}"
    BEFORE=$(checksum)
    TOKEN=$(token "$ADMIN")
    [ -n "$TOKEN" ] || fail "no csrf token on the settings page (is the flag on?)"
    CTOKEN=$(any_token "$CLERK")
    expect_status "demo_clerk POST with a token and confirm" 403 "$(post_reset "$CLERK" /dev/null --data-urlencode "csrf_token_form=${CTOKEN:-x}" --data-urlencode "confirm=RESET DEMO")"
    expect_status "admin GET reset_demo.php" 405 "$(status_of -b "$ADMIN" "$MODULE/reset_demo.php")"
    HDR=$(curl -sk -D - -o /dev/null -b "$ADMIN" "$MODULE/reset_demo.php" | tr -d '\r' | grep -i '^allow:')
    printf '%s' "$HDR" | grep -qi 'POST' && pass "Allow header names POST" || fail "no Allow: POST header ($HDR)"
    expect_status "admin POST without a token" 403 "$(post_reset "$ADMIN" /dev/null --data-urlencode "confirm=RESET DEMO")"
    expect_status "admin POST with an empty token" 403 "$(post_reset "$ADMIN" /dev/null --data-urlencode "csrf_token_form=" --data-urlencode "confirm=RESET DEMO")"
    expect_status "admin POST with a wrong token" 403 "$(post_reset "$ADMIN" /dev/null --data-urlencode "csrf_token_form=not-the-token" --data-urlencode "confirm=RESET DEMO")"
    expect_status "admin POST with confirm=wrong" 422 "$(post_reset "$ADMIN" /dev/null --data-urlencode "csrf_token_form=$TOKEN" --data-urlencode "confirm=wrong")"
    expect_status "admin POST with a lower case confirm" 422 "$(post_reset "$ADMIN" /dev/null --data-urlencode "csrf_token_form=$TOKEN" --data-urlencode "confirm=reset demo")"
    expect_status "admin POST with a padded confirm" 422 "$(post_reset "$ADMIN" /dev/null --data-urlencode "csrf_token_form=$TOKEN" --data-urlencode "confirm= RESET DEMO")"
    expect_status "admin POST with no confirm" 422 "$(post_reset "$ADMIN" /dev/null --data-urlencode "csrf_token_form=$TOKEN")"
    [ "$(checksum)" = "$BEFORE" ] && pass "patient_data, users, users_secure, groups, settings unchanged" || fail "the database changed during refusals"
    ;;
prepare)
    sql "UPDATE patient_data SET DOB='1950-01-01' WHERE pubpid='SYN-P01'"
    sql "UPDATE users SET active=0 WHERE username='demo_doctor'"
    sql "UPDATE users_secure SET password='\$2y\$10\$aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa' WHERE username='demo_clerk'"
    sql "INSERT INTO patient_data (pid, pubpid, fname, lname, DOB, sex, uuid, date) SELECT COALESCE(MAX(pid),0)+1, 'REAL-LIVE-1', 'Real', 'Person', '1980-02-02', 'Male', UNHEX(REPLACE(UUID(),'-','')), NOW() FROM patient_data"
    echo "prepared: edited DOB, demo_doctor inactive, demo_clerk bad hash, real patient Real Person."
    echo "Now add an encounter with a billing line for SYN-P01 in the UI (or SQL), then run the reset phase."
    ;;
reset)
    ADMIN=$TMPDIR_LIVE/admin
    login_ok admin "$ADMIN" "$ADMIN_USER" "$ADMIN_PASSWORD"
    EFFECTIVE=${PASSWORD:-demo}
    CATALOGUE=$(sql "SELECT COUNT(*) FROM patient_data WHERE pubpid LIKE 'SYN-P%'")
    REAL_BEFORE=$(sql "SELECT CONCAT_WS('|',pid,pubpid,fname,lname,DOB,sex) FROM patient_data WHERE pubpid='REAL-LIVE-1'")
    [ -n "$REAL_BEFORE" ] || fail "run the prepare phase first: no REAL-LIVE-1 patient"
    TOKEN=$(token "$ADMIN")
    [ -n "$TOKEN" ] || fail "no csrf token on the settings page"
    OUT=$TMPDIR_LIVE/result.html
    CODE=$(post_reset "$ADMIN" "$OUT" --data-urlencode "csrf_token_form=$TOKEN" --data-urlencode "confirm=RESET DEMO")
    expect_status "reset POST" 200 "$CODE"
    # The report is counts only.
    grep -Eq '[0-9]+' "$OUT" && pass "the report holds numbers" || fail "no numbers in the report"
    # The default password is an ordinary word that the page text uses, so it is only searched for when it is an override.
    SECRETS=('Synthetic' 'SYN-P' 'Real Person' 'REAL-LIVE-1' '$2y$')
    [ "$EFFECTIVE" = demo ] || SECRETS+=("$EFFECTIVE")
    for secret in "${SECRETS[@]}"; do
        grep -qF -- "$secret" "$OUT" && fail "the report page contains '$secret'" || pass "the report page does not contain '$secret'"
    done
    grep -qiE 'exception|stack trace|SQLSTATE|/var/www' "$OUT" && fail "the report page leaks an error detail" || pass "no error detail in the report"
    # State afterwards.
    [ "$(sql "SELECT COUNT(*) FROM patient_data WHERE pubpid LIKE 'SYN-P%'")" = "$CATALOGUE" ] && [ "$CATALOGUE" -gt 0 ] && pass "the catalogue set of SYN- patients exists ($CATALOGUE)" || fail "SYN- patient count is not $CATALOGUE"
    [ "$(sql "SELECT COUNT(*) FROM form_encounter fe JOIN patient_data p ON p.pid=fe.pid WHERE p.pubpid LIKE 'SYN-P%'")" = 0 ] && pass "no encounter on a SYN- patient" || fail "an encounter survived"
    [ "$(sql "SELECT COUNT(*) FROM billing b JOIN patient_data p ON p.pid=b.pid WHERE p.pubpid LIKE 'SYN-P%'")" = 0 ] && pass "no billing line on a SYN- patient" || fail "a billing line survived"
    DOB=$(sql "SELECT DOB FROM patient_data WHERE pubpid='SYN-P01'")
    [ "$DOB" != "1950-01-01" ] && pass "edited DOB is gone ($DOB)" || fail "edited DOB is still there"
    [ "$(sql "SELECT CONCAT_WS('|',pid,pubpid,fname,lname,DOB,sex) FROM patient_data WHERE pubpid='REAL-LIVE-1'")" = "$REAL_BEFORE" ] && pass "Real Person is intact" || fail "Real Person changed"
    [ "$(sql "SELECT active FROM users WHERE username='demo_doctor'")" = 1 ] && pass "demo_doctor is active again" || fail "demo_doctor is not active"
    for u in demo_clerk demo_doctor demo_billing; do
        login_ok "$u" "$TMPDIR_LIVE/$u" "$u" "$EFFECTIVE"
        login_refused "$u with a wrong password" "$TMPDIR_LIVE/$u-bad" "$u" "wrong"
    done
    # Secrets and audit.
    [ "$(sql "SELECT COUNT(*) FROM log WHERE event='demo-reset'")" -ge 1 ] && pass "a demo-reset audit event exists" || fail "no demo-reset audit event"
    [ "$(sql "SELECT COUNT(*) FROM log l LEFT JOIN log_comment_encrypt c ON c.log_id=l.id WHERE l.event='demo-reset' AND (l.comments LIKE '%\$2y\$%' OR l.comments LIKE '%$EFFECTIVE%')")" = 0 ] && pass "the audit comment holds no hash or password" || fail "audit comment holds a secret"
    [ "$(sql "SELECT COUNT(*) FROM log WHERE comments LIKE '%\$2y\$%'")" = 0 ] && pass "no hash anywhere in the log table" || fail "a hash is in the log table"
    if [ "$EFFECTIVE" != demo ]; then
        [ "$(sql "SELECT COUNT(*) FROM log WHERE comments LIKE '%$EFFECTIVE%'")" = 0 ] && pass "the override password is not in the log table" || fail "the override password is in the log table"
    fi
    if [ -n "$LOGCMD" ]; then
        LOGS=$($LOGCMD 2>&1)
        printf '%s' "$LOGS" | grep -qF '$2y$' && fail "container logs contain a password hash" || pass "container logs contain no password hash"
        [ "$EFFECTIVE" = demo ] || { printf '%s' "$LOGS" | grep -qF -- "$EFFECTIVE" && fail "container logs contain the override password" || pass "container logs do not contain the override password"; }
    else
        echo "note: LOGCMD not set, container log check skipped"
    fi
    ;;
double)
    ADMIN=$TMPDIR_LIVE/admin
    login_ok admin "$ADMIN" "$ADMIN_USER" "$ADMIN_PASSWORD"
    TOKEN=$(token "$ADMIN")
    [ -n "$TOKEN" ] || fail "no csrf token"
    cp "$ADMIN" "$TMPDIR_LIVE/admin2"
    post_reset "$ADMIN" /dev/null --data-urlencode "csrf_token_form=$TOKEN" --data-urlencode "confirm=RESET DEMO" >"$TMPDIR_LIVE/c1" &
    P1=$!
    post_reset "$TMPDIR_LIVE/admin2" /dev/null --data-urlencode "csrf_token_form=$TOKEN" --data-urlencode "confirm=RESET DEMO" >"$TMPDIR_LIVE/c2" &
    P2=$!
    wait "$P1" "$P2"
    C1=$(cat "$TMPDIR_LIVE/c1"); C2=$(cat "$TMPDIR_LIVE/c2")
    echo "codes: $C1 $C2"
    case "$C1 $C2" in
        "200 409"|"409 200") pass "exactly one success and one 409" ;;
        *) fail "expected one 200 and one 409 (a very fast first run may finish before the second starts: repeat), got $C1 $C2" ;;
    esac
    [ -z "$DBCMD" ] || { [ "$(count_syn)" = "$(sql "SELECT COUNT(DISTINCT pubpid) FROM patient_data WHERE pubpid LIKE 'SYN-P%'")" ] && pass "no duplicate SYN- patients" || fail "duplicate SYN- patients"; }
    ;;
asdemo)
    DEMO=$TMPDIR_LIVE/demo
    DEMO_ADMIN_PASSWORD=${DEMO_ADMIN_PASSWORD:-${PASSWORD:-demo}}
    login_ok demo_doctor "$DEMO" demo_doctor "$DEMO_ADMIN_PASSWORD"
    BEFORE=$(checksum)
    TOKEN=$(token "$DEMO")
    [ -n "$TOKEN" ] || fail "demo_doctor (as admin) sees no reset form"
    expect_status "reset as a demo catalogue user" 409 "$(post_reset "$DEMO" /dev/null --data-urlencode "csrf_token_form=${TOKEN:-x}" --data-urlencode "confirm=RESET DEMO")"
    [ "$(checksum)" = "$BEFORE" ] && pass "nothing changed" || fail "the database changed"
    ;;
*)
    echo "usage: BASE=... DBCMD=... $0 on|off|refusals|prepare|reset|double|asdemo [password]"
    exit 2
    ;;
esac

[ "$FAILS" = 0 ] && echo "ALL OK" || echo "$FAILS FAILED"
exit "$FAILS"
