#!/bin/sh
# Backup and restore of everything PMS cannot rebuild: the database, writable/uploads and the
# configuration. Media files are never read or written. Procedure: docs/DEPLOYMENT.md, "Backups".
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
    connect_settings

    name="pms-$(date -u +%Y%m%dT%H%M%SZ)"
    final="$destination/$name"
    [ ! -e "$final" ] || die "backup already exists: $final"
    PARTIAL="$final.partial"
    mkdir -- "$PARTIAL" || die "cannot create $PARTIAL"

    set --
    for table in $TRANSIENT_TABLES; do
        set -- "$@" "--exclude-table-data=public.$table"
    done
    pg pg_dump --format=custom --no-password "$@" --file="$PARTIAL/database.dump" \
        || die 'pg_dump failed'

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

    migrations=$(query 'SELECT namespace || chr(32) || version FROM migrations ORDER BY version, namespace') \
        || die 'cannot read the migration list'
    server=$(query 'SHOW server_version') || die 'cannot read the server version'
    {
        say 'format=1'
        say "created=$(date -u +%Y-%m-%dT%H:%M:%SZ)"
        say "database=$PGDATABASE"
        say "postgresql=$server"
        say "without_data=$TRANSIENT_TABLES"
        [ -z "$migrations" ] || printf '%s\n' "$migrations" | sed 's/^/migration=/'
    } > "$PARTIAL/manifest.txt"

    # shellcheck disable=SC2086
    (cd "$PARTIAL" && sha256sum $FILES > SHA256SUMS) || die 'checksums failed'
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
    for file in $FILES SHA256SUMS; do
        [ -f "$1/$file" ] || die "incomplete backup, $file is missing: $1"
    done
    grep -qx 'format=1' "$1/manifest.txt" || die 'unknown backup format'
    listed=$(awk '{ print $2 }' "$1/SHA256SUMS" | tr '\n' ' ')
    [ "$listed" = "$FILES " ] || die 'SHA256SUMS does not list the expected files'
    (cd "$1" && sha256sum --check --status SHA256SUMS) || die "checksum mismatch, the backup is damaged: $1"
    pg pg_restore --list "$1/database.dump" > /dev/null || die 'the database dump is not readable'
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
