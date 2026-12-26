# Application Quality Gates — B0.1b

Die normale PHPUnit-Suite enthält keine PHPStan-Diagnose mit unabhängig
vom Analyseexit erfolgreichem Ergebnis mehr. Das bisherige Diagnosetool
bleibt unter tools/diagnostics/PHPStanFixTest.php explizit verfügbar:

```sh
composer diagnose-phpstan
```

Es ist bewusst kein Quality-Gate und darf nicht als Analysefreigabe gelten.
Es nutzt nun denselben PHP-Interpreter wie PHPUnit statt eines unkontrollierten
Composer/PATH-Unterprozesses. Keine externen Provideraufrufe.

Der echte Runner:

```sh
# Nach composer install bei einem frischen Checkout mit Node.js 22
PUPPETEER_SKIP_DOWNLOAD=true npm ci
npm run build
/opt/homebrew/opt/php@8.4/bin/php bin/check-quality.php
# oder mit passendem PHP >=8.4.1 im PATH:
composer quality-gate
```

Er führt PHPUnit, vollständiges PHPStan und Style-Dry-Run nacheinander aus,
übernimmt jeden Fehlerexit und stoppt am ersten Fehler. PHPStan --debug und
CS-Fixer --sequential benötigen keine lokalen Worker-Sockets. Keine zusätzlichen
Ignore-Regeln. Vier synthetische Prozessfälle prüfen die Fehlerweitergabe und
dass spätere Gates nach einem Fehler nicht ausgeführt werden.

.github/workflows/quality.yml enthält den getrennten Prüfjob mit read-only
Repositoryberechtigung, PHP8.4 und Composer-Installation ohne Anwendungshooks.
Kein Deployment, DB-Migration, AI-Aufruf oder Produktionssecret im Prüfjob.
Der erste GitHub-Lauf scheiterte beim Rendern der Vorschau, weil in einem
frischen Checkout public/build/entrypoints.json fehlt. Der Job baut deshalb
nach Composer die Assets mit Node.js 22. Das lokale npm-Paket ux-turbo liegt
im Composer-Verzeichnis. Die generierten Dateien bleiben außerhalb von Git.

Die JSON-Annotationen von AiQueryResponse, Dokument und HgaQualityFeedback
beschreiben die vorhandenen offenen Legacy-Payloads mit array-key/mixed.
Sie ersetzen weder Schema-Validation noch das spätere Canonical-Modell und
ändern keine ORM-Spalten oder Werte. Ein synthetischer Roundtrip-Test prüft
unveränderte Getter-/Settersemantik einschließlich null.

## Reparierte tatsächliche Verträge

Der PDF-Renderer bekommt seinen Footer jetzt explizit statt durch Zugriff auf
ein undefiniertes $data. Um die Strangler-Parität zu erhalten, bleibt der
bisherige leere Metadaten-Fallback bytegleich; dies ist keine Einführung eines
neuen Jahres-/Einheitsfooters. Ein Prozess-Fake prüft den tatsächlich übergebenen
Environment-Wert und unveränderte Reportdaten ohne Chrome/Provider.

Der AI-Kontext verwendet getNummer/getMiteigentumsanteile statt nicht vorhandener
Getter. Ein Mappingtest hält unbekannte Werte als null; dies ersetzt weder
Tenant-Absicherung noch die noch offene B0.4-Providerprüfung.

Beim vorhandenen Trainingsexport wird Verbosity am OutputInterface geprüft.
Das bislang überzählige SymfonyStyle-comment-Argument konnte die JSONL-Ausgabe
mit Kommentaren vermischen; normale Ausgabe enthält jetzt nur Datensätze.
Verbose-Diagnostik bleibt verfügbar. Nur synthetische Mockfälle wurden ausgeführt;
kein reales Kundenexport, Training oder Datenbankmarkierung.

Legacy-Provider-/Parser-Arrayverträge beschreiben offene Payloads ausdrücklich
ohne Schema-Validierung. Drei Offline-Konfigurationstests sichern ab, dass ein
deaktivierter Claude-Provider bzw. ein fehlender API-Key keine HTTP-Anfrage
auslöst. Provider-/Modellkonfiguration und Extraktionsverhalten unverändert.
Zwei veraltete Ignore-Patterns zur nicht mehr vorhandenen
ZahlungskategorieNewFixtures wurden entfernt, keine Unterdrückung ergänzt.

AI-Query-Verträge unterscheiden Success/Error und dokumentieren Zahlungslisten
und Aggregate. Nullable Legacywerte und Kontensortierung sind synthetisch
geprüft. Das Diagnosekommando app:test-ai-query zeigt den vorhandenen Provider
statt eines nicht gelieferten context_size; zwei Mock-Tests prüfen beide Exits.
Der deprecated Wrapper bleibt erhalten, das Kommando ruft direkt den bisherigen
Ollama-Pfad auf. Kein Providerrequest und keine DB-Schreiboperation im Test.
Nicht WEG-begrenzter Kontext und feste Beispiel-Vorauszahlungen bleiben offene
Legacy-Befunde, keine Grundlage für Canonical-Fakten.

Legacy-HGA-Checkverträge präzisiert. Separate B0.4-Absicherung entfernt volle
Prompts/Antworten und Exceptiontexte/Traces aus HgaQualityCheckService-Logs.
Drei synthetische Provider-/Fehlerfälle prüfen minimale Betriebsmetadaten und
unveränderte Rückgaben ohne Requests. Keine fachliche Heuristik verändert;
Legacy-AI-Gesamtstatus ist weiterhin kein Canonical-Auditergebnis.

CSV-Transaktions-/Preview-Shapes dokumentiert. Leere CSVs werden vor Datumsauswertung
abgewiesen; fehlende Importoptionen bleiben new-only ohne undefined Offset.
Vier synthetische Tests prüfen Preview, leere Eingaben und Import-all mit ORM-Mocks.
Normaler Importlog enthält keine Partnernamen oder Beträge mehr. Keine echten
Bankdaten/DB-Writes, kein Canonical-Import und keine Änderung der Vorzeichen.

Ollama-Legacy-Arrayverträge dokumentiert. Vier Offlinefälle sichern den
deaktivierten Service für Query, Rechnung, Quality und Kategorisierung ohne
HTTP-/Availability-Request ab. Vier weitere Fälle prüfen bestehende JSON-/Markdown-
und Text-Fallbacks sowie minimale Fehlerlogs beider Provider. Keine Response-Snippets
im JSON-Fehlerlog; Feld-Schema-Validierung bleibt offen.

Report-Speichergrenzen und Vermögens-Breakdowns sind korrekt als Legacy-Verträge
beschrieben. Numerische JSON-Jahresschlüssel, Vorzeichen und fehlende gegenüber
Nullsalden sind synthetisch charakterisiert. Keine Berechnungs-/Queryänderung.

Legacy-Kategorisierung korrigiert: isActive-Queryfeld, expliziter Float nur im
AI-Kontext und DECIMAL-String für gespeicherte Confidence. Feldschema prüft
Kostenkonto/Reasoning als Strings und Confidence in [0,1]; zusätzliche Felder
werden nicht kopiert. 19 synthetische Fälle prüfen Betrag-/Payloadgrenzen und
den öffentlichen Legacy-Flow ohne Provider/DB. Keine Canonical-Bestätigung;
andere AI-Outputs bleiben separat zu validieren.

Upload-Typprüfung, redundante Namenvergleich-/Heizungszweige und Listenreindexierung
bereinigt; acht weitere synthetische Fälle sichern HTTP-400/CSRF, beide Score-
Implementierungen und bisherigen Heizungslookup ab. Im Zwischenstand blieben
Konstruktorparameter zunächst erhalten, ihre ungenutzten Properties nicht;
abschließende Parameter-/DI-Bereinigung und Helferprüfung sind unten dokumentiert.

## Vollständiges lokales Gate

Nach repositoryweiter Aufrufsuche vier unerreichbare private Helfer und nur deren
exklusive Unterhelfer entfernt. Aktive Report-/Import-/Querypfade unverändert;
Originale im Git-Bestand wiederherstellbar. Unverwendete interne DI-Abhängigkeiten
bereinigt und direkten Testkonstruktor angepasst. Symfony-Containerlint im
test-Environment erfolgreich, ohne DB oder Provider. Kein Endpoint entfernt.

Elf Bestandsdateien separat formatiert. Historische Migrationen: Kommentare und
gleichwertige SQL-Stringquotes, SQL-Inhalte vor/nach identisch geprüft. Keine
Migrationsausführung. Manuelle AI-Skripte nicht ausgeführt.

Vollständiger bin/check-quality.php-Lauf mit PHP 8.4.4: Exit 0,
95 PHPUnit-Tests/349 Assertions, Gesamt-PHPStan 0 Fehler, Style-Dry-Run
0 von 179 Dateien mit Änderungen. git diff --check grün. Keine neue Ignore-Regel.
B0.2–B0.4 und Phase-2-Integration bleiben separat offen; Hosted CI nicht behauptet.

B0.2-Teilfortschritt: Offline-Migrationsinventur und tatsächliche DBAL-
Verbindungsverweigerung durch zwei neue Prozessfälle geprüft. Tooldatei explizit
in PHPStan aufgenommen. Aktueller Stand: 97 Tests/364 Assertions, vollständige
Analyse ohne Fehler und Style-Dry-Run 0/181. Keine MySQL-Upgradeprüfung daraus
ableiten; Details in accounting-migration-baseline.md.
