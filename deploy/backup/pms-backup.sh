#!/bin/sh
# Backup and restore of everything PMS cannot rebuild: the database (SQLite, or PostgreSQL until
# it leaves in T10.9), writable/uploads and the configuration. Media files are never read or written. Procedure: docs/DEPLOYMENT.md, "Backups".
#
#   pms-backup.sh backup
#   pms-backup.sh verify <backup directory>
#   pms-backup.sh restore <backup directory> --yes [--replace]
#
# Environment:
#   PMS_BACKUP_PATH         existing directory that receives backups (backup only)
#   PMS_BACKUP_KEEP         backups to keep, default 14; 0 keeps all
#   PMS_BACKUP_EXTRA_FILES  more configuration files to include, colon separated absolute paths
#   PMS_APP_ROOT            application directory, default two levels above this script
#   PMS_DB_DRIVER           sqlite or postgres; default: from database.default.DBDriver in .env
#   PMS_SQLITE_PATH         the SQLite file; default: database.default.database in .env (a bare
#                           name lives in writable/)
#   PMS_PHP_BIN             PHP used to read and copy a SQLite file, default php
#   PMS_PG_BIN              directory of pg_dump, pg_restore and psql, if not on PATH
#   PGHOST, PGPORT, PGDATABASE, PGUSER, PGPASSWORD
#                           database connection; unset ones are read from .env
#
# A backup holds password hashes and every secret in .env. Output never contains their values.

set -eu
umask 077

# Not restored: sign-ins and playback grants that ended after a backup must not come back.
TRANSIENT_TABLES="ci_sessions playback_sessions"
FILES="database.dump uploads.tar.gz config.tar.gz manifest.txt"
SQLITE_FILES="database.sqlite uploads.tar.gz config.tar.gz manifest.txt"

WORK=''
PARTIAL=''

cleanup() {
    [ -z "$WORK" ] || rm -rf -- "$WORK"
    [ -z "$PARTIAL" ] || rm -rf -- "$PARTIAL"
}
trap cleanup EXIT
trap 'exit 130' INT HUP TERM

say() { printf '%s\n' "$*"; }
die() { printf 'pms-backup: %s\n' "$*" >&2; exit 1; }

usage() {
    die 'usage: pms-backup.sh backup | verify <directory> | restore <directory> --yes [--replace]'
}

pg() {
    tool=$1
    shift
    "${PMS_PG_BIN:+$PMS_PG_BIN/}$tool" "$@"
}

# Value of one key in .env, without running the file.
env_file_value() {
    [ -f "$APP_ROOT/.env" ] || return 0
    KEY=$1 awk '
        BEGIN { key = ENVIRON["KEY"]; quote = sprintf("%c", 39) }
        {
            line = $0
            sub(/\r$/, "", line)
            sub(/^[ \t]+/, "", line)
            sub(/^export[ \t]+/, "", line)
            at = index(line, "=")
            if (at == 0) next
            name = substr(line, 1, at - 1)
            sub(/[ \t]+$/, "", name)
            if (name != key) next
            value = substr(line, at + 1)
            sub(/^[ \t]+/, "", value)
            first = substr(value, 1, 1)
            if (first == "\"" || first == quote) {
                out = ""
                for (i = 2; i <= length(value); i++) {
                    c = substr(value, i, 1)
                    if (c == "\\" && i < length(value)) {
                        n = substr(value, i + 1, 1)
                        if (n == first || n == "\\") { out = out n; i++; continue }
                    }
                    if (c == first) break
                    out = out c
                }
                value = out
            } else {
                sub(/[ \t]+#.*$/, "", value)
                sub(/[ \t]+$/, "", value)
            }
            found = value
        }
        END { printf "%s", found }
    ' "$APP_ROOT/.env"
}

# set_pg VARIABLE .env-key
set_pg() {
    eval "current=\${$1:-}"
    [ -z "$current" ] || { export "$1"; return 0; }
    current=$(env_file_value "$2")
    [ -z "$current" ] || { eval "$1=\$current"; export "$1"; }
}

connect_settings() {
    set_pg PGHOST database.default.hostname
    set_pg PGPORT database.default.port
    set_pg PGDATABASE database.default.database
    set_pg PGUSER database.default.username
    set_pg PGPASSWORD database.default.password
    [ -n "${PGDATABASE:-}" ] || die 'no database name: set database.default.database in .env or PGDATABASE'
}

# sqlite or postgres.
db_kind() {
    case "${PMS_DB_DRIVER:-}" in
        sqlite | postgres) printf '%s' "$PMS_DB_DRIVER"; return 0 ;;
        '') ;;
        *) die 'PMS_DB_DRIVER must be sqlite or postgres' ;;
    esac
    driver=${database_default_DBDriver:-$(env_file_value database.default.DBDriver)}
    case "$driver" in
        *[Ss]qlite*) printf sqlite ;;
        *) printf postgres ;;
    esac
}

# Absolute path of the SQLite file. A bare name lives in writable/, as in the driver.
sqlite_path() {
    path=${PMS_SQLITE_PATH:-${database_default_database:-$(env_file_value database.default.database)}}
    [ -n "$path" ] || die 'no SQLite file: set database.default.database in .env or PMS_SQLITE_PATH'
    case "$path" in
        /*) ;;
        */*) path="$APP_ROOT/$path" ;;
        *) path="$APP_ROOT/writable/$path" ;;
    esac
    case "$path" in
        *"'"*) die 'the SQLite path must not contain a single quote' ;;
    esac
    printf '%s' "$path"
}

# sqlite_run <file> <sql> [ro|probe]: runs one statement, prints the first column of each row.
# `probe` fails at once when another process is writing, `ro` never writes.
sqlite_run() {
    "${PMS_PHP_BIN:-php}" -r '
        $mode = $argv[3] ?? "";
        $db = new SQLite3($argv[1], $mode === "ro" ? SQLITE3_OPEN_READONLY : SQLITE3_OPEN_READWRITE);
        $db->enableExceptions(true);
        $db->busyTimeout($mode === "probe" ? 0 : 20000);
        $result = $db->query($argv[2]);
        // A statement without columns has run already; reading it would run it again.
        while ($result->numColumns() > 0 && ($row = $result->fetchArray(SQLITE3_NUM))) {
            echo $row[0], "\n";
        }
    ' "$@"
}

# A SQLite file that opens, is intact and keeps its foreign keys.
sqlite_intact() {
    [ "$(sqlite_run "$1" 'PRAGMA integrity_check' ro 2>/dev/null)" = ok ] || return 1
    [ -z "$(sqlite_run "$1" 'PRAGMA foreign_key_check' ro 2>/dev/null)" ]
}

query() { pg psql -X -q -A -t -v ON_ERROR_STOP=1 -c "$1"; }

# One media root path per line, from the environment and from .env together.
media_roots() {
    printf '%s,%s' "${pms_mediaRoots:-}" "$(env_file_value pms.mediaRoots)" \
        | tr ',' '\n' \
        | sed -n 's/^[[:space:]]*[^:]*:[[:space:]]*\(\/.*[^[:space:]]\)[[:space:]]*$/\1/p' \
        | sort -u
}

# True when path $1 is $2 or lies below it. Both must be canonical.
is_inside() {
    [ "$2" != / ] || return 0
    case "$1/" in
        "$2"/*) return 0 ;;
    esac
    return 1
}

# "device<TAB>path inside that filesystem": the same directory gives the same answer through
# symlinks and bind mounts, including the separate mounts of a container.
filesystem_location() {
    [ -r /proc/self/mountinfo ] || return 0
    TARGET=$1 awk '
        function unescape(s) {
            gsub(/\\040/, " ", s); gsub(/\\011/, "\t", s); gsub(/\\134/, "\\", s)
            return s
        }
        BEGIN { target = ENVIRON["TARGET"]; best = -1 }
        {
            point = unescape($5)
            prefix = point == "/" ? "/" : point "/"
            if (target != point && index(target, prefix) != 1) next
            if (length(point) < best) next
            best = length(point)
            device = $3
            root = unescape($4)
            rest = point == "/" ? target : substr(target, length(point) + 1)
            location = root == "/" ? rest : root (rest == "/" ? "" : rest)
            if (location == "") location = "/"
        }
        # Lower case: Windows folders mounted into Docker ignore case. Errs towards refusing.
        END { if (best >= 0) printf "%s\t%s", device, tolower(location) }
    ' /proc/self/mountinfo
}

mounts_below() {
    [ -r /proc/self/mountinfo ] || return 0
    ROOT=$1 awk '
        BEGIN { prefix = ENVIRON["ROOT"] "/" }
        {
            point = $5
            gsub(/\\040/, " ", point)
            if (index(point, prefix) == 1) print point
        }
    ' /proc/self/mountinfo
}

# refuse_inside <canonical path to write to> <protected directory> <description>
refuse_inside() {
    protected=$(readlink -m -- "$2")
    ! is_inside "$1" "$protected" || die "refusing to write inside $3: $1"

    location=$(filesystem_location "$1")
    [ -n "$location" ] || return 0
    candidates=$(printf '%s\n' "$protected"; mounts_below "$protected")
    while IFS= read -r candidate; do
        [ -n "$candidate" ] || continue
        other=$(filesystem_location "$candidate")
        [ -n "$other" ] || continue
        [ "${location%%	*}" = "${other%%	*}" ] || continue
        ! is_inside "${location#*	}" "${other#*	}" \
            || die "refusing to write inside $3 (same folder through another mount): $1"
    done <<EOF
$candidates
EOF
}

refuse_media() {
    roots=$(media_roots)
    [ -n "$roots" ] || die 'pms.mediaRoots is not set, so the media folders cannot be protected'
    while IFS= read -r root; do
        refuse_inside "$1" "$root" "the media root $root"
    done <<EOF
$roots
EOF
}

backup() {
    [ -n "${PMS_BACKUP_PATH:-}" ] || die 'set PMS_BACKUP_PATH to the directory that receives backups'
    case "$PMS_BACKUP_PATH" in
        /*) ;;
        *) die 'PMS_BACKUP_PATH must be an absolute path' ;;
    esac
    # Never created here: a mistyped path or unmounted backup disk must fail.
    [ -d "$PMS_BACKUP_PATH" ] || die "backup directory does not exist: $PMS_BACKUP_PATH"
    destination=$(readlink -f -- "$PMS_BACKUP_PATH")
    refuse_media "$destination"
    refuse_inside "$destination" "$APP_ROOT" 'the application directory'

    keep=${PMS_BACKUP_KEEP:-14}
    case "$keep" in
        '' | *[!0-9]*) die 'PMS_BACKUP_KEEP must be a number' ;;
    esac

    [ -f "$APP_ROOT/.env" ] || die "no .env in $APP_ROOT: the configuration cannot be backed up"
    [ -d "$APP_ROOT/writable/uploads" ] || die "no writable/uploads in $APP_ROOT"
    [ -z "$(find "$APP_ROOT/writable/uploads/" -type l)" ] \
        || die 'writable/uploads contains symbolic links; PMS creates none, remove them first'
    kind=$(db_kind)
    if [ "$kind" = sqlite ]; then
        database=$(sqlite_path)
        [ -f "$database" ] || die "SQLite file not found: $database"
        files=$SQLITE_FILES
    else
        connect_settings
        files=$FILES
    fi

    name="pms-$(date -u +%Y%m%dT%H%M%SZ)"
    final="$destination/$name"
    [ ! -e "$final" ] || die "backup already exists: $final"
    PARTIAL="$final.partial"
    mkdir -- "$PARTIAL" || die "cannot create $PARTIAL"

    if [ "$kind" = sqlite ]; then
        case "$PARTIAL" in
            *"'"*) die 'the backup path must not contain a single quote' ;;
        esac
        # A consistent snapshot while the application writes (a read transaction of the WAL).
        sqlite_run "$database" "VACUUM INTO '$PARTIAL/database.sqlite'" || die 'copying the SQLite file failed'
        for table in $TRANSIENT_TABLES; do
            [ "$(sqlite_run "$PARTIAL/database.sqlite" "SELECT count(*) FROM sqlite_master WHERE type = 'table' AND name = '$table'")" = 0 ] \
                || sqlite_run "$PARTIAL/database.sqlite" "DELETE FROM $table" || die "emptying $table failed"
        done
        # One self-contained file; the application switches WAL on when it opens it.
        sqlite_run "$PARTIAL/database.sqlite" 'PRAGMA journal_mode = DELETE' > /dev/null || die 'finishing the copy failed'
        sqlite_run "$PARTIAL/database.sqlite" 'VACUUM' || die 'finishing the copy failed'
    else
        set --
        for table in $TRANSIENT_TABLES; do
            set -- "$@" "--exclude-table-data=public.$table"
        done
        pg pg_dump --format=custom --no-password "$@" --file="$PARTIAL/database.dump" \
            || die 'pg_dump failed'
    fi

    tar -C "$APP_ROOT/writable" -czf "$PARTIAL/uploads.tar.gz" uploads || die 'archiving writable/uploads failed'

    WORK=$(mktemp -d "$PARTIAL/config.XXXXXX")
    cp -- "$APP_ROOT/.env" "$WORK/.env"
    [ ! -f "$APP_ROOT/compose.override.yaml" ] || cp -- "$APP_ROOT/compose.override.yaml" "$WORK/"
    extra=${PMS_BACKUP_EXTRA_FILES:-}
    while [ -n "$extra" ]; do
        file=${extra%%:*}
        case "$extra" in
            *:*) extra=${extra#*:} ;;
            *) extra='' ;;
        esac
        [ -n "$file" ] || continue
        case "$file" in
            /*) ;;
            *) die "extra file must be an absolute path: $file" ;;
        esac
        [ -f "$file" ] || die "extra file not found: $file"
        mkdir -p -- "$WORK/extra$(dirname -- "$file")"
        cp -- "$file" "$WORK/extra$file"
    done
    tar -C "$WORK" -czf "$PARTIAL/config.tar.gz" . || die 'archiving the configuration failed'
    rm -rf -- "$WORK"
    WORK=''

    if [ "$kind" = sqlite ]; then
        migrations=$(sqlite_run "$PARTIAL/database.sqlite" "SELECT namespace || ' ' || version FROM migrations ORDER BY version, namespace" ro) \
            || die 'cannot read the migration list'
        server=$(sqlite_run "$PARTIAL/database.sqlite" 'SELECT sqlite_version()' ro) || die 'cannot read the SQLite version'
        engine="sqlite=$server"
        database=$(basename -- "$database")
    else
        migrations=$(query 'SELECT namespace || chr(32) || version FROM migrations ORDER BY version, namespace') \
            || die 'cannot read the migration list'
        server=$(query 'SHOW server_version') || die 'cannot read the server version'
        engine="postgresql=$server"
        database=$PGDATABASE
    fi
    {
        say 'format=1'
        say "created=$(date -u +%Y-%m-%dT%H:%M:%SZ)"
        say "database=$database"
        say "$engine"
        say "without_data=$TRANSIENT_TABLES"
        [ -z "$migrations" ] || printf '%s\n' "$migrations" | sed 's/^/migration=/'
    } > "$PARTIAL/manifest.txt"

    # shellcheck disable=SC2086
    (cd "$PARTIAL" && sha256sum $files > SHA256SUMS) || die 'checksums failed'
    check "$PARTIAL"
    sync
    mv -- "$PARTIAL" "$final"
    PARTIAL=''
    say "backup written: $final"

    [ "$keep" -gt 0 ] || return 0
    prune "$destination" "$keep"
}

# Removes only complete backups made by this script, oldest first.
prune() {
    total=0
    for old in "$1"/pms-????????T??????Z; do
        [ -d "$old" ] && [ ! -L "$old" ] && [ -f "$old/manifest.txt" ] && total=$((total + 1))
    done
    for old in "$1"/pms-????????T??????Z; do
        [ "$total" -gt "$2" ] || break
        [ -d "$old" ] && [ ! -L "$old" ] && [ -f "$old/manifest.txt" ] || continue
        rm -rf -- "$old"
        total=$((total - 1))
        say "removed old backup: $old"
    done
}

check() {
    files=$FILES
    [ ! -f "$1/database.sqlite" ] || files=$SQLITE_FILES
    for file in $files SHA256SUMS; do
        [ -f "$1/$file" ] || die "incomplete backup, $file is missing: $1"
    done
    grep -qx 'format=1' "$1/manifest.txt" || die 'unknown backup format'
    listed=$(awk '{ print $2 }' "$1/SHA256SUMS" | tr '\n' ' ')
    [ "$listed" = "$files " ] || die 'SHA256SUMS does not list the expected files'
    (cd "$1" && sha256sum --check --status SHA256SUMS) || die "checksum mismatch, the backup is damaged: $1"
    if [ -f "$1/database.sqlite" ]; then
        sqlite_intact "$1/database.sqlite" || die 'the SQLite copy is damaged'
    else
        pg pg_restore --list "$1/database.dump" > /dev/null || die 'the database dump is not readable'
    fi
    tar -tzf "$1/config.tar.gz" > /dev/null || die 'the configuration archive is not readable'
    entries=$(tar -tvzf "$1/uploads.tar.gz") || die 'the uploads archive is not readable'
    ! printf '%s\n' "$entries" | grep -qv '^[-d]' || die 'the uploads archive holds links or special files'
    names=$(tar -tzf "$1/uploads.tar.gz")
    ! printf '%s\n' "$names" | grep -Eqv '^uploads/' || die 'the uploads archive holds unexpected paths'
    ! printf '%s\n' "$names" | grep -Eq '(^|/)\.\.(/|$)' || die 'the uploads archive holds unsafe paths'
}

drop_statements() {
    cat <<'SQL'
-- Removes the application's objects, not extensions or what belongs to them.
SET client_min_messages = warning;
DO $pms$
DECLARE
    kind record;
    item record;
BEGIN
    FOR kind IN SELECT * FROM (VALUES ('v', 'VIEW'), ('m', 'MATERIALIZED VIEW'), ('f', 'FOREIGN TABLE'),
                                      ('p', 'TABLE'), ('r', 'TABLE'), ('S', 'SEQUENCE')) AS k (code, word) LOOP
        FOR item IN SELECT format('public.%I', c.relname) AS name FROM pg_class c
            WHERE c.relnamespace = 'public'::regnamespace AND c.relkind = kind.code
              AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.classid = 'pg_class'::regclass
                              AND d.objid = c.oid AND d.deptype = 'e') LOOP
            EXECUTE format('DROP %s IF EXISTS %s CASCADE', kind.word, item.name);
        END LOOP;
    END LOOP;
    FOR item IN SELECT p.oid::regprocedure::text AS name FROM pg_proc p
        WHERE p.pronamespace = 'public'::regnamespace
          AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.classid = 'pg_proc'::regclass
                          AND d.objid = p.oid AND d.deptype = 'e') LOOP
        EXECUTE 'DROP ROUTINE ' || item.name || ' CASCADE';
    END LOOP;
    FOR item IN SELECT format('public.%I', t.typname) AS name FROM pg_type t
        WHERE t.typnamespace = 'public'::regnamespace AND t.typtype IN ('d', 'e')
          AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.classid = 'pg_type'::regclass
                          AND d.objid = t.oid AND d.deptype = 'e') LOOP
        EXECUTE 'DROP TYPE IF EXISTS ' || item.name || ' CASCADE';
    END LOOP;
END
$pms$;
SQL
}

restore() {
    source=$1
    shift
    confirmed=no
    replace=no
    for option in "$@"; do
        case "$option" in
            --yes) confirmed=yes ;;
            --replace) replace=yes ;;
            *) usage ;;
        esac
    done

    [ -d "$source" ] || die "no such backup: $source"
    source=$(readlink -f -- "$source")
    check "$source"
    [ "$confirmed" = yes ] || die 'restore overwrites the database and writable/uploads; repeat with --yes'

    writable="$APP_ROOT/writable"
    [ -d "$writable" ] || die "no writable directory in $APP_ROOT"
    refuse_media "$(readlink -f -- "$writable")"
    [ ! -L "$writable/uploads" ] || die 'writable/uploads is a symbolic link'

    if [ -f "$source/database.sqlite" ]; then
        restore_sqlite
    else
        restore_postgres
    fi

    if [ -e "$writable/uploads" ]; then
        previous="$writable/uploads.before-restore-$(date -u +%Y%m%dT%H%M%SZ)"
        [ ! -e "$previous" ] || die "already exists: $previous"
        mv -- "$writable/uploads" "$previous"
        say "previous uploads kept in: $previous (delete when no longer needed)"
    fi
    mv -- "$WORK/uploads" "$writable/uploads"
    say 'uploads restored'
    say 'configuration not touched: it is in config.tar.gz if needed'
    say 'next: php spark migrate --all, then start the services; everyone signs in again'
}

# SQLite: the copy replaces the file in one rename; the old file and its log stay beside it.
restore_sqlite() {
    target=$(sqlite_path)
    folder=$(dirname -- "$target")
    [ -d "$folder" ] || die "no such folder: $folder"
    refuse_media "$(readlink -f -- "$folder")"
    [ ! -L "$target" ] || die "the SQLite file is a symbolic link: $target"

    existing=no
    if [ -s "$target" ]; then
        existing=yes
        [ "$replace" = yes ] || die "the database $target is not empty; add --replace to discard its contents"
        # A running application holds the file open; a writer in the middle of a transaction shows here.
        sqlite_run "$target" 'BEGIN IMMEDIATE' probe > /dev/null 2>&1 || die 'the database is in use; stop PHP-FPM, workers and the streamer'
    fi

    # A log without its file would be applied to the copy.
    [ "$existing" = yes ] || { [ ! -e "$target-wal" ] && [ ! -e "$target-shm" ]; } \
        || die "$target is missing but its log files remain; move them away first"

    # Everything that can fail without touching current data happens first.
    WORK=$(mktemp -d "$writable/.restore.XXXXXX")
    tar -C "$WORK" -xzpf "$source/uploads.tar.gz" || die 'cannot unpack the uploads'
    staged="$target.restoring"
    cp -- "$source/database.sqlite" "$staged" || die 'cannot copy the database'
    sqlite_intact "$staged" || { rm -f -- "$staged"; die 'the copy of the database is damaged'; }

    if [ "$existing" = yes ]; then
        stamp=$(date -u +%Y%m%dT%H%M%SZ)
        for suffix in '' -wal -shm; do
            [ ! -e "$target$suffix" ] || [ ! -e "$target.before-restore-$stamp$suffix" ]                 || die "already exists: $target.before-restore-$stamp$suffix"
        done
        # The new file must not meet the log of the old one.
        for suffix in '' -wal -shm; do
            [ ! -e "$target$suffix" ] || mv -- "$target$suffix" "$target.before-restore-$stamp$suffix"
        done
        say "previous database kept in: $target.before-restore-$stamp (delete when no longer needed)"
        chown --reference="$target.before-restore-$stamp" -- "$staged" 2>/dev/null || true
        chmod --reference="$target.before-restore-$stamp" -- "$staged" 2>/dev/null || true
    else
        chown --reference="$folder" -- "$staged" 2>/dev/null || true
        chmod 660 -- "$staged" 2>/dev/null || true
    fi
    mv -- "$staged" "$target"
    say "database restored: $target"
    say "make sure the web and worker account can write $target and its folder"
}

restore_postgres() {
    connect_settings

    others=$(query "SELECT count(*) FROM pg_stat_activity WHERE datname = current_database()
        AND pid <> pg_backend_pid() AND backend_type = 'client backend'") || die 'cannot reach the database'
    [ "$others" = 0 ] || die "the database has $others other connection(s); stop PHP-FPM, workers and the streamer"
    objects=$(query "SELECT count(*) FROM pg_class c WHERE c.relnamespace = 'public'::regnamespace
        AND c.relkind IN ('r', 'p', 'v', 'm', 'S', 'f') AND NOT EXISTS (SELECT 1 FROM pg_depend d
        WHERE d.classid = 'pg_class'::regclass AND d.objid = c.oid AND d.deptype = 'e')") \
        || die 'cannot inspect the database'
    [ "$objects" = 0 ] || [ "$replace" = yes ] \
        || die "the database $PGDATABASE is not empty; add --replace to discard its contents"

    # Everything that can fail without touching current data happens first.
    WORK=$(mktemp -d "$writable/.restore.XXXXXX")
    tar -C "$WORK" -xzpf "$source/uploads.tar.gz" || die 'cannot unpack the uploads'
    if [ "$replace" = yes ]; then drop_statements; fi > "$WORK/drop.sql"
    pg pg_restore --no-owner --no-privileges --no-comments --file="$WORK/restore.sql" "$source/database.dump" \
        || die 'cannot convert the database dump'

    # One transaction: on any error the previous contents stay.
    pg psql -X -q --no-password -v ON_ERROR_STOP=1 -v VERBOSITY=terse -v SHOW_CONTEXT=never \
        --single-transaction -f "$WORK/drop.sql" -f "$WORK/restore.sql" > /dev/null \
        || die 'database restore failed and was rolled back; nothing changed'
    say "database restored: $PGDATABASE"
}

APP_ROOT=${PMS_APP_ROOT:-$(dirname -- "$(readlink -f -- "$0")")/../..}
APP_ROOT=$(readlink -f -- "$APP_ROOT") || die 'application directory not found'

[ "$#" -ge 1 ] || usage
command=$1
shift
case "$command" in
    backup)
        [ "$#" -eq 0 ] || usage
        backup
        ;;
    verify)
        [ "$#" -eq 1 ] || usage
        [ -d "$1" ] || die "no such backup: $1"
        check "$(readlink -f -- "$1")"
        say "backup is complete and readable: $1"
        ;;
    restore)
        [ "$#" -ge 1 ] || usage
        restore "$@"
        ;;
    *) usage ;;
esac
