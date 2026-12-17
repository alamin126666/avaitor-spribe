#!/data/data/com.termux/files/usr/bin/bash
#
# AVAAITOR — local development stack launcher
#
# Starts, in order:
#   1. MariaDB            (127.0.0.1:3306)
#   2. RoundEngine daemon (cron/engine.php --daemon)
#   3. SFS2X gateway      (ws/sfs_server.php  -> :9933)
#   4. STOMP gateway      (ws/server.php      -> :8090)
#   5. REST API           (php -S            -> :8099)
#
# Each service is started with setsid + nohup so it survives the parent
# shell exiting. PIDs are written to storage/run/*.pid and logs to
# storage/logs/*.log.
#
# Usage:
#   bash scripts/start_local.sh          # start everything
#   bash scripts/start_local.sh stop     # stop everything
#   bash scripts/start_local.sh status   # show status
#
set -uo pipefail

BACKEND_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
RUN_DIR="$BACKEND_DIR/storage/run"
LOG_DIR="$BACKEND_DIR/storage/logs"
MYSQL_DIR="/data/data/com.termux/files/usr"
MYSQL_SOCK="$MYSQL_DIR/var/run/mysqld.sock"

mkdir -p "$RUN_DIR" "$LOG_DIR"

# ---------------------------------------------------------------- helpers ---
c_green() { printf '\033[32m%s\033[0m\n' "$*"; }
c_red()   { printf '\033[31m%s\033[0m\n' "$*"; }
c_dim()   { printf '\033[2m%s\033[0m\n' "$*"; }

pid_alive() {
    local pidfile="$1"
    [ -f "$pidfile" ] || return 1
    local pid
    pid="$(cat "$pidfile" 2>/dev/null)"
    [ -n "$pid" ] || return 1
    kill -0 "$pid" 2>/dev/null
}

port_open() {
    local port="$1"
    (exec 3<>"/dev/tcp/127.0.0.1/$port") 2>/dev/null && { exec 3<&- 3>&-; return 0; }
    return 1
}

wait_for_port() {
    local port="$1" name="$2" tries="${3:-40}"
    local i
    for ((i = 1; i <= tries; i++)); do
        if port_open "$port"; then
            c_green "  OK   $name listening on :$port"
            return 0
        fi
        sleep 0.5
    done
    c_red "  FAIL $name did not open :$port"
    return 1
}

start_bg() {
    # start_bg <name> <pidfile> <logfile> <workdir> <command...>
    local name="$1" pidfile="$2" logfile="$3" workdir="$4"
    shift 4

    if pid_alive "$pidfile"; then
        c_dim "  SKIP $name already running (pid $(cat "$pidfile"))"
        return 0
    fi

    ( cd "$workdir" && setsid nohup "$@" >>"$logfile" 2>&1 & echo $! >"$pidfile" )
    sleep 0.4
    if pid_alive "$pidfile"; then
        c_green "  OK   $name started (pid $(cat "$pidfile"))"
        return 0
    fi
    c_red "  FAIL $name exited immediately — see $logfile"
    return 1
}

# ------------------------------------------------------------------ stop ----
do_stop() {
    echo "=== stopping AVAAITOR services ==="
    local name pidfile pid
    for name in rest sfs stomp engine; do
        pidfile="$RUN_DIR/$name.pid"
        if pid_alive "$pidfile"; then
            pid="$(cat "$pidfile")"
            kill -TERM "$pid" 2>/dev/null
            sleep 0.6
            kill -0 "$pid" 2>/dev/null && kill -9 "$pid" 2>/dev/null
            c_green "  STOP $name (pid $pid)"
        else
            c_dim "  SKIP $name not running"
        fi
        rm -f "$pidfile"
    done

    # MariaDB is shared with other Termux work — only stop if we started it.
    pidfile="$RUN_DIR/mariadb.pid"
    if pid_alive "$pidfile"; then
        pid="$(cat "$pidfile")"
        kill -TERM "$pid" 2>/dev/null
        sleep 2
        kill -0 "$pid" 2>/dev/null && kill -9 "$pid" 2>/dev/null
        c_green "  STOP mariadb (pid $pid)"
        rm -f "$pidfile"
    else
        c_dim "  SKIP mariadb not started by this script"
    fi
    echo "=== stopped ==="
}

# ---------------------------------------------------------------- status ----
do_status() {
    echo "=== AVAAITOR service status ==="
    local name pidfile
    for name in mariadb engine sfs stomp rest; do
        pidfile="$RUN_DIR/$name.pid"
        if pid_alive "$pidfile"; then
            c_green "  UP   $name (pid $(cat "$pidfile"))"
        else
            c_red   "  DOWN $name"
        fi
    done
    echo
    echo "=== listening ports ==="
    local p
    for p in 3306 9933 8090 8099; do
        if port_open "$p"; then c_green "  OPEN :$p"; else c_red "  SHUT :$p"; fi
    done
}

# ----------------------------------------------------------------- start ----
do_start() {
    echo "=== 1/5 MariaDB ==="
    if port_open 3306; then
        c_dim "  SKIP MariaDB already listening on :3306"
    else
        start_bg mariadb "$RUN_DIR/mariadb.pid" "$LOG_DIR/mariadb.log" "$MYSQL_DIR" \
            mariadbd --datadir="$MYSQL_DIR/var/lib/mysql" \
                     --socket="$MYSQL_SOCK" \
                     --port=3306 --bind-address=127.0.0.1
        wait_for_port 3306 "MariaDB" 60 || return 1
    fi

    echo "=== 2/5 RoundEngine daemon ==="
    start_bg engine "$RUN_DIR/engine.pid" "$LOG_DIR/engine.log" "$BACKEND_DIR" \
        php cron/engine.php --daemon

    echo "=== 3/5 SFS2X gateway ==="
    start_bg sfs "$RUN_DIR/sfs.pid" "$LOG_DIR/sfs.log" "$BACKEND_DIR" \
        php ws/sfs_server.php
    wait_for_port 9933 "SFS2X" 20 || true

    echo "=== 4/5 STOMP gateway ==="
    start_bg stomp "$RUN_DIR/stomp.pid" "$LOG_DIR/stomp.log" "$BACKEND_DIR" \
        php ws/server.php
    wait_for_port 8090 "STOMP" 20 || true

    echo "=== 5/5 REST API ==="
    start_bg rest "$RUN_DIR/rest.pid" "$LOG_DIR/rest.log" "$BACKEND_DIR" \
        php -S 127.0.0.1:8099 -t public public/index.php
    wait_for_port 8099 "REST" 20 || true

    echo
    do_status
}

# ------------------------------------------------------------------ main ----
case "${1:-start}" in
    start)  do_start  ;;
    stop)   do_stop   ;;
    restart) do_stop; sleep 1; do_start ;;
    status) do_status ;;
    *)
        echo "usage: $0 {start|stop|restart|status}" >&2
        exit 2
        ;;
esac
