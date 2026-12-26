# Canonical Value Contracts — H2.0a

Stand 2026-10-12. Additive, noch nicht in produktive HGA-/Importpfade eingebunden.
Keine DB-Migration, kein Backfill und keine Änderung bestehender Geldfelder.

## Money

Unveränderlicher EUR-Wert in Integer-Cents auf der vorhandenen 64-bit-PHP-Runtime.
Grenze: ±9.999.999.999.999.999,99 EUR, entsprechend dem Knowledge-Geldvertrag.
Canonical-Eingaben sind ausschließlich Strings mit genau zwei Dezimalstellen,
ohne Tausenderzeichen, führende Nullen, negative Null, Währungszeichen oder
Whitespace. Float, Integer, null, Exponentialnotation und zusätzliche Stellen
werden abgewiesen. Unknown ist kein Money(0); optionaler Wert bleibt separat null.

Der ausdrücklich gewählte deutsche Parser akzeptiert zum Beispiel 2.380,40
oder 2380,40; er rät keine Locale, ergänzt keine Stellen und trimmt keine
Währungssymbole. Minor-Unit-Eingabe verlangt echte Integer, auch bei Aufruf
aus nicht-strikten PHP-Dateien. Addition, Subtraktion und Negation bleiben
exakt; Bereichsüberschreitung wirft OverflowException.

JSON: amount als kanonischer String, currency immer EUR.
Keine impliziten anderen Währungen, Multiplikation mit Float oder neue Rundungsengine.

## Ratio

Unveränderlicher nichtnegativer Zähler und positiver Nenner als Integer,
jeweils maximal 999999999999999999. Normalisierung über ganzzahligen ggT;
0/n wird 0/1. JSON verwendet Strings, damit große Werte nicht in JavaScript
an Genauigkeit verlieren. Zähler über Nenner ist mathematisch erlaubt; ob
ein bestimmter Verteilungsschlüssel höchstens 1 sein muss, entscheidet der
fachliche Adapter später. Keine Annahme eines festen MEA-Nenners.

## Reviewstatus

proposed, confirmed, rejected, superseded. Nur confirmed ist authoritative.
Legacy-ausstehend ist ausdrücklich kein gültiger Reviewstatus. Dieses Enum
implementiert noch keinen Bestätigungsworkflow und beweist keine menschliche
Prüfung; Autor/Zeit/Grund folgen in späteren Entities/Lifecycle-Tickets.

## Explizite Legacy-Vorzeichen

LegacyPaymentAmount.bankMovement erhält das Bankvorzeichen.
costFromBankMovement negiert einen explizit als Kostenbewegung zugeordneten
Wert: -100,00 Bankausgang wird +100,00 Kosten; +20,00 Erstattung wird -20,00
Kosten. Kein abs(), kein Erfinden einer WEG, Kategorie oder Bestätigung.
Dies folgt der charakterisierten Kostenlogik des Bestands, wird aber nicht
automatisch auf alle Zahlungstypen angewendet. Vor Import muss der Aufrufer
die Vorgangsart und Herkunft bestätigen; ein DECIMAL-Wert muss am Adapter
ausdrücklich kanonisch vorliegen.

## Prüfungen und Grenzen

- Bestehende HGA-Unit-Testbaseline repariert, nur Testcode geändert.
- Gesamte PHPUnit-Suite: 34 Tests, 97 Assertions erfolgreich.
- Neue Value-/Testteilmenge mit phpstan-accounting.neon Level 6 ohne Ignores grün.
- Stylecheck der neuen Value-/Testdateien und reparierten Distributiontests grün.
- Value-Klassen aus Service-Autodiscovery ausgeschlossen; keine Entityzuordnung nötig.
- Gesamt-PHPStan noch rot: 119 Dateimeldungen und zwei veraltete Ignore-Patterns.
  Der neue Teilmengentest ersetzt das Gesamtgate ausdrücklich nicht.

PHPStan ohne Worker-Socket/Freigabeanfrage:

```sh
/opt/homebrew/opt/php@8.4/bin/php vendor/bin/phpstan analyse --configuration=phpstan-accounting.neon --no-progress --debug
```

Keine Provideraufrufe, Kundendaten, Secrets oder Migrationen hinzugefügt.
H2.0b/H2.1 benötigen vorher die im Phase-2-Plan benannten Zugriffs- und
Migrationsvoraussetzungen; dieses Ticket aktiviert keine neuen Reads.
