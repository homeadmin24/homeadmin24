# B0.2 — Migrationsbaseline

Status 2026-10-14: Historisches Schema vollständig gegen das aktuelle ORM auf
lokalem MySQL 9.5 verglichen; additive Korrektur in drei isolierten synthetischen
Upgradepfaden geprüft. Die installierte lokale Datenbank wurde nur lesend auf
Struktur und Migrationsmetadaten geprüft. Keine produktive Migration ausgeführt.

## Reproduzierbare Inventur und Vergleich

```sh
/opt/homebrew/opt/php@8.4/bin/php tools/diagnostics/migration-inventory.php
/opt/homebrew/opt/php@8.4/bin/php tools/diagnostics/migration-inventory.php --verify-connection-denial
/opt/homebrew/opt/php@8.4/bin/php tools/diagnostics/run-local-mysql-migration-probe.php --allow-isolated-mysql-probe --apply-b02-correction
/opt/homebrew/opt/php@8.4/bin/php tools/diagnostics/run-local-mysql-migration-probe.php --allow-isolated-mysql-probe --apply-b02-correction --preupdated
/opt/homebrew/opt/php@8.4/bin/php tools/diagnostics/run-local-mysql-migration-probe.php --allow-isolated-mysql-probe --apply-b02-correction --preupdated-no-fks
```

Die Offline-Inventur lädt die zwölf historischen Migrationsklassen bis
`Version20260216_SimplifyRolesAndUserMgmt` und ermittelt SQL und ORM-DDL ohne
Verbindung zur Datenbank. Ein separater Test bestätigt die Verbindungssperre.
Der isolierte Probe erzeugt ein zufälliges `ha24_migration_probe_*`-Schema und
einen temporären Benutzer mit Rechten nur auf Probe-Schemas. Die Migrationen
laufen dort auf einem leeren MySQL-9.5-Schema. Das Werkzeug liest Tabellen,
Spalten einschließlich Typ, Nullable, Default, Zeichensatz und Kollation,
Indizes einschließlich Spaltenfolge/Prefix/Unique sowie Fremdschlüssel
einschließlich Referenz und Aktionen aus `information_schema`. Danach baut es
das ORM-Schema im selben eigenen Testschema zum Vergleich auf. Generierte
Index-/FK-Namen und MySQLs Boolean-Displaybreite gelten nicht als fachlicher
Drift. Nicht-ORM-Tabellen werden separat ausgewiesen und nicht als Löschauftrag
behandelt.

Das historische Schema enthält 20 Tabellen. Der Rohvergleich zeigt 60
Einzelunterschiede, unter anderem generierte Namen. Nach Normalisierung und
Anpassung der Entity-Attribute an bereits vorhandene Defaults, TEXT-Kapazität,
FK-Aktionen und Indizes bleiben genau drei erforderliche Korrekturen:

| Objekt | Historisch | ORM / Korrektur |
| --- | --- | --- |
| `umlageschluessel_einheit` | fehlt | Tabelle mit PK, zwei Indizes und zwei FKs anlegen |
| `weg_einheit.mieter` | fehlt | nullable `VARCHAR(255)` ergänzen |
| `rechnung.information` | `VARCHAR(255) NOT NULL` | nullable `LONGTEXT` verbreitern |

Die historischen Nicht-ORM-Tabellen `kategorisierung_pattern_stats` und
`messenger_messages` bleiben erhalten. Nach der Korrektur meldet der
semantische Vergleich weder erforderliche Abweichungen noch historische
Zusatzindizes/-FKs an ORM-Tabellen.

## Korrektur und synthetische Upgrades

`migrations/Version20261014_B02SchemaBaseline.php` plant nur die fehlenden
Schritte. Der Preflight verlangt die vorhandenen Basistabellen und eine
bekannte Spaltenform. Ein bereits vorhandenes `mieter` oder eine vorhandene
Allocation-Tabelle wird nicht erneut angelegt. Fehlen bei einer bereits
vorhandenen Allocation-Tabelle nur die FKs, werden diese ergänzt. Vorher prüft
die Migration nur die beiden Orphan-Zählwerte und stoppt bei ungültigen
Referenzen ohne Daten zu löschen. Nullable `TEXT` wird bei Bedarf zu
`LONGTEXT` verbreitert. Die Migration ist absichtlich nicht transaktional,
weil MySQL-DDL implizit committet; `down` wirft eine irreversible Migration,
statt Nutzdaten oder IDs zu löschen.

Der echte MySQL-Probe bestätigte am 2026-10-14:

- Frisches Testschema: zwölf historische Migrationen erfolgreich; Korrektur
  plant fünf SQL-Anweisungen; erneuter Preflight plant null.
- Synthetisch vorab per ORM-Schema-Update ergänztes Schema: Korrektur plant
  null SQL-Anweisungen; erneuter Preflight ebenfalls null.
- Synthetisch ergänztes Schema ohne Allocation-FKs: Korrektur plant genau
  zwei FK-Anweisungen; erneuter Preflight plant null.
- In allen drei Varianten bleiben die synthetische Rechnungs-ID, Einheits-ID,
  Inhalte und Beträge erhalten; ein Allocation-Datensatz mit festen FK-IDs
  kann eingefügt und gelesen werden.
- Nach allen drei Varianten ist der semantische ORM-Vergleich leer. Testschema
  und temporärer Benutzer wurden entfernt.

Die Probe simuliert das frühere Schema-Update mit ORM-DDL nur im eigenen
Testschema. Sie führt kein `schema:update --force` auf einer Installation aus.
PHPUnit testet zusätzlich den Preflight für bereits vorhandene Spalten und
nullable kurzes `TEXT`.

## Schreibfreie installierte Strukturprüfung

```sh
/opt/homebrew/opt/php@8.4/bin/php tools/diagnostics/inspect-local-installed-schema.php --read-only-installed-schema
```

Das Leseskript verwendet die lokale `.env.local` nur für die Anmeldung am
lokalen MySQL-Container und führt ausschließlich `SELECT` auf
`information_schema`, `doctrine_migration_versions.version` und zwei aggregierte
Orphan-Zählwerte aus. Es gibt keine Anwendungszeilen aus. Am 2026-10-14:
MySQL 9.5.0, 21 Tabellen, 197 Spalten,
64 Indexteile, 23 FK-Teile. `rechnung.information` ist nullable `LONGTEXT`,
`weg_einheit.mieter` nullable `VARCHAR(255)`, die Allocation-Tabelle hat ihre
vier erwarteten Spalten und drei Indizes, aber noch keine FKs. Die beiden
Orphan-Zählwerte sind null. Für diesen lokalen Bestand plant die Korrektur
somit die zwei fehlenden FKs. Die Metadatentabelle enthält die zwölf historischen
Migrationen, aber keine B0.2-Korrekturversion. Der produktive Migrationslauf
ist somit weiterhin ein eigener späterer Deployschritt.

## Deploy- und Rückfallvertrag

Vor einem späteren Deploy: Datenbanksicherung und aktuelles Schema prüfen;
Migration nur über Doctrine Migrations ausführen und anschließend Schema,
Versionsmetadaten sowie Datenzählungen kontrollieren. Bei abweichendem
Bestandsschema stoppt der Preflight; die Abweichung muss einzeln bewertet
werden. Weil DDL unter MySQL implizit committet, ist bei Teilfehlern kein
automatischer Rollback zugesichert. Bereits ausgeführte additive Schritte
bleiben stehen; nach Ursachenbehebung kann der Preflight erneut planen.
Ein Rückfall mit Datenverlust durch `down` ist gesperrt; nötig wäre eine
gesondert geprüfte kompensierende Migration oder Restore aus Sicherung.

Kein Commit, Push, Backfill oder produktiver Migrationslauf in B0.2.
