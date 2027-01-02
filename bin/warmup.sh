#!/usr/bin/env bash
# =============================================================================
#  HAM Service Network (Satellite) - cache warmup / refresh
#
#  Run this from the BaoTa panel (计划任务 -> 添加任务 -> Shell 脚本), not from a
#  hand written crontab: the panel keeps the wrapper, the log and the lock file
#  together, and it survives panel upgrades. Task command:
#
#    bash /www/wwwroot/satellite.api.authskin.xyz/bin/warmup.sh --quiet
#
#  Always call it as `bash <path>` rather than `./warmup.sh`. The executable bit
#  is not tracked reliably across deploys (`install -m 0644` and some archive
#  extractions drop it), and a cron job that loses it fails with a bare
#  "Permission denied" that the panel wrapper still reports as ★ Successful.
#    -> this script re-applies its own +x on startup, so the failure self-repairs.
#    -> git records the mode: `git update-index --chmod=+x bin/warmup.sh`.
#
#  Cadence: hourly, at 12 minutes past the hour. `refresh` respects every
#  source's TTL, so most runs fetch nothing; the upstream request rate is still
#  6h for CelesTrak, 3h for SatNOGS and 12h for AMSAT. The hourly check exists
#  because a fixed 6h cron and a 6h TTL drift: the run at 06:12 was six minutes
#  before the 00:18 fetch expired, skipped it, and the data stayed stale until
#  12:12 (measured 2026-12-13). `reload` is the explicit force, never run by cron.
#
#  Upstream rules this schedule is built around (2026-12-11):
#    CelesTrak   weather/amateur   every 6h is well inside its "excessive
#                                   downloads" threshold; a 403 self-heals after
#                                   2 quiet hours, and retrying during the block
#                                   restarts the clock.
#    SpaceTrack  gp class          AT MOST ONE query per hour, combined into a
#                                   single request, at 5-25 or 35-55 minutes past
#                                   the hour, results stored locally. Enforced by
#                                   SatApi\Data\SpacetrackGp -- not by this script,
#                                   so a web-triggered fallback obeys it too.
#    SatNOGS DB  api               two documents per 6h run (satellites +
#                                   transmitters) and one TLE document; cached 6h.
#    AMSAT       dailytile.txt     12h TTL: it is a daily file, twice a day is the
#                                   most this schedule can ask for.
#
#  PHP_BIN points at the version the site actually runs (8.4). The previous value
#  was 8.2 from before the rewrite-config fix; running cron on a different
#  interpreter than the site is how version drift starts.
#
#  Environment overrides (all optional, all honoured -- the old version assigned
#  its defaults unconditionally, so the DEPLOY.md overrides were dead letters):
#    SITE_ROOT PHP_BIN TARGETS LOG_DIR LOG_FILE LOCK_FILE MAX_LOG_BYTES
#    LOG_GENERATIONS WARMUP_TIMEOUT  seconds before PHP is killed (default 900)
#    WARMUP_NICE                     CPU niceness while the site serves (default 10)
#    WARMUP_HEARTBEAT                "still running" log interval (default 60, 0 = off)
# =============================================================================
SITE_ROOT="${SITE_ROOT:-/www/wwwroot/satellite.api.authskin.xyz}"
PHP_BIN="${PHP_BIN:-/www/server/php/84/bin/php}"
TARGETS="${TARGETS:-tle,satellites,transmitters,amsat-api}"
LOG_DIR="${LOG_DIR:-$SITE_ROOT/logs}"
LOG_FILE="${LOG_FILE:-$LOG_DIR/warmup.log}"
LOCK_FILE="${LOCK_FILE:-$SITE_ROOT/data/warmup.lock}"
MAX_LOG_BYTES="${MAX_LOG_BYTES:-5242880}"
LOG_GENERATIONS="${LOG_GENERATIONS:-3}"
WARMUP_TIMEOUT="${WARMUP_TIMEOUT:-900}"
WARMUP_NICE="${WARMUP_NICE:-10}"
WARMUP_HEARTBEAT="${WARMUP_HEARTBEAT:-60}"

# Targets understood by `index.php refresh`. Anything else is a silent no-op in
# Cli::refresh() -- it logs "Unknown target ..., skipping" and still exits 0 --
# so a typo looked like a healthy warmup that warmed nothing. Validate here.
ALLOWED_TARGETS="tle all weather amateur amsat satnogs satellites transmitters amsat-api health"

QUIET=0
DRY_RUN=0
RUN_PRUNE=1
for arg in "$@"; do
    case "$arg" in
        --quiet)      QUIET=1 ;;
        --dry-run)    DRY_RUN=1 ;;
        --no-prune)   RUN_PRUNE=0 ;;
        --target=*)   TARGETS="${arg#--target=}" ;;
        --timeout=*)  WARMUP_TIMEOUT="${arg#--timeout=}" ;;
        --help|-h)
            cat <<'USAGE'
usage: warmup.sh [--quiet] [--dry-run] [--no-prune] [--target=a,b] [--timeout=SECONDS]

  --quiet        only write to the log file, not to stdout (use this from cron)
  --dry-run      print what would run, touch nothing upstream
  --no-prune     skip the rate-limit / rotated-log housekeeping at the end
  --target=...   comma separated: tle all weather amateur amsat satnogs
                 satellites transmitters amsat-api health
  --timeout=N    kill the PHP child after N seconds (default 900)

Environment: SITE_ROOT PHP_BIN TARGETS LOG_DIR LOG_FILE LOCK_FILE
             MAX_LOG_BYTES LOG_GENERATIONS WARMUP_TIMEOUT WARMUP_NICE
             WARMUP_HEARTBEAT
USAGE
            exit 0
            ;;
        *)
            echo "unknown option: $arg (try --help)" >&2
            exit 2
            ;;
    esac
done

set -u -o pipefail

# --- self repair ------------------------------------------------------------
# Cron invokes the script directly, so a missing +x is fatal before line 1 runs.
# When we *are* running (`bash warmup.sh`), this restores the bit for next time.
if [ -f "$0" ] && [ ! -x "$0" ]; then
    chmod 0755 "$0" 2>/dev/null || true
fi

mkdir -p "$LOG_DIR" "$SITE_ROOT/data" 2>/dev/null || true
touch "$LOG_FILE" 2>/dev/null || {
    echo "FATAL: cannot write log file $LOG_FILE" >&2
    exit 3
}

log() {
    local line
    line="[$(date '+%Y-%m-%d %H:%M:%S%z')] $*"
    echo "$line" >> "$LOG_FILE"
    if [ "$QUIET" -eq 0 ]; then
        echo "$line"
    fi
}

# The panel's PHP prints `Module "mbstring" is already loaded in Unknown on line
# 0` on every run (duplicate extension= directive). Not actionable, and it buries
# the real output, so drop just that line.
noise_filter() {
    grep -v 'Module "mbstring" is already loaded' || true
}

rotate_log() {
    [ -f "$LOG_FILE" ] || return 0
    local size
    size=$(wc -c < "$LOG_FILE" 2>/dev/null || echo 0)
    [ "$size" -gt "$MAX_LOG_BYTES" ] || return 0
    # Keep the `*.log.N` naming: `index.php prune` reaps those after 30 days.
    local i=$((LOG_GENERATIONS - 1))
    while [ "$i" -ge 1 ]; do
        [ -f "$LOG_FILE.$i" ] && mv -f "$LOG_FILE.$i" "$LOG_FILE.$((i + 1))"
        i=$((i - 1))
    done
    mv -f "$LOG_FILE" "$LOG_FILE.1"
    : > "$LOG_FILE"
}

# --- validate targets -------------------------------------------------------
bad=""
for t in ${TARGETS//,/ }; do
    case " $ALLOWED_TARGETS " in
        *" $t "*) ;;
        *) bad="$bad $t" ;;
    esac
done
if [ -n "$bad" ]; then
    log "FATAL: unknown target(s):$bad (allowed: $ALLOWED_TARGETS)"
    exit 2
fi

# --- resolve php ------------------------------------------------------------
if [ ! -x "$PHP_BIN" ]; then
    if command -v php >/dev/null 2>&1; then
        log "WARN: $PHP_BIN missing, falling back to $(command -v php)"
        PHP_BIN=$(command -v php)
    else
        log "FATAL: php binary not found at $PHP_BIN (set PHP_BIN=...)"
        exit 127
    fi
fi

# --- serialise --------------------------------------------------------------
exec 9>"$LOCK_FILE"
if ! flock -n 9; then
    log "another warmup is already running (lock $LOCK_FILE), skipping"
    exit 0
fi

rotate_log
log "warmup start (targets=$TARGETS, php=$PHP_BIN, timeout=${WARMUP_TIMEOUT}s)"
log "policy: hourly check at :12, refresh respects TTL (Cele 6h / SatNOGS 3h / AMSAT 12h) | SpaceTrack GP <=1/h in :05-:25/:35-:55"

if [ "$DRY_RUN" -eq 1 ]; then
    log "dry run: would execute: cd $SITE_ROOT && nice -n $WARMUP_NICE timeout $WARMUP_TIMEOUT $PHP_BIN index.php refresh --target=$TARGETS"
    exit 0
fi

# --- refresh ----------------------------------------------------------------
# cd: `index.php` resolves most paths from __DIR__, but the CLI inherited whatever
# cwd cron happened to have. Pinning it removes that variable.
# nice: this saturates CelesTrak/SpaceTrack I/O for ~20-70s; the web front end
# must not queue behind it on a 2 vCPU box.
cd "$SITE_ROOT" || {
    log "FATAL: cannot cd to $SITE_ROOT"
    exit 4
}

START_MS=$(date +%s%3N)
LOG_START_LINE=$(($(wc -l < "$LOG_FILE" 2>/dev/null || echo 0) + 1))

# Stream, do not buffer. The previous version captured the whole run in
# `$(...)`: when CelesTrak stopped answering (measured 2026-12-05: the TCP
# connect never completes from this host, `curl -m 20` gets 000) the run sat
# silent for 238 s and then died with an empty log, so nobody could tell which
# feed stalled. Line by line, the log shows work as it lands.
consume() {
    noise_filter | while IFS= read -r line; do
        [ -n "$line" ] && log "$line"
    done
}

nice -n "$WARMUP_NICE" timeout -k 30 "$WARMUP_TIMEOUT" \
    "$PHP_BIN" index.php refresh --target="$TARGETS" </dev/null > >(consume) 2>&1 &
PHP_PID=$!

# Heartbeat. `Cli::refresh()` prints one line per feed only after every CelesTrak
# feed has been attempted, so a stalled connect looks exactly like a working run
# from the outside -- measured 2026-12-05: tle/amateur took 152245 ms while the
# other three feeds answered in 328-2623 ms. A still-running line every minute is
# the cheapest way to tell "slow" from "dead" without touching the PHP side.
WAITED=0
while kill -0 "$PHP_PID" 2>/dev/null; do
    sleep 1   # 1s granularity: DURATION must not absorb the poll interval
    WAITED=$((WAITED + 1))
    if [ "$WARMUP_HEARTBEAT" -gt 0 ] && [ $((WAITED % WARMUP_HEARTBEAT)) -eq 0 ] \
       && kill -0 "$PHP_PID" 2>/dev/null; then
        log "still running after ${WAITED}s (pid $PHP_PID, hard timeout ${WARMUP_TIMEOUT}s)"
    fi
done
wait "$PHP_PID"
STATUS=$?
sleep 0.3   # let the consumer drain before the summary line

END_MS=$(date +%s%3N)
DURATION=$((END_MS - START_MS))

# Counted from the lines this run appended: `consume` runs in a subshell, so a
# counter incremented there would not survive.
FAILED_FEEDS=$(tail -n +"$LOG_START_LINE" "$LOG_FILE" 2>/dev/null | grep -c ' FAIL ' || true)

# 124/137 are timeout(1)'s own codes; say so, because a bare "exit 124" in the
# panel log reads like a PHP failure.
case "$STATUS" in
    0)   log "warmup ok in ${DURATION}ms (failed feeds: ${FAILED_FEEDS:-0})" ;;
    124) log "warmup TIMEOUT after ${WARMUP_TIMEOUT}s, PHP killed (waited ${DURATION}ms)" ;;
    137) log "warmup KILLED, SIGKILL after the timeout grace (waited ${DURATION}ms)" ;;
    *)   log "warmup FAILED (exit $STATUS) in ${DURATION}ms" ;;
esac

# --- housekeeping -----------------------------------------------------------
# Only after a clean run: a timed-out refresh has not finished writing, and
# deleting rate-limit buckets while upstream is throttling us is exactly wrong.
if [ "$RUN_PRUNE" -eq 1 ] && [ "$STATUS" -eq 0 ]; then
    PRUNE_OUT=$("$PHP_BIN" index.php prune 2>&1 </dev/null | noise_filter)
    if [ -n "$PRUNE_OUT" ]; then
        log "prune: $PRUNE_OUT"
    fi
fi

# Heartbeat for the status board. It is written on failure too: a failed run is
# exactly what turns FRESH into STALE before the TTL lapses. The board treats a
# missing heartbeat as "unknown" (first deploy), not as broken.
HB_DIR="$SITE_ROOT/data/state"
HB_OK=0
if [ "$STATUS" -eq 0 ]; then HB_OK=1; fi
mkdir -p "$HB_DIR" 2>/dev/null || true
if printf '{\"finished_at\":%s,\"ok\":%s,\"code\":%s}\n' "$(date +%s)" "$HB_OK" "$STATUS" \
    > "$HB_DIR/warmup.json.tmp" 2>/dev/null; then
    mv -f "$HB_DIR/warmup.json.tmp" "$HB_DIR/warmup.json" 2>/dev/null || true
    chmod 0664 "$HB_DIR/warmup.json" 2>/dev/null || true
    if [ "$(id -u)" -eq 0 ]; then
        chown www:www "$HB_DIR/warmup.json" 2>/dev/null || true
    fi
fi

exit "$STATUS"
