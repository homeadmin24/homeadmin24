#!/usr/bin/env bash
# Host-side backup; existing optional description argument is preserved.
set -euo pipefail
umask 077
app_dir="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd -P)"
source "$app_dir/bin/lib/backup-path.sh"
description="${1-manual}"
[[ "$description" =~ ^[A-Za-z0-9][A-Za-z0-9._\ -]*$ ]] || {
    printf 'Description must be a filename label, not a path.\n' >&2; exit 1;
}
resolve_backup_directory
filename="backup_$(date '+%Y%m%d_%H%M%S')_${description}.sql"
filepath="$backup_dir/$filename"
[[ ! -e "$filepath" && ! -L "$filepath" ]] || { printf 'Refusing to overwrite backup.\n' >&2; exit 1; }
temporary_backup="$(mktemp "$backup_dir/.pending-backup.XXXXXXXX")"
trap 'rm -f -- "$temporary_backup"' EXIT
printf 'Creating database backup...\n'
if ! docker compose --project-directory "$app_dir" exec -T mysql mysqldump -uroot -prootpassword \
    --set-gtid-purged=OFF \
    --routines --triggers --single-transaction \
    homeadmin24 > "$temporary_backup"; then
    printf 'Backup failed; no completed SQL file published.\n' >&2; exit 1;
fi
[[ -s "$temporary_backup" ]] || { printf 'Empty backup refused.\n' >&2; exit 1; }
# Atomic publication cannot overwrite another file; temp is on the same filesystem.
ln -- "$temporary_backup" "$filepath"
printf 'Backup saved: %s\nBytes: %s\n' "$filepath" "$(wc -c < "$filepath")"
printf 'Restore with: bash %q %q\n' "$app_dir/bin/restore_db.sh" "$filepath"
