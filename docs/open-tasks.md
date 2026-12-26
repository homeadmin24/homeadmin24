# Offene Aufgaben für neue Agenten

Stand: 26.12.2026. Diese Liste reicht als Einstieg ohne früheren Gesprächsverlauf.
Wer eine Aufgabe erledigt, aktualisiert hier den Stand im selben Commit.

## Ausgangslage

- Branch: `feature/accounting-phase-2`. Ziel des Pull Requests ist `main`.
- Phase 2 des Masterplans (Perioden, Buchungen, Belege, Bankbezug) ist lokal gebaut und getestet.
  Die Hausgeldabrechnung rechnet weiter auf dem bisherigen Weg. Die neue Rechnung gibt es nur als
  Vorschau unter `/abrechnungsperioden/{id}/vorschau`.
- Zuerst lesen: [Überblick](architecture/accounting-overview.md),
  [Arbeitsstand](architecture/accounting-phase-2-status.md),
  [Entscheidungen](architecture/adr/README.md), [Entwicklung](setup-local.md) und `CLAUDE.md`.
- Der Masterplan liegt außerhalb dieses Repos unter
  `../homeadmin24-local/evaluation/ORIGINAL_MASTERPLAN_20261008.md`.

## Regeln

- **Nicht pushen, keinen Pull Request öffnen und nichts deployen** ohne ausdrückliche Freigabe des
  Eigentümers. Ein Merge nach `main` startet automatisch das Demo-Deployment.
- **Abrechnungsjahr 2025 ist erledigt.** Keine Zahlungen übernehmen, nichts bestätigen, die Periode
  nicht abschließen und die Abrechnungen nicht neu erzeugen. Die leere Periode 2025 bleibt stehen.
- Die lokale Datenbank des Eigentümers nicht verändern. Zum Ausprobieren eine Kopie in einem
  Wegwerf-Container nehmen und danach löschen.
- Keine echten Namen, Beträge oder Belege ins Repo. Private Daten bleiben in `../homeadmin24-local`.
  Die private Referenz der verschickten Abrechnungen wird nie angepasst.
- Die KI schlägt vor, feste Regeln rechnen und ein Mensch bestätigt.
- Ein Commit je Aufgabe. Vorher müssen PHPUnit, PHPStan und Style grün sein
  ([Prüfungen](architecture/application-quality-gates.md)).

## Jetzt offen

### 1. Phase 2 auf GitHub prüfen

- Der Eigentümer hat den geprüften Push und den Pull Request für diesen Branch freigegeben.
  Merge und Deployment sind davon ausgenommen.
- Die bisher unveröffentlichten Commits wurden auf private Daten geprüft. Private Eingaben,
  Datenbankkopien und Bankexporte bleiben lokal. Die Tests im öffentlichen Repository verwenden
  synthetische Daten oder überspringen den Vergleich, wenn dessen private Referenz fehlt.
- **Abnahme:** Maßgeblich ist der [GitHub-Prüflauf für den aktuellen Branch](https://github.com/homeadmin24/homeadmin24/actions/workflows/quality.yml?query=branch%3Afeature%2Faccounting-phase-2).
  Aufgabe 1 ist bei grünem Prüflauf erledigt. Ein Merge erfordert eine eigene Entscheidung.

### 2. Eigentümerwechsel und frühere Miteigentumsanteile speichern

- **Warum:** Bedingung zu [ADR 0001](architecture/adr/0001-canonical-accounting-model.md). Ohne sie
  darf aus dem neuen Modell keine verbindliche Abrechnung entstehen.
- **Entschieden am 26.12.2026:** Eine Abrechnung pro Einheit und Jahr. Sie geht an die Person, die
  beim Beschluss über die Abrechnung im Grundbuch steht. Diese zahlt den Nachschuss oder bekommt das
  Guthaben. Nicht gezahltes Hausgeld aus der Zeit vor dem Wechsel bleibt Schuld des Verkäufers. Keine
  getrennten Abrechnungen nach Zeitraum.
- **Zu tun:** Eigentümer je Einheit mit Datum der Grundbucheintragung speichern und jede
  Hausgeldzahlung der richtigen Person zuordnen. Miteigentumsanteile mit Gültigkeit von und bis
  speichern. Bestand übernehmen und die Vorschau mit dem richtigen Stand rechnen lassen.
- **Vor dem ersten echten Fall:** die Regeln zu Guthaben und Rückständen rechtlich prüfen lassen.
  Agenten dürfen diese Prüfung nicht selbst als erledigt eintragen.
- **Später möglich:** eine unverbindliche Aufteilung nach Tagen für Käufer und Verkäufer.
- **Fertig, wenn:** Tests einen Wechsel vor und nach dem Beschluss, Rückstände des Verkäufers und
  geänderte Anteile abdecken und Jahre ohne Wechsel centgenau gleich bleiben.

### 3. Aufbewahrung und Löschen von Belegen regeln

- **Warum:** Bedingung zu [ADR 0002](architecture/adr/0002-evidence-provenance.md).
- **Entschieden am 26.12.2026:** Belege bleiben unbegrenzt gespeichert. Löschen dürfen nur Admins.
  Die Antwort war kurz („admin, für immer“) und ist so ausgelegt.
- **Zu tun:** Löschen auf Admins beschränken. Gemeint ist nach jetzigem Verständnis der Admin der WEG
  (`ROLE_WEG_ADMIN`), vor dem Bau kurz bestätigen lassen. Heute lässt `config/packages/security.yaml`
  auch `ROLE_PROPERTY_MANAGER` Dokumente löschen.
- **Prüfen:** ob Datenschutzregeln für Belege mit Personendaten eine Löschung verlangen können.
  Mit Quelle nachschlagen, nicht aus dem Gedächtnis angeben.
- **Fertig, wenn:** nur Admins löschen können, nichts automatisch gelöscht wird, jede Löschung
  protokolliert ist und ein Beleg einer abgeschlossenen Periode nicht unbemerkt verschwinden kann.

### 4. Unzuverlässigen Migrationstest klären

- **Befund:** `tests/Quality/LocalMysqlMigrationProbeTest.php` schlug einmal bei sehr hoher
  Rechnerlast mit `replay_failed` fehl. Alle späteren Läufe waren grün. Die Ursache ist unbekannt,
  ein Zeitlimit ist nur eine Vermutung.
- **Fertig, wenn:** die Ursache nachgestellt und behoben ist. Den Test nicht abschwächen oder
  überspringen.

## Danach, für den Einsatz ab 2026

Reihenfolge vorgeschlagen, nicht entschieden.

5. **Oberfläche für Bankkonten und Bankumsätze.** Modell und Dienste sind da, eine Seite fehlt.
6. **Bisherige Zahlungen und Rechnungen nach dem Abschluss sperren.** Der Abschluss sperrt bisher nur
   die neuen Buchungen.
7. **Umstieg auf die neue Rechnung.** Erst nach 2 und 3, nur mit eigener Freigabe und mit
   centgenauem Vergleich beider Wege.
8. **Unterschiede am alten Datenbankschema angleichen.** Indexnamen, Vorgabewerte und Spaltentypen,
   dazu ein Fremdschlüssel und vier Indizes an `hga_quality_feedback`
   ([Stand](architecture/accounting-phase-2-status.md), Abschnitt „Migrationen auf MySQL“).
9. **Uhrzeiten in lokaler Zeit anzeigen.** Die Anwendung zeigt derzeit UTC.
10. **Feste Beispiel-Vorauszahlungen aus der KI-Abfrage entfernen.** `src/Service/AiQueryService.php`
    soll die gespeicherten Vorauszahlungen je Einheit und Jahr verwenden.

## Getrennt davon: `weg-knowledge` (Phase 1)

Eigenes Verzeichnis `../weg-knowledge`, Stand in dessen `docs/phase-1-status.md`.

- Das Repo hat noch **keinen einzigen Commit**, die Arbeit ist also nicht gesichert. Ein erster
  lokaler Commit braucht einen Auftrag.
- Drei Rechtsregeln warten auf eine fachliche Prüfung durch benannte Personen. Agenten dürfen diese
  Prüfung nicht selbst als erledigt eintragen.
- Release 0.1.0 und Veröffentlichung sind nicht freigegeben.

## Spätere Phasen des Masterplans

Noch nicht begonnen und nicht beauftragt. Vor jeder Phase die zugehörige ADR freigeben lassen
(0003 bis 0007 sind Entwürfe).

| Phase | Inhalt | Braucht vorher |
| --- | --- | --- |
| 3 | Dokumente erkennen und auslesen (H3.1 bis H3.4) | ADR 0006 |
| 4 | Rechnungen und Bankumsätze abgleichen (H4.1, H4.2) | Phase 3, Aufgabe 5 |
| 5 | Regeln der WEG aus Beschlüssen und Teilungserklärung (H5.1 bis H5.3) | ADR 0003 |
| 6 | `weg-knowledge` einbinden (H6.1, H6.2) | ADR 0005, Release 0.1.0 |
| 7 und 8 | Prüfung mit festen Regeln und Prüfbericht (H7.1 bis H8.2) | ADR 0004, Phasen 5 und 6 |
| 9 | Abrechnung aus dem neuen Modell erzeugen (H9.1 bis H9.3) | Aufgaben 2, 3 und 7, Phase 7 |
| 10 | Fremde Abrechnungen prüfen (H10.1 bis H10.3) | Phasen 3 und 7 |
| 11 bis 14 | Testdatensatz, Suche, Lernen aus Korrekturen, Modelltraining prüfen | Phase 10 |
