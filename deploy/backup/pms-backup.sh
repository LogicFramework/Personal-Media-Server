#!/bin/sh
# Backup and restore of what PMS cannot or should not have to rebuild: the SQLite database,
# writable/uploads, the downloaded subtitles and the configuration. Media files are never read or
# written. Procedure: docs/DEPLOYMENT.md, "Backups".
#
#   pms-backup.sh backup
#   pms-backup.sh verify <backup directory>
#   pms-backup.sh trial <backup directory>     restores it into a scratch folder and opens it; touches nothing else
#   pms-backup.sh restore <backup directory> --yes [--replace]
#
# Environment:
#   PMS_BACKUP_PATH         existing directory that receives backups (backup only)
#   PMS_BACKUP_KEEP         backups to keep, default 14; 0 keeps all
#   PMS_BACKUP_EXTRA_FILES  more configuration files to include, colon separated absolute paths
#   PMS_BACKUP_UNTRUSTED_DIR   folder that the account PMS_BACKUP_UNTRUSTED_USER can write; extra
#   PMS_BACKUP_UNTRUSTED_USER  files below it are read with that account's rights (needs runuser)
#   PMS_APP_ROOT            application directory, default two levels above this script
#   PMS_SQLITE_PATH         the SQLite file; default: database.default.database in .env (a bare
#                           name lives in writable/)
#   PMS_SUBTITLES_PATH      downloaded subtitles; default: pms.subtitlesPath, else writable/subtitles
#   PMS_PHP_BIN             PHP used to read and copy a SQLite file, default php
#
# A backup holds password hashes and every secret in .env. Output never contains their values.

set -eu
umask 077

# Not restored: sign-ins, playback grants and devices that ended after a backup must not come back.
# The access tokens of the devices are rows of auth_identities, deleted apart (backup).
TRANSIENT_TABLES="ci_sessions playback_sessions devices device_pairings"
FILES="database.sqlite uploads.tar.gz config.tar.gz manifest.txt"

WORK=''
PARTIAL=''
TRIAL=''
STAGED_SUBTITLES=''
STAGED_DATABASE=''

cleanup() {
    [ -z "$STAGED_DATABASE" ] || rm -f -- "$STAGED_DATABASE"
    [ -z "$WORK" ] || rm -rf -- "$WORK"
    [ -z "$PARTIAL" ] || rm -rf -- "$PARTIAL"
    [ -z "$STAGED_SUBTITLES" ] || rm -rf -- "$STAGED_SUBTITLES"
    [ -z "$TRIAL" ] || rm -rf -- "$TRIAL"
}
trap cleanup EXIT
trap 'exit 130' INT HUP TERM

say() { printf '%s\n' "$*"; }
die() { printf 'pms-backup: %s\n' "$*" >&2; exit 1; }

usage() {
    die 'usage: pms-backup.sh backup | verify <directory> | trial <directory> | restore <directory> --yes [--replace]'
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

# Refuses a database that is not SQLite (an installation not yet moved with pms:import-postgres).
require_sqlite() {
    driver=${database_default_DBDriver:-$(env_file_value database.default.DBDriver)}
    case "$driver" in
        '' | *[Ss]qlite*) ;;
        *) die "database.default.DBDriver is $driver: only SQLite is supported; see docs/DEPLOYMENT.md, \"Moving from PostgreSQL\"" ;;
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

# Folder of the downloaded subtitles (pms.subtitlesPath), absolute.
subtitles_path() {
    path=${PMS_SUBTITLES_PATH:-${pms_subtitlesPath:-$(env_file_value pms.subtitlesPath)}}
    [ -n "$path" ] || path="$APP_ROOT/writable/subtitles"
    case "$path" in
        /*) ;;
        *) die "pms.subtitlesPath must be an absolute path: $path" ;;
    esac
    while [ "${path%/}" != "$path" ]; do path=${path%/}; done
    [ -n "$path" ] || die 'pms.subtitlesPath must not be /'
    printf '%s' "$path"
}

# sqlite_run <file> <sql> [ro|probe|fk]: runs one statement, prints the first column of each row.
# fk switches the foreign keys on, so that deleting a row also deletes what depends on it.
# `probe` fails at once when another process is writing, `ro` never writes.
sqlite_run() {
    "${PMS_PHP_BIN:-php}" -r '
        $mode = $argv[3] ?? "";
        $db = new SQLite3($argv[1], $mode === "ro" ? SQLITE3_OPEN_READONLY : SQLITE3_OPEN_READWRITE);
        $db->enableExceptions(true);
        $db->busyTimeout($mode === "probe" ? 0 : 20000);
        if ($mode === "fk") {
            $db->exec("PRAGMA foreign_keys = ON");
        }
        $result = $db->query($argv[2]);
        // A statement without columns has run already; reading it would run it again.
        while ($result->numColumns() > 0 && ($row = $result->fetchArray(SQLITE3_NUM))) {
            echo $row[0], "\n";
        }
    ' "$@"
}

# copy_delete <file> <table> [where]: deletes the rows from a copy; an older database may lack the table.
copy_delete() {
    [ "$(sqlite_run "$1" "SELECT count(*) FROM sqlite_master WHERE type = 'table' AND name = '$2'")" = 0 ] \
        || sqlite_run "$1" "DELETE FROM $2${3:+ WHERE $3}" fk || die "emptying $2 failed"
}

# A SQLite file that opens, is intact and keeps its foreign keys.
sqlite_intact() {
    [ "$(sqlite_run "$1" 'PRAGMA integrity_check' ro 2>/dev/null)" = ok ] || return 1
    [ -z "$(sqlite_run "$1" 'PRAGMA foreign_key_check' ro 2>/dev/null)" ]
}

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

    # An installation configured by environment variables has no .env; it names its secrets instead.
    [ -f "$APP_ROOT/.env" ] || [ -n "${PMS_BACKUP_EXTRA_FILES:-}" ] \
        || die "no .env in $APP_ROOT: the configuration cannot be backed up"
    [ -d "$APP_ROOT/writable/uploads" ] || die "no writable/uploads in $APP_ROOT"
    [ -z "$(find "$APP_ROOT/writable/uploads/" -type l)" ] \
        || die 'writable/uploads contains symbolic links; PMS creates none, remove them first'
    require_sqlite
    database=$(sqlite_path)
    [ -f "$database" ] || die "SQLite file not found: $database"
    subtitles=$(subtitles_path)
    [ ! -d "$subtitles" ] || [ -z "$(find "$subtitles/" -type l)" ] \
        || die 'the subtitles folder contains symbolic links; PMS creates none, remove them first'

    name="pms-$(date -u +%Y%m%dT%H%M%SZ)"
    final="$destination/$name"
    [ ! -e "$final" ] || die "backup already exists: $final"
    PARTIAL="$final.partial"
    mkdir -- "$PARTIAL" || die "cannot create $PARTIAL"

    case "$PARTIAL" in
        *"'"*) die 'the backup path must not contain a single quote' ;;
    esac
    # A consistent snapshot while the application writes (a read transaction of the WAL).
    sqlite_run "$database" "VACUUM INTO '$PARTIAL/database.sqlite'" || die 'copying the SQLite file failed'
    for table in $TRANSIENT_TABLES; do
        copy_delete "$PARTIAL/database.sqlite" "$table"
    done
    # Only the device tokens: the passwords in the same table are the accounts.
    copy_delete "$PARTIAL/database.sqlite" auth_identities "type = 'access_token'"
    # One self-contained file; the application switches WAL on when it opens it.
    sqlite_run "$PARTIAL/database.sqlite" 'PRAGMA journal_mode = DELETE' > /dev/null || die 'finishing the copy failed'
    sqlite_run "$PARTIAL/database.sqlite" 'VACUUM' || die 'finishing the copy failed'

    tar -C "$APP_ROOT/writable" -czf "$PARTIAL/uploads.tar.gz" uploads || die 'archiving writable/uploads failed'

    files=$FILES
    if [ -d "$subtitles" ]; then
        # Files still being written are left out.
        tar -C "$subtitles" --exclude='*.tmp' -czf "$PARTIAL/subtitles.tar.gz" . || die 'archiving the subtitles failed'
        files="$FILES subtitles.tar.gz"
    fi

    WORK=$(mktemp -d "$PARTIAL/config.XXXXXX")
    [ ! -f "$APP_ROOT/.env" ] || cp -- "$APP_ROOT/.env" "$WORK/.env"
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
        case "$file" in
            # Root must not follow a link that another account planted there.
            "${PMS_BACKUP_UNTRUSTED_DIR:-//none}"/*)
                runuser -u "$PMS_BACKUP_UNTRUSTED_USER" -- cat -- "$file" > "$WORK/extra$file" \
                    || die "cannot read as $PMS_BACKUP_UNTRUSTED_USER: $file"
                ;;
            *) cp -- "$file" "$WORK/extra$file" ;;
        esac
    done
    tar -C "$WORK" -czf "$PARTIAL/config.tar.gz" . || die 'archiving the configuration failed'
    rm -rf -- "$WORK"
    WORK=''

    migrations=$(sqlite_run "$PARTIAL/database.sqlite" "SELECT namespace || ' ' || version FROM migrations ORDER BY version, namespace" ro)         || die 'cannot read the migration list'
    server=$(sqlite_run "$PARTIAL/database.sqlite" 'SELECT sqlite_version()' ro) || die 'cannot read the SQLite version'
    engine="sqlite=$server"
    database=$(basename -- "$database")
    {
        say 'format=1'
        say "created=$(date -u +%Y-%m-%dT%H:%M:%SZ)"
        say "database=$database"
        say "$engine"
        say "without_data=$TRANSIENT_TABLES"
        [ ! -f "$PARTIAL/subtitles.tar.gz" ] || say 'subtitles=yes'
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

# Backups made before subtitles were saved have none; the manifest says which this is.
has_subtitles() {
    grep -qx 'subtitles=yes' "$1/manifest.txt"
}

check() {
    [ -f "$1/manifest.txt" ] || die "incomplete backup, manifest.txt is missing: $1"
    files=$FILES
    ! has_subtitles "$1" || files="$FILES subtitles.tar.gz"
    for file in $files SHA256SUMS; do
        [ -f "$1/$file" ] || die "incomplete backup, $file is missing: $1"
    done
    grep -qx 'format=1' "$1/manifest.txt" || die 'unknown backup format'
    listed=$(awk '{ print $2 }' "$1/SHA256SUMS" | tr '\n' ' ')
    [ "$listed" = "$files " ] || die 'SHA256SUMS does not list the expected files'
    (cd "$1" && sha256sum --check --status SHA256SUMS) || die "checksum mismatch, the backup is damaged: $1"
    sqlite_intact "$1/database.sqlite" || die 'the SQLite copy is damaged'
    tar -tzf "$1/config.tar.gz" > /dev/null || die 'the configuration archive is not readable'
    entries=$(tar -tvzf "$1/uploads.tar.gz") || die 'the uploads archive is not readable'
    ! printf '%s\n' "$entries" | grep -qv '^[-d]' || die 'the uploads archive holds links or special files'
    names=$(tar -tzf "$1/uploads.tar.gz")
    ! printf '%s\n' "$names" | grep -Eqv '^uploads/' || die 'the uploads archive holds unexpected paths'
    ! printf '%s\n' "$names" | grep -Eq '(^|/)\.\.(/|$)' || die 'the uploads archive holds unsafe paths'

    has_subtitles "$1" || return 0
    entries=$(tar -tvzf "$1/subtitles.tar.gz") || die 'the subtitles archive is not readable'
    ! printf '%s\n' "$entries" | grep -qv '^[-d]' || die 'the subtitles archive holds links or special files'
    names=$(tar -tzf "$1/subtitles.tar.gz")
    ! printf '%s\n' "$names" | grep -Eqv '^\./' || die 'the subtitles archive holds unexpected paths'
    ! printf '%s\n' "$names" | grep -Eq '(^|/)\.\.(/|$)' || die 'the subtitles archive holds unsafe paths'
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
    [ "$confirmed" = yes ] || die 'restore overwrites the database, writable/uploads and the subtitles; repeat with --yes'

    writable="$APP_ROOT/writable"
    [ -d "$writable" ] || die "no writable directory in $APP_ROOT"
    refuse_media "$(readlink -f -- "$writable")"
    [ ! -L "$writable/uploads" ] || die 'writable/uploads is a symbolic link'

    ! has_subtitles "$source" || stage_subtitles

    restore_sqlite

    if [ -e "$writable/uploads" ]; then
        previous="$writable/uploads.before-restore-$(date -u +%Y%m%dT%H%M%SZ)"
        [ ! -e "$previous" ] && [ ! -L "$previous" ] || die "already exists: $previous"
        mv -- "$writable/uploads" "$previous"
        say "previous uploads kept in: $previous (delete when no longer needed)"
    fi
    mv -- "$WORK/uploads" "$writable/uploads"
    say 'uploads restored'
    [ -z "$STAGED_SUBTITLES" ] || place_subtitles
    say 'configuration not touched: it is in config.tar.gz if needed'
    say 'next: php spark migrate --all, then start the services; everyone signs in again, apps and televisions too'
}

# Unpacked beside the current folder, before anything current is touched.
stage_subtitles() {
    subtitles=$(subtitles_path)
    [ ! -L "$subtitles" ] || die "the subtitles folder is a symbolic link: $subtitles"
    refuse_media "$(readlink -m -- "$subtitles")"
    parent=$(dirname -- "$subtitles")
    mkdir -p -- "$parent"
    STAGED_SUBTITLES=$(mktemp -d "$parent/.restore-subtitles.XXXXXX")
    tar -C "$STAGED_SUBTITLES" -xzpf "$source/subtitles.tar.gz" || die 'cannot unpack the subtitles'
}

place_subtitles() {
    if [ -e "$subtitles" ]; then
        previous="$subtitles.before-restore-$(date -u +%Y%m%dT%H%M%SZ)"
        [ ! -e "$previous" ] && [ ! -L "$previous" ] || die "already exists: $previous"
        mv -- "$subtitles" "$previous"
        say "previous subtitles kept in: $previous (delete when no longer needed)"
    fi
    mv -- "$STAGED_SUBTITLES" "$subtitles"
    STAGED_SUBTITLES=''
    say 'subtitles restored'
}

# SQLite: the copy replaces the file in one rename; the old file and its log stay beside it.
restore_sqlite() {
    require_sqlite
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
    # A new file under a name nobody can predict: the folder belongs to the web account, and root
    # must not write through a link left there.
    staged=$(mktemp "$target.restoring.XXXXXX") || die 'cannot copy the database'
    STAGED_DATABASE=$staged
    cp -- "$source/database.sqlite" "$staged" || die 'cannot copy the database'
    sqlite_intact "$staged" || die 'the copy of the database is damaged'

    if [ "$existing" = yes ]; then
        stamp=$(date -u +%Y%m%dT%H%M%SZ)
        for suffix in '' -wal -shm; do
            [ ! -e "$target$suffix" ] || { [ ! -e "$target.before-restore-$stamp$suffix" ] && [ ! -L "$target.before-restore-$stamp$suffix" ]; }                 || die "already exists: $target.before-restore-$stamp$suffix"
        done
        # The new file must not meet the log of the old one.
        for suffix in '' -wal -shm; do
            [ ! -e "$target$suffix" ] || mv -- "$target$suffix" "$target.before-restore-$stamp$suffix"
        done
        say "previous database kept in: $target.before-restore-$stamp (delete when no longer needed)"
        chown -h --reference="$target.before-restore-$stamp" -- "$staged" 2>/dev/null || true
        chmod --reference="$target.before-restore-$stamp" -- "$staged" 2>/dev/null || true
    else
        chown -h --reference="$folder" -- "$staged" 2>/dev/null || true
        chmod 660 -- "$staged" 2>/dev/null || true
    fi
    mv -- "$staged" "$target"
    STAGED_DATABASE=''
    say "database restored: $target"
    say "make sure the web and worker account can write $target and its folder"
}

# A real restore of one backup into a scratch folder, then a look at what came back. The live
# database, uploads and subtitles are not touched: every path the restore uses points into the
# scratch folder, and the folder is removed afterwards.
trial() {
    TRIAL=$(mktemp -d "${PMS_TRIAL_DIR:-${TMPDIR:-/tmp}}/pms-trial.XXXXXX") || die 'cannot create a scratch folder'
    mkdir -- "$TRIAL/app" "$TRIAL/app/writable" || die 'cannot prepare the scratch folder'
    # The restore refuses media folders; the scratch folder has no .env, so it is told which they are.
    roots=$(media_roots | awk '{ printf "%sroot%d:%s", (NR > 1 ? "," : ""), NR, $0 }')
    pms_mediaRoots=$roots PMS_APP_ROOT="$TRIAL/app" PMS_SQLITE_PATH="$TRIAL/app/pms.db" PMS_SUBTITLES_PATH="$TRIAL/app/subtitles" \
        sh "$0" restore "$1" --yes > /dev/null || die 'the trial restore failed'
    sqlite_intact "$TRIAL/app/pms.db" || die 'the restored database is damaged'
    migrations=$(sqlite_run "$TRIAL/app/pms.db" 'SELECT count(*) FROM migrations' ro) || die 'the restored database has no migration list'
    [ "${migrations:-0}" -gt 0 ] || die 'the restored database has no migrations'
    say "trial restore succeeded: $1 ($migrations migrations)"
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
    trial)
        [ "$#" -eq 1 ] || usage
        [ -d "$1" ] || die "no such backup: $1"
        trial "$(readlink -f -- "$1")"
        ;;
    restore)
        [ "$#" -ge 1 ] || usage
        restore "$@"
        ;;
    *) usage ;;
esac
