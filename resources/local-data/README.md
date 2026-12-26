# HomeAdmin24 Local

Private host-side development storage, outside application/knowledge/blog repositories. Never initialize a Git repository here or force-add these files. No automatic upload, provider access or application mount.

- backups/: private database backups
- documents/accounting/: invoices, bank statements and supporting documents
- documents/governance/: WEG-specific declarations, resolutions and agreements
- documents/imported-statements/: external statements and source metadata
- evaluation/cases/: private reviewed evaluation candidates
- evaluation/regression/: frozen private regression results
- generated/statements/ and generated/audit-reports/: derived outputs

Keep originals unchanged, record sources, versions, rights and hashes. Public availability is not permission to republish. No assumption of correctness for sample statements. Use private encrypted backups; local permissions do not provide encryption.

The host backup script now uses backups/homeadmin24; an explicit HOMEADMIN24_BACKUP_DIR override preserves deployment-specific paths. Existing application uploads and regression paths are not redirected. Details: homeadmin24/docs/architecture/local-data-layout.md.
