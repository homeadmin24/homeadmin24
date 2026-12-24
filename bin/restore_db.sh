#!/usr/bin/env bash
# Explicit paths, including legacy relative backup/ paths, remain supported.
set -euo pipefail
umask 077
app_dir="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd -P)"
if [[ -z "${1:-}" ]]; then
    printf 'Usage: %s <backup_file>\n' "$0" >&2
    printf 'Default: HOMEADMIN24_LOCAL_DIR/backups/homeadmin24 (../homeadmin24-local when unset).\n' >&2
    printf 'Legacy explicit backup/ paths remain accepted.\n' >&2
    exit 1
fi
backup_file="$1"
[[ -f "$backup_file" && -s "$backup_file" && ! -L "$backup_file" ]] || {
    printf 'Backup must be a nonempty regular file, not a symlink.\n' >&2; exit 1;
}
printf 'Restore file: %s\nWARNING: This replaces data in the Compose MySQL database homeadmin24.\n' "$backup_file"
printf "Type 'yes' to continue: "
IFS= read -r confirmation || { printf '\nRestore cancelled.\n'; exit 0; }
[[ "$confirmation" == yes ]] || { printf 'Restore cancelled.\n'; exit 0; }
if ! docker compose --project-directory "$app_dir" exec -T mysql mysql -uroot -prootpassword homeadmin24 < "$backup_file"; then
    printf 'Restore failed; database may be partially restored.\n' >&2; exit 1;
fi
printf 'Database restored. Verify schema/migration state before using the application.\n'
printf 'No schema:update --force is run automatically. Clear cache after verification.\n'
