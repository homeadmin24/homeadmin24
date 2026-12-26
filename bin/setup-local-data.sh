#!/usr/bin/env bash
# Host-only private development storage; does not migrate or mount application data.
set -euo pipefail
umask 077

app_dir="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd -P)"
local_dir="${HOMEADMIN24_LOCAL_DIR:-$(dirname -- "$app_dir")/homeadmin24-local}"
fail() { printf '%s\n' "$1" >&2; exit 1; }

[[ "$local_dir" == /* ]] || fail 'HOMEADMIN24_LOCAL_DIR must be absolute.'
[[ "$local_dir" != / && "$local_dir" != "$HOME" ]] || fail 'Refusing root or home directory.'
[[ ! -L "$local_dir" ]] || fail 'Refusing a symlink root.'
if [[ -e "$local_dir" ]]; then
    [[ -d "$local_dir" ]] || fail 'Local data path is not a directory.'
    local_dir="$(cd -- "$local_dir" && pwd -P)"
    [[ -f "$local_dir/.homeadmin24-local" && ! -L "$local_dir/.homeadmin24-local" ]] || fail 'Existing directory needs the local-data marker; refusing to adopt it.'
    cmp -s "$app_dir/resources/local-data/.homeadmin24-local" "$local_dir/.homeadmin24-local" || fail 'Unknown local-data layout version.'
else
    parent_dir="$(cd -- "$(dirname -- "$local_dir")" && pwd -P)"
    local_dir="$parent_dir/$(basename -- "$local_dir")"
fi
[[ "$local_dir" != / && "$local_dir" != "$HOME" ]] || fail 'Refusing root or home directory.'
probe_dir="$local_dir"
[[ -d "$probe_dir" ]] || probe_dir="$(dirname -- "$probe_dir")"
if git -C "$probe_dir" rev-parse --git-dir >/dev/null 2>&1; then
    fail 'Private storage must be outside all Git repositories.'
fi

directories=(backups backups/homeadmin24 documents documents/accounting documents/governance documents/imported-statements evaluation evaluation/cases evaluation/regression generated generated/statements generated/audit-reports)
for relative in "${directories[@]}"; do
    target="$local_dir/$relative"
    [[ ! -L "$target" ]] || fail "Refusing symlink: $target"
    [[ ! -e "$target" || -d "$target" ]] || fail "Expected directory: $target"
done
for name in .gitignore README.md .homeadmin24-local; do
    target="$local_dir/$name"
    [[ ! -L "$target" ]] || fail "Refusing symlink: $target"
    [[ ! -e "$target" || -f "$target" ]] || fail "Expected regular file: $target"
done

mkdir -p -- "$local_dir"
for relative in "${directories[@]}"; do mkdir -p -- "$local_dir/$relative"; done
for name in .gitignore README.md .homeadmin24-local; do
    if [[ ! -e "$local_dir/$name" ]]; then
        template="$name"
        [[ "$name" != .gitignore ]] || template=gitignore.template
        install -m 600 "$app_dir/resources/local-data/$template" "$local_dir/$name"
    fi
done
printf 'Private local storage: %s\nNo application paths, mounts or provider settings changed.\n' "$local_dir"
