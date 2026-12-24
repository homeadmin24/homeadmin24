#!/usr/bin/env bash
# Sourced by host-side backup tools. No database or Docker operations here.
resolve_backup_directory() {
    if [[ -n "${HOMEADMIN24_BACKUP_DIR:-}" ]]; then
        backup_dir="$HOMEADMIN24_BACKUP_DIR"
        [[ "$backup_dir" == /* && "$backup_dir" != / && "$backup_dir" != "$HOME" ]] || {
            printf 'HOMEADMIN24_BACKUP_DIR must be a dedicated absolute backup directory.\n' >&2; return 1;
        }
        [[ ! -L "$backup_dir" ]] || { printf 'Symlink backup directory refused.\n' >&2; return 1; }
        if [[ ! -d "$backup_dir" ]]; then
            [[ -d "$(dirname -- "$backup_dir")" ]] || { printf 'Backup parent directory must exist.\n' >&2; return 1; }
            mkdir -- "$backup_dir"
        fi
        backup_dir="$(cd -- "$backup_dir" && pwd -P)"
        [[ "$backup_dir" != / && "$backup_dir" != "$HOME" && "$backup_dir" != "$app_dir" ]] || return 1
    else
        bash "$app_dir/bin/setup-local-data.sh" >/dev/null
        local_dir="${HOMEADMIN24_LOCAL_DIR:-$(dirname -- "$app_dir")/homeadmin24-local}"
        backup_dir="$(cd -- "$local_dir/backups/homeadmin24" && pwd -P)"
    fi
}
