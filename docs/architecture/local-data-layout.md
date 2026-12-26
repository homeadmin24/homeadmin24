# Einheitliche private Entwicklerablage

Status: lokaler Ablagevertrag v1. Kein Wechsel des produktiven Dateispeichers, kein Accounting- oder Governance-Datenbankschema.

## Standard für Forks

```text
workspace/
  homeadmin24/                    # Anwendung und öffentliche synthetische Tests
  weg-knowledge/                  # Allgemeines Wissen, keine Kundendaten
  blog/                           # Redaktionelle Inhalte
  homeadmin24-local/               # Privat, außerhalb aller Git-Repositories
    backups/homeadmin24/
    documents/
      accounting/
      governance/
      imported-statements/
    evaluation/
      cases/
      regression/
    generated/
      statements/
      audit-reports/
```

Nach dem Clone auf dem Host ausführen:

```bash
bash bin/setup-local-data.sh
```

Alternativer absoluter Pfad mit vorhandenem Elternverzeichnis:

```bash
HOMEADMIN24_LOCAL_DIR=/absolute/private/path bash bin/setup-local-data.sh
```

HOMEADMIN24_LOCAL_DIR wird vom Host-Setup und Backup-Skript gelesen. Export im lokalen Terminal/privater Shell-Konfiguration bei Bedarf; .env.local wird von den Shell-Skripten nicht geladen. Symfony und Docker-Mounts verwenden sie noch nicht.

Offline-Tests: `node --test tests/local-data-setup.test.mjs tests/backup-tools.test.mjs` (Node.js 22+). Tests nutzen ausschließlich synthetische temporäre Verzeichnisse und Docker-Mocks; keine DB-Ausführung. Shell-Syntax separat mit bash -n prüfen.

Setup verweigert Git-Repositories, Symlinkziele, Root-/Home-Verzeichnisse und fremde bereits existierende Verzeichnisse ohne .homeadmin24-local-Marker. Neue Verzeichnisse bekommen über umask 077 owner-only Rechte, neue Vorlagendateien 0600. Bestehende Dateien werden nicht überschrieben und ihre Rechte nicht automatisch geändert. Bestehende .gitignore muss weiterhin alle privaten Inhalte ausschließen; niemals git add -f. Ignorierung ist keine Zugriffskontrolle, Rechte sind keine Verschlüsselung.

## Beziehung zur Zielarchitektur

[accounting-audit-target.svg](accounting-audit-target.svg) beschreibt fachliche Modelle, nicht diese Ablage. Dokumente unterstützen Accounting/Governance und Imported Statement; erzeugte Abrechnungen/Auditberichte sind Outputs. Relationale Fakten, bestätigte Regeln und AuditRun-Snapshots bleiben Sache der Anwendung. Allgemeines Wissen gehört nach weg-knowledge, niemals private WEG-Regeln oder Originale.

Öffentliche CI nutzt synthetische Repo-Fixtures. Private Fälle bleiben hier, werden lokal geprüft und ohne ausdrückliche Freigabe weder veröffentlicht noch an LLM-Provider übergeben. Rechte-/Datenschutzprüfung und fachliche Ground Truth getrennt dokumentieren. Das Setup selbst erzeugt keine Netzwerkrequests.

## Bestehende Daten schrittweise migrieren

Bereits vorhandene externe Muster und archivierte SQL-Backups wurden aus private-evaluation hierher verschoben; Originalbytes per SHA-256 geprüft. Herkunft steht neben den PDFs, Backupmanifest neben den Dumps.

Noch unverändert:

- Alte Dateien unter backup/ bleiben Git-ignoriert; explizite Legacy-Restore-Pfade bleiben gültig. Neue Backups nutzen den folgenden Vertrag.
- Die HGA-Snapshots und privaten Hilfsskripte wurden nach evaluation/regression/ migriert. Snapshotbytes einschließlich Manifeste blieben identisch; Eingaben und Ergebnisse aller vier Einheiten stimmen weiterhin überein. HOMEADMIN24_APP_DIR erlaubt einen abweichenden App-Clone; HOMEADMIN24_LOCAL_DIR die private Ablage. Private README dokumentiert die Aufrufe.
- docs/private/, produktive Uploads und bestehende PDF-/Datenpfade bleiben bestehen.

Folgetickets: weitere Originaldokumente inventarisieren; langfristig synthetische Konformitätstests für die Capture-Adapter ergänzen. Keine globale Verschiebung von data/ und keine automatischen Docker-Mounts sensitiver Ablagen. Ein frischer privater Capture ist separat auszuführen und mit identischen eingefrorenen Eingaben zu vergleichen; die Ablagemigration belegt keine Parität eines zukünftigen Rewrites.

## Backup-/Restore-Vertrag

```bash
bash bin/backup_db.sh before_migration
HOMEADMIN24_LOCAL_DIR=/absolute/private/path bash bin/backup_db.sh before_migration
bash bin/restore_db.sh ../homeadmin24-local/backups/homeadmin24/backup_FILE.sql
```

Standardziel ist ../homeadmin24-local/backups/homeadmin24; notwendige Struktur wird über das sichere Host-Setup angelegt. Namen dürfen Buchstaben/Ziffern, Leerzeichen, Punkt, Unterstrich und Bindestrich enthalten, aber keine Pfade. Ein fertiger Dump wird erst nach erfolgreichem, nichtleerem mysqldump veröffentlicht; Dateikollisionen werden niemals überschrieben. Dateien 0600 durch umask 077. Temporäre Dumps werden bei Fehlern entfernt. Bestehende Rechte der Zielverzeichnisse werden nicht verändert.

Vor Umstellung auf einem Produktionshost dessen Backupziel ausdrücklich festlegen, zum Beispiel:

```bash
HOMEADMIN24_BACKUP_DIR=/opt/homeadmin24-prod/backup bash bin/backup_db.sh before_deploy
```

HOMEADMIN24_BACKUP_DIR hat Vorrang vor HOMEADMIN24_LOCAL_DIR und ermöglicht den bisherigen expliziten Produktions-/Archivpfad. Elternverzeichnis muss existieren. Dieser Override ist ein bewusster administrativer Pfad und nutzt nicht die Outside-Git-Prüfung des lokalen Layouts; keine Secrets/Backups in versionierte Pfade legen. Keine Produktionskonfiguration oder Cronjobs wurden automatisch geändert.

Docker Compose wird an das App-Verzeichnis gebunden, unabhängig vom aktuellen Arbeitsverzeichnis. Credentials, Datenbankname und bisheriger Ausschluss von doctrine_migration_versions bleiben unverändert; dies ist kein vollständiger migrationsfähiger Snapshot. Zugangsdaten-Hardening ist ein separates Ticket. Bestehende Deployment-Skripte und Produktions-Backupdienste bleiben unangetastet.

Restore erfordert einen expliziten, nichtleeren regulären Dateipfad und die Eingabe yes; relative Pfade beziehen sich weiterhin auf das aktuelle Arbeitsverzeichnis. Keine automatische Restore-Ausführung, Schemaänderung oder Wiederherstellbarkeitsfreigabe. Ein fehlgeschlagener mysql-Prozess meldet Fehler statt Erfolg; eine Teilerneuerung ist möglich. Vor echtem Restore Zielsystem, Schema, Migrationen und zusätzliche Sicherung prüfen.
