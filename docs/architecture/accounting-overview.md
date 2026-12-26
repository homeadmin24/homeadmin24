# Buchungsmodell im Überblick (Phase 2)

Stand 25.12.2026, lokal, noch nicht ausgerollt. Einzelheiten und Nachweise stehen im
[Arbeitsstand](accounting-phase-2-status.md), die Entscheidungen in den [ADRs](adr/README.md).

Das neue Modell liegt neben den bisherigen Zahlungen und Rechnungen. Die verschickten
Hausgeldabrechnungen entstehen weiter mit der bestehenden HGA. Das neue Modell liefert bisher nur
eine Vorschau mit dem Hinweis „Accounting-Entwurf“.

## Datenmodell

| Tabelle | Inhalt |
| --- | --- |
| `accounting_period`, `accounting_period_status_change` | Abrechnungsjahr einer WEG mit Status `open`, `reconciliation`, `ready`, `closed` und dem Grund jedes Wechsels |
| `accounting_entry`, `accounting_entry_revision` | Buchung in ganzen Cent mit Art und Prüfstatus; jede Änderung bleibt als Fassung erhalten |
| `legacy_source_mapping` | Aus welcher Zahlung oder Rechnung eine Buchung stammt, mit Prüfsumme der Quelle |
| `accounting_entry_invoice_link` | Welche Rechnung zu welcher Buchung gehört und mit welchem Betrag |
| `document_version`, `evidence_reference`, `accounting_entry_evidence` | Unveränderliche Dokumentfassung und der Nachweis je Feld (Betrag, Datum) |
| `bank_account`, `bank_transaction`, `accounting_entry_payment_allocation` | Bankkonto, Umsatz und bestätigte Zuordnung zu Buchungen |
| `legacy_backfill_batch`, `legacy_backfill_batch_item` | Fortschritt einer Übernahme in Schritten |
| `accounting_hga_input_snapshot` | Eingabeversion: alle Daten, aus denen eine Vorschau entsteht, unveränderlich mit Prüfsumme |

Kosten stehen positiv in der Buchung, wenn Geld abfließt. Einnahmen, Rücklagen und Umbuchungen
behalten das Vorzeichen der Bank. Alles ist einer WEG zugeordnet, der Zugriff läuft über
`weg_membership`.

## Vom Zahlungseingang zur Vorschau

1. Zahlungen und Rechnungen brauchen eine WEG-Zuordnung (`app:legacy-weg:assign`).
2. `/abrechnungsperioden` legt das Jahr an. `/abrechnungsperioden/{id}/buchungen` übernimmt
   Zahlungen als Vorschlag, hält Nachweise fest und bestätigt Buchungen. Jeden Schritt startet ein
   Mensch, eine Wiederholung zählt nichts doppelt.
3. Ändert sich eine Zahlung nach der Übernahme, meldet die Periode das. Die Buchung wird
   aktualisiert und muss neu geprüft werden.
4. `/abrechnungsperioden/{id}/vorschau` friert die Buchungen und Stammdaten als Eingabeversion ein
   (`HgaInputVersionBuilder`). Fehlt eine nötige Buchung oder hat sich ihre Zahlung geändert, wird
   nichts gespeichert und die Seite nennt die Zahlungen. Unbestätigte Buchungen sind erlaubt, die
   offenen Punkte stehen dann bei der Version.
5. `CanonicalHgaReportService` rechnet daraus die Abrechnungen für Eigentümer und Mieter, ohne auf
   die laufenden Daten zuzugreifen. Anteile werden als exakte Brüche addiert, jeder gedruckte Betrag
   wird einmal gerundet.
6. Ein Abschluss (`closed`) ist nur ohne offene Punkte möglich und endgültig.

## Einspielen und Rückfall

- Vorher sichern (`bin/backup_db.sh`), dann `doctrine:migrations:migrate`. Die Migrationen legen neue
  Tabellen an und lassen vorhandene Daten unverändert.
- Es gibt bewusst kein `down`. MySQL schreibt Tabellenänderungen sofort fest, ein Abbruch in der Mitte
  wird nicht automatisch zurückgenommen. Dann Ursache beheben oder die Sicherung einspielen.
- Fachlicher Rückfall: das neue Modell nicht benutzen. Die bestehende HGA liest die neuen Tabellen
  nicht. Die Tabellen bleiben stehen, damit Prüfungen und Fassungen nicht verloren gehen.
- Eine falsche Buchung wird zurückgewiesen, nicht gelöscht. Eine Eingabeversion wird nie geändert,
  sondern durch eine neue ergänzt.

## Offene Funktionen

Die Aufgabenliste mit Regeln und Abnahme steht in [Offene Aufgaben](../open-tasks.md).

- Eigentümerwechsel und frühere Miteigentumsanteile werden nicht gespeichert (Bedingung zu ADR 0001).
  Die Regel für den Wechsel ist seit dem 26.12.2026 entschieden, aber nicht umgesetzt.
- Belege bleiben unbegrenzt und nur Admins dürfen sie löschen (entschieden am 26.12.2026). Das ist noch
  nicht umgesetzt (Bedingung zu ADR 0002).
- Bankkonten, Bankumsätze und die schrittweise Übernahme haben noch keine Oberfläche.
- Der Abschluss sperrt die Buchungen, nicht die bisherigen Zahlungen und Rechnungen.
- Die Freigabe der neuen Rechnung und die fachlichen Entscheidungen stehen im
  [Arbeitsstand](accounting-phase-2-status.md) unter „Noch offen für die Abnahme von Phase 2“.
- Beschlüsse, automatische Prüfregeln und Wissensquellen folgen in Phase 3 und später.
