# Phase 2 — Arbeitsstand

Kurzer Einstieg: [Buchungsmodell im Überblick](accounting-overview.md).

Beginn durch Nutzer freigegeben. Selbstständige kleine Tickets, kein Push,
kein Commit und keine produktiven Migrationen/Backfills ausgeführt.

## Erledigte Teilaufgaben

B0.1a: DistributionServiceTest verwendet den aktuellen EntityManager-Konstruktor
und DBAL-Mocks. Alte HGA-Validierungsfälle bleiben bestehen. Neue synthetische
Charakterisierungen prüfen 02*-DB-Brüche, 06*-Anteile, fehlende/ungültige Werte
und die Einheitsvoraussetzung für 04*. Berechnungsservice unverändert.

H2.0a: [Money, Ratio, Reviewstatus und expliziter Legacy-Vorzeichenadapter](accounting-value-contracts.md)
implementiert und isoliert geprüft. Kein Wiring in die produktive Abrechnung.

B0.1b lokal geprüft: [ehrlicher Quality-Runner und getrennte CI](application-quality-gates.md)
implementiert; Diagnosetool aus normaler PHPUnit-Suite verschoben, nicht gelöscht.
Vier Prozessfälle prüfen Fehlerexits. Legacy-JSON-Annotationen für drei Entities
mit Roundtriptest ergänzt. Der vollständige lokale Quality-Runner ist nach H2.1a
grün: 202 Tests, 822 Assertions, PHPStan ohne Fehler,
Style-Dry-Run ohne Korrekturen. Hosted CI ist ohne Push nicht ausgeführt.

B0.3 lokal abgeschlossen: WEG-Mitgliedschaft, explizite Legacy-Zuordnung,
tenantgebundene HGA-/AI- und Importpfade sowie Negativtests für zwei WEGs sind
implementiert. Der MySQL-Probe hat die additiven Tabellen und synthetischen
Zuordnungen geprüft. Kein Backfill, produktiver Migrationslauf, Commit oder Push.

## Nicht erledigt

- B0.1b Hosted CI: kein Push/Remote-Prüflauf; lokales vollständiges Gate grün,
  keine neue Analyseunterdrückung.
- Die definierten B0.4 Import-/Provider-Hardening-Kriterien und H2.0b Mapping-/
  Tenant-Grundlagen sind lokal geprüft. Zusätzliche Legacy-Fehlerpfade und
  Altbestandsinventuren bleiben als getrennte Arbeiten offen.
- H2.4b, H2.5a und H2.5b sind weiter unten mit ihren synthetischen Nachweisen
  dokumentiert. H2.6 Vergleichsbetrieb und produktive Aktivierung bleiben
  separate, noch nicht ausgeführte Arbeiten.

B0.2 ist lokal abgeschlossen: [vollständiger MySQL-/ORM-Vergleich,
Korrekturmigration und drei synthetische Upgradepfade](accounting-migration-baseline.md)
sind nachgewiesen. Die installierte Datenbank wurde nur lesend auf Struktur
und Migrationsmetadaten geprüft. Kein produktiver Migrationslauf, Commit oder
Push. Der spätere Deploy der Korrekturmigration bleibt separat.

## Freigegebene WEG-Zugriffsrichtung

Die explizite Benutzer↔WEG-Mitgliedschaft wurde mit „ok“ freigegeben.
Der isolierte Domain-Zugriffskontrakt ist implementiert: persistierte
Benutzer-/WEG-Identitäten müssen exakt zur aktiven Mitgliedschaft passen;
inaktive Benutzer und fehlende Mitgliedschaften werden abgewiesen.
Globale Rollen einschließlich Superadmin umgehen diesen Vertrag nicht.
Ein Superadmin-Bypass bleibt ohne gesonderte Entscheidung deaktiviert.

Vorläufige Accounting-Rollenmatrix innerhalb einer Mitgliedschaft:
viewer/property_manager lesen; accountant/admin lesen und schreiben.
Keine Vergabe-/Delegationsrechte daraus ableiten. Der Snapshot ist kein
Client-Token und darf später nur aus vertrauenswürdigem serverseitigem
Membership-Lookup stammen. Persistenz, Voter und erste Controller-Grenzen
sind inzwischen umgesetzt. Die additive Migration wurde ausschließlich im
isolierten synthetischen MySQL-Schema geprüft; Mitgliedschaften und
Legacy-Zuordnungen wurden nicht automatisch vergeben.

Domain-Zugriff bei Einführung mit 38 PHPUnit-Tests, 115 Assertions geprüft;
Accounting-PHPStan ohne Ignores im Einzelprozess grün.

Vorschlag für neue Canonical-Pfade: explizite User↔WEG-Mitgliedschaft,
Rollen pro Mitgliedschaft und standardmäßig verweigerter Zugriff ohne
Mitgliedschaft. Kein automatischer Zugriff aller ROLE_WEG_ADMIN-Benutzer auf
alle WEGs. Superadmin-Ausnahme muss ausdrücklich entschieden und auditiert
werden. Keine automatischen Mitgliedschaften aus Bestandsrollen ableiten.

Die Mitgliedschaftsrichtung ist freigegeben. Änderungen der Bestandsberechtigungen
und Onboarding sowie eine Superadmin-Ausnahme erfolgen nicht implizit.

## Vertragsreparaturen in B0.1b

- PDF-Renderer: Footer erhält einen ausdrücklichen Stringparameter statt
  eines undefinierten $data. Der bisherige Fallback „Hausgeldabrechnung  -“
  bleibt bytegleich. Prozess-Fake prüft den tatsächlich übergebenen Footer,
  unveränderten Twig-Input und Rückgabe ohne Chrome-/Netzwerkaufruf.
- AI-Kontext: bestehende Einheitsnummer/MEA-Getter statt nicht vorhandener
  Methoden; Mappingtest ohne Provider, unbekannte Werte bleiben null.
- Bestehender Trainingsexport: Verbosity über OutputInterface prüfen statt
  eines nicht unterstützten zweiten SymfonyStyle-comment-Arguments. Zwei
  synthetische Commandtests prüfen sauberes JSONL und optionale Diagnostik,
  ohne Datensätze als genutzt zu markieren. Kein reales Export/Training.
- Typverträge für Exportlisten und zwei Repository-Rückgaben ergänzt;
  keine Abfrage-/DB-Semantik verändert.

- Legacy-Provider-/Parser-Arrayverträge dokumentiert. Offene JSON-Payloads sind
  ausdrücklich keine validierten Canonical-Schemas. Drei Offline-Testfälle
  sichern ab, dass deaktivierter Claude-Zugriff bzw. fehlender API-Key keinen
  HTTP-Request auslösen. Keine Modell-/Preis-/Providerkonfiguration geändert.
- Zwei veraltete PHPStan-Unterdrückungen für die nicht mehr vorhandene
  ZahlungskategorieNewFixtures entfernt; keine neue Unterdrückung hinzugefügt.

- AI-Query-Verträge für Success/Error, Zahlungslisten, Kostenaggregate und
  Konten-Mapping präzisiert; keine Berechnungen oder DB-Abfragen geändert.
  Ein synthetischer Mappingtest prüft Sortierung und nullable Kontendaten.
- app:test-ai-query liest keinen nicht vorhandenen context_size mehr, sondern
  zeigt den tatsächlich zurückgegebenen Provider. Der Aufruf verwendet direkt
  answerWithOllama statt des gleichwertigen deprecated Wrappers; Wrapper bleibt
  erhalten. Zwei Mock-Commandtests prüfen Erfolg und Fehler ohne AI/DB.

Die vollständige Analyse ist lokal fehlerfrei. Keine neue Ignore-Regel,
keine produktive Migration, kein PDF-Baseline-Overwrite und kein Provideraufruf.

Bekannte Legacy-Lücken bleiben sichtbar: hart kodierte Beispiel-Vorauszahlungen
dürfen nicht ins Canonical-Modell übernommen werden. Array-Annotationen beheben
diese fachliche Lücke nicht.

## H2.0b — Mapping- und Tenant-Grundgerüst

Die explizite `App\Entity\Accounting`-Attributzuordnung ist vor dem breiteren
Legacy-Mapping registriert; vorhandene Entities bleiben an ihrem bisherigen Ort.
Ein Kerneltest entdeckt alle Doctrine-Entities im bestehenden Entity-Verzeichnis,
prüft die Accounting-Mapping-Registrierung, löst `WegMembershipAccess` aus dem
Container auf und bestätigt, dass Entities keine autowired Services sind.
Bestehende Domain-/Controller-Negativtests weisen fehlende und fremde WEG-
Mitgliedschaften ab. Der Test läuft mit SQLite-Memory-Konfiguration, liest nur
Doctrine-Metadaten und öffnet keine Datenbankverbindung. H2.1a ergänzt inzwischen
die erste kanonische Entity; H2.1b ergänzt den Statusaudit- und Resolververtrag.

## H2.1a — AccountingPeriod

`AccountingPeriod` liegt unter `App\Entity\Accounting` und wird über die
explizite ORM-Zuordnung entdeckt. Sie hält WEG, inklusive Kalendergrenzen,
Status, Sperrzeitpunkt, Erstellungszeit und Revision; Zeitraumgrenzen werden
auf Tageswerte normalisiert und rückwärts laufende Bereiche abgewiesen.
`AccountingPeriodRepository::createNonOverlapping()` sperrt die persistierte
WEG-Zeile innerhalb einer Transaktion, prüft danach tenantgebunden inklusive
Grenzüberschneidungen und speichert nur konfliktfreie Zeiträume. Offline-Tests
prüfen zwei Jahre derselben WEG, gleiche Kalendergrenzen in zwei WEGs,
Überlappung und Sperrreihenfolge.

Die additive Migration
[`Version20261017_H21AccountingPeriod`](../../migrations/Version20261017_H21AccountingPeriod.php)
ergänzt die neue Tabelle mit Pflicht-WEG-FK, Zeitraum-Unique-Key und Suchindex.
Offline-Planung erhält historische Zahlung/Jahr-Felder; der isolierte MySQL-
Replay hat vier synthetische Perioden (2024, 2025, 29.02.2024 und dieselbe
2024-Periode in einer zweiten WEG) angelegt und FK/Indexstruktur geprüft.
Kein Backfill oder produktiver Migrationslauf. Die Parallelitätsgarantie beruht
auf der MySQL-Zeilensperre der WEG; der Repositorytest prüft, dass Sperre und
Transaktion vor der Überschneidungsabfrage erfolgen.

## B0.4 — begrenzte Log-Absicherung

HgaQualityCheckService loggt keinen vollständigen Prompt, Eigentümer-/Einheitsdaten,
AI-Antworten, Exception-Text oder Stacktrace mehr. Betriebsmetadaten bleiben
(Provider, Promptlänge, Antwort empfangen, Exceptionklasse). Drei synthetische
Mockfälle prüfen beide Providerpfade und den Fehlerfall; keine externen Requests.
Unveränderte Rückgabe der Analyse und bestehender Critical-Status bei fehlenden
Zahlungen sind geprüft. Keine fachlichen Heuristiken oder Statusregeln geändert.

Die Typverträge der bestehenden Checks sind dokumentiert. Dies ist weder die neue
Audit Engine noch die erforderliche Schema-Validierung. Insbesondere verändert die
Legacy-KI weiterhin den Gesamtstatus; diese Architekturabweichung bleibt für die
Strangler-Migration offen. Die Bestands-Import-, CSRF-, Tenant-, AI-Off- und
Log-Schutzmaßnahmen sind unten einzeln belegt; weitere Legacy-Fehlerpfade und
Audit-Engine-Arbeit bleiben offen.

## Legacy-CSV-Vertrag und begrenzte Import-Absicherung

Der allgemeine Dokument-Upload akzeptiert vor dem Verschieben nur die fünf
Formularkategorien unter `data/dokumente` und verweigert Kategorie-Symlinks.
Download und Löschen lösen gespeicherte relative Pfade nur innerhalb dieses
Verzeichnisses auf; Traversal, absolute Pfade und Symlinks zu fremden Dateien
werden abgewiesen. Die Prüfung beim Löschen erfolgt vor jeder DB-Mutation.
Synthetische Pfad- und Controllertests sichern das ab. Alte HGA-Dateien im
Dokumentverzeichnis bleiben erreichbar. CSV-Import, vorhandene PDF-Parser,
DocIntel-Debug und der Parser-Testbefehl lösen den Pfad inzwischen ebenfalls
über `DocumentStoragePath` auf. Die frühere Entity-Methode bleibt ohne interne
Aufrufer für Bestandskompatibilität bestehen. Drei Offline-Parserfälle prüfen
Abweisung vor Textextraktion und Provider-/Render-Aufruf. Eine echte DB-/PDF-
Integration und Altbestandsinventur der gespeicherten Pfade steht noch aus.

Der CSV-Import bindet den Formular-Dateinamen an den unmittelbar zuvor in
derselben Sitzung geprüften Upload. Ein Pfad-Locator akzeptiert nur reguläre
`.csv`-Dateien direkt im Bank-Statement-Verzeichnis, verweigert Traversal und
Symlinks. Ein gespeicherter SHA-256-Wert erkennt eine Änderung nach der
Vorschau; Dateiname und Metadaten werden vor dem ersten Persist geprüft.
Upload/Import erfordern nun ACCOUNTANT/WEG_ADMIN/SUPER_ADMIN als globale
Mindestrolle, die normale Fehlerantwort enthält keine Exception-Details.
Synthetische Pfadtests prüfen gültige Datei, Traversal, Symlink, unbekannte
Datei, Unterpfad und falsche Erweiterung. Ein Controllertest prüft, dass ein
abweichender Sitzungs-Dateiname vor DB-Schreibzugriff abgewiesen wird.
Der bisherige HGA-Pfad bleibt unberührt. Diese ursprünglichen Pfad- und
CSRF-Prüfungen deckten die WEG-Mitgliedschaft noch nicht ab; B0.3 ergänzt sie
inzwischen für Upload, Vorschau und Import. Zusätzliche Datenbank-/PDF-
Integrationsprüfungen und die Altbestandsinventur bleiben offen.

BankStatementParsingService dokumentiert vollständige Transaktions-/Preview-Shapes.
Legacy-Floatbeträge bleiben unverändert; keine automatische Canonical-Übernahme.
Leere/ohne verarbeitbare Zeilen eingelesene CSVs werden vor Datumsaggregation und
Schreiboperationen verständlich abgewiesen. Fehlender import_mode bleibt explizit
new-only statt eines undefinierten Arrayzugriffs. CSV-Escapeparameter ist mit dem
bisherigen Default explizit gesetzt, kein neues Dialektverhalten.

Vier synthetische Tests prüfen Preview-Beträge/Vorzeichen/Datum/Duplikate, leere
Preview und Import ohne Optionen sowie Import-all mit ausschließlich ORM-Mocks.
Keine reale DB oder Bankdaten. Normaler Importlog enthält keine Partnernamen,
Transaktionsbeträge oder Exceptiontexte mehr. Erfolgsfall prüft Log-Minimierung
und unveränderte Importzählung. Zwei weitere synthetische Tests prüfen nun
Persist- und Flush-Fehler: Exceptiontexte, Partner und Bankwerte erscheinen
nicht im Log; ein Flush-Fehler wird weiterhin durchgereicht. Legacy-Verhalten
bei Persist-Fehlern bleibt sichtbar: einzelne fehlgeschlagene Zahlungen werden
protokolliert und übersprungen, nicht als erfolgreich gezählt. Ein neuer
Canonical-Import muss diese Teilergebnisse ausdrücklich melden statt sie still
als vollständige Buchhaltung zu übernehmen. Seit B0.3 verlangt der Upload/Import
zusätzlich eine explizite WEG-Mitgliedschaft und schreibt importierte
Zahlungszuordnungen transaktional. Der gemeinsame Provider-Off-Vertrag wird
weiter unten für Claude, DocIntel und Ollama offline beschrieben und geprüft.

## Legacy-Provider-Off und JSON-Logschutz

Der gemeinsame `AI_ENABLED=false`-Schalter wird nun zusätzlich in Claude und
DocIntel verdrahtet; selbst aktivierte einzelne Provider sind dann nicht
verfügbar und senden keine Requests. Ollama war bereits an diesen Schalter
gebunden. Direkte Testkonstruktionen ohne Container behalten ihren bisherigen
Default; der produktive Container setzt den globalen Schalter explizit.
Claude-Transportfehler loggen nur Exceptionklasse und Modellkennung; weder
Providerantwort noch Exceptiontext, API-Key-Länge oder verkettete Ausnahme
werden an den normalen Fehlerpfad weitergereicht. Synthetische Offline-Tests
prüfen das Verhalten ohne Netzwerkzugriff. Dies ist noch kein vollständiger
Provider-/Datenschutzreview und keine Schema-Validierung von LLM-Outputs.

DocIntelProvider loggt bei Transportfehlern nur die Exceptionklasse und bei
unerwarteter Antwort nur deren Typ; Transportausnahmen mit möglichem
Dokumentinhalt werden nicht als Previous-Exception weitergereicht. Die bisher
protokollierte Providerantwort, Exceptionnachricht und Service-URL entfallen.
Offline-Tests prüfen
deaktivierten Provider ohne Request sowie beide Fehlerpfade mit synthetischem
vertraulichem Testinhalt.

Die beiden Dokument-Debug-Routen führen bei GET keine Provider-/Render-Aufrufe
mehr aus. HGA-Debug zeigt weiterhin den Prompt und bietet ein POST-Formular für
die vollständige Prüfung; DocIntel-Debug liefert bei GET einen CSRF-Token und
führt die Extraktion ausschließlich bei gültigem POST aus. Beide Debug-Routen
erfordern jetzt ACCOUNTANT/WEG_ADMIN/SUPER_ADMIN als globale Mindestrolle.
Synthetische Controllertests prüfen den alten `GET ?full=1` und ungültige
POST-Tokens ohne KI-/Render-Aufruf sowie gültige POST-Aufrufe mit Mockdiensten.
Die WEG-spezifische Berechtigung wird für Dokumentrouten inzwischen über den
Dokument-WEG-Voter geprüft; Qualitätsfeedback sucht Einheiten innerhalb dieser WEG.

HGA-Qualitätsprüfung und Feedback-POST verlangen nun denselben CSRF-Token;
die beiden Bestandsansichten übergeben ihn an den Stimulus-Controller. Die
Dokumentliste zeigt die KI-Schaltflächen nur für globale ACCOUNTANT-Rechte.
Antwortkörper werden nicht mehr in die Browserkonsole geloggt. Fehlerantworten
enthalten keine rohen Exceptiontexte. Der Feedback-Lookup verwendet nun
Einheitsnummer **und** WEG des Dokuments; ohne WEG/Nummer/Jahr erfolgt kein
Schreiben. Ein synthetischer Test bestätigt die WEG-Bedingung und dass fehlendes
CSRF vor Datenbank-/Providerzugriff blockiert. Die Legacy-KI lädt Feedback für
ihre Prompts jetzt nur über die WEG des Dokuments; ohne WEG wird kein Feedback
beigemischt. Das ersetzt weiterhin keine Benutzer↔WEG-Zugriffsprüfung.

Ollama-Arrayverträge für Kontext, Optionen, Historik, Korrekturen und Kategorien
sind dokumentiert, keine Modell-/Providerkonfiguration geändert. Vier Offlinefälle
prüfen: deaktivierte Query, Rechnungsextraktion, Qualitätsanalyse und
Kategorisierung senden auch keinen Availability-Request.
Bei aktivem Ollama zeigen zwei weitere HTTP-Fake-Tests, dass Availability-
und Generierungsfehler weder URL noch Exceptiontext loggen; die technische
Exceptionklasse bleibt erhalten. Generierungsfehler reichen keine sensitive
Transportausnahme weiter. Auch der seltene Few-shot-Ladefehler loggt nur noch
die Exceptionklasse. Keine echten Providerrequests.

AiQueryService loggt weder den Fragetext noch Beispielsummen aus dem Kontext;
der Fehlerpfad zeigt nur Provider und Exceptionklasse. Antworten an den
anfragenden Client enthalten bei Providerfehlern eine neutrale Meldung,
einschließlich des Vergleichsmodus. Synthetische Provider-Fakes prüfen dies.
Neue AI-Antworten werden mit einer expliziten WEG-Verknüpfung gespeichert.
Abfragekontext, Eigentümersuche, Bewertung und Ollama-Few-Shot-Beispiele bleiben
innerhalb dieser WEG; der interne WEG-Schlüssel wird weder an Claude gesendet
noch in Kontext/Logs gespeichert. Historische Antworten ohne Zuordnung werden
nicht tenantgebunden bewertet oder für Few-Shot/Training verwendet. Der
Trainingsexport verlangt die WEG-ID und liest nur Antworten dieser WEG.

Alle AI-Query-POST-Routen einschließlich Legacy-Alias und Rating verlangen
nun einen CSRF-Header; die vorhandene WEG-Oberfläche liefert getrennte Query-
und Rating-Tokens. Der Controller weist ungültige JSON-/Querytypen vor jedem
Serviceaufruf ab und gibt bei unerwarteten Service-Exceptions nur neutrale
Fehler zurück. Synthetische Controllerfälle prüfen Abweisung, erlaubte Queries
und Rating ohne Provider- oder Datenbankzugriff. Die Web-API verlangt eine
ausgewählte lesbare WEG; Rating-Lookups koppeln Antwort-ID und WEG. Synthetische
Negativtests prüfen, dass fremde WEGs vor Provideraufruf abgewiesen und Antworten
anderer WEGs nicht bewertet werden.

Vier weitere Mockfälle prüfen unverändertes JSON-, Markdown- und Text-Fallback
für beide Legacy-Provider sowie minimale Fehlermetadaten. Fehlerhafte Antworten
werden nicht mehr ausschnittweise ins Log kopiert (nur Länge/Exceptionklasse).
Bei ungültigem JSON bleiben nun auch die nach außen geworfenen Exceptions
neutral und enthalten weder Providerantwort noch verkettete Parserausnahme;
beide Providerpfade sind offline getestet.
JSON-Decoding bleibt keine fachliche Feld-/Schema-Validierung. Die bestehenden
Provider sind dadurch nicht als vollständig gehärtet oder tenantfähig bewertet.

## Legacy-Rechnungsparser: begrenzte Datenminimierung

InvoiceProcessingService protokolliert bei Parsingbeginn/-erfolg nur die
Dokument-ID und bei Fehlern nur ID und Exceptionklasse. Dateiname,
Dienstleistername, Rechnungsnummer, Exceptiontext und Exceptionobjekt entfallen
aus diesen Logs. ParserFactory-Entscheidungslogs enthalten keinen
Dienstleisternamen mehr. LlmParser übernimmt bei AI-Extraktionsfehlern weder
Provider-Exceptiontext ins Log noch als verkettete Ausnahme; das Ergebnis
bleibt ein Fehler, keine stille Erfolgsantwort. Der Dokument-Controller zeigt
bei Parse-Fehlern eine neutrale Flash-Meldung; auch die ungenutzte öffentliche
Batch-Methode gibt keinen rohen Parserfehler mehr zurück. Synthetische Tests
prüfen Erfolgs- und Fehlerpfade ohne PDF, Datenbank oder Providerrequest.
Andere Legacy-Controller und Services mit rohen Fehlermeldungen bleiben für
separate B0.4-Tickets offen. WEG-Berechtigungen sind hierdurch nicht ersetzt.

HgaService gibt bei einem Fehler während der Reportberechnung nur noch eine
neutrale RuntimeException ohne verkettete Ursprungsausnahme weiter und loggt
Einheits-ID, Jahr und Exceptionklasse statt des Exceptiontexts. Ein synthetischer
Test prüft die unveränderte Fehlerauslösung und dass ein vertraulicher
Berechnungstext weder im Logkontext noch in der weitergereichten Exception
erscheint. Andere HGA-Controller- und Berechnungsfehlerpfade sind nicht damit
abgedeckt.

## Legacy-Report- und Vermögensverträge

HGA-Reportdaten an Dokument-Speichergrenzen sind als offener Legacy-Arrayvertrag
beschrieben. Vermögenssummen enthalten neben skalaren Totals auch verschachtelte
Kategorie-/Konten-Breakdowns; der Repository-Rückgabevertrag bildet dies ab.
Numerische JSON-Jahresschlüssel sind ausdrücklich erlaubt. Ein synthetischer Test
prüft deren Lesbarkeit, unveränderte Vorzeichen und Unterscheidung zwischen
vorhandenem Nullbetrag und fehlendem Saldo. Ausschließlich Annotationen ergänzt/
korrigiert; keine Abfrage, Berechnung oder Dokument-Schreiboperation geändert.

## Legacy-AI-Kategorisierungsgrenze

Bestätigte Vertragsfehler separat repariert: Kostenkonto-Lookup benutzt das
vorhandene isActive-Feld statt active. Bekannte numerische Betragsstrings werden
nur für den Legacy-AI-Kontext explizit zu Float; gespeicherte Werte bleiben
unverändert. Fehlende, ungültige, nicht endliche oder lokalisierte Eingaben werden
nicht als Null geraten oder weitergegeben. Keine Canonical-Berechnung eingeführt.

Vor Domain-Verwendung wird das Kategorisierungsergebnis auf nicht leeres
String-Kostenkonto, numerische endliche Confidence in [0,1] und String-Reasoning
validiert. Zusätzliche Providerfelder werden nicht übernommen. Confidence wird
entsprechend der vorhandenen DECIMAL(3,2)-Entity als Zweidezimal-String gesetzt,
nicht als inkompatibler Float. Sieben Betragfälle, elf Payloadfälle und ein
öffentlicher Mock-Flow prüfen dies ohne Providerrequest/DB-Schreibzugriff.
Logs enthalten in diesem Fallback keine Beschreibung/Partner oder Exceptiontexte.

Dies härtet nur den bestehenden Legacy-Pfad. Seine automatische Kostenkonto-
Zuweisung ist weiterhin keine Bestätigung eines neuen AccountingEntry; der
Canonical-Pfad benötigt vorgeschlagene/zu bestätigende Ergebnisse. Bestehende
Korrektur-/Historikfelder passen zudem nicht vollständig zu den Promptformattern;
diese semantische Altlast ist noch nicht migriert. Übrige Provideroutputs sind
dadurch nicht als schema-validiert bewertet.

Nachtrag 25.12.2026: Die KI schreibt kein Kostenkonto mehr in eine Zahlung. Sie
legt einen `KostenkontoVorschlag` an, den eine Person mit Schreibrecht bestätigt
oder verwirft. Die Tabelle ist eigenständig, damit `zahlung` und die geprüften
Metadaten bestehender HGA-Snapshots unverändert bleiben. Die Historikabfrage
nutzt jetzt vorhandene Felder, und Historik- sowie Korrekturbeispiele passen zu
den Promptformattern. In der HGA-Qualitätsprüfung bestimmen allein die Regeln
Status und Schweregrad; die KI liefert nur eine gekennzeichnete Erläuterung.

## Redundante Legacy-Checks charakterisiert

CSV-Upload prüft den tatsächlichen UploadedFile-Typ statt einer falschen Non-null-
Annotation. Zwei Offline-Controllerfälle bestätigen fehlenden Upload/ungültigen
CSRF mit HTTP 400 ohne Parser oder Schreibzugriff. Fünf Namensvergleichsfälle
prüfen beide Implementierungen, einschließlich leerer und kurzer Namen; der
unmögliche Nullnenner-Zweig nach explode wurde entfernt, Scores unverändert.
Der bereits zuvor abgefangene Heizungszweig bleibt auf 006000 (separater Test),
keine Einführung einer anderen Wartungszuordnung. Listen werden nicht unnötig
reindiziert. Keine neuen fachlichen Verteilungsregeln.

Zwei nur gespeicherte Konstruktorabhängigkeiten wurden zunächst als Parameter
erhalten; die abschließende Bereinigung steht unten.

## Abschluss des lokalen B0.1b-Gates

Repositoryweite Aufrufsuche bestätigte vier nicht aufgerufene private Helfer:
Controller-Vermögensrows/-Hint (einschließlich ihrer exklusiven Unterhelfer),
AI-Einzelkontoquery und Bank-Providerzählwrapper. Nur diese unerreichbaren
Interna wurden entfernt; aktive Reportgenerierung, Nummernquery und Providerliste
bleiben erhalten. Aktive normalizeAmount-Aufrufe im Controller bleiben ebenfalls
erhalten. Originale sind im Git-Bestand wiederherstellbar; keine Daten entfernt.

Nicht verwendete interne DI-Parameter in DokumentController/BankStatementParsingService
und dem entfernten Controller-Hint wurden bereinigt. Ein vorhandener direkter
Testkonstruktor angepasst, keine explizite Servicebindung benötigt den entfernten
Parameter. Symfony lint:container --env=test --no-debug erfolgreich; keine
Datenbankverbindung oder Migration für diese Prüfung benötigt.

Separates Style-Ticket: elf zuvor ungeformatierte Bestandsdateien formatiert.
Sechs historische Migrationen unterscheiden sich nur in Kommentarinterpunktion
und zwei gleichwertig gequoteten SQL-Strings; deren Inhalte vor/nach identisch
geprüft. Keine Migration ausgeführt oder SQL geändert. Manuelle AI-/Diagnoseskripte
nur formatiert, niemals ausgeführt. Vollständiger Quality-Runner mit PHP 8.4.4:
95 Tests/349 Assertions, PHPStan 0 Fehler, Style 0/179, Exit 0. git diff --check grün.
Keine Behauptung über Schema-Parität, Tenant-Gates oder vollständige Phase 2.

## B0.2 — erster schreibfreier Nachweis

Offline-Inventur erfasst zwölf historische Migrationen (nur SQL-Queue), 19 ORM-
Tabellen und Mappingprüfung. DBAL-Treiber verhindert jeden Verbindungsaufbau;
Test versucht eine echte Treiberverbindung und erwartet die Abweisung. Zweiter
Test vergleicht zwei vollständige Ausgaben trotz ungültiger DATABASE_URL und
ohne Symfony-Environment. Zwei Tests, kein DB-/Netzwerkzugriff.

Statische Drift erneut geprüft: Teilnehmeranteilstabelle und mieter fehlen in
historischen Statements; rechnung.information existiert bereits, jedoch mit
abweichendem Typ/Nullable-Vertrag. Plan präzisiert, kein blindes ADD COLUMN.
Der spätere echte Replay und die synthetischen Upgrades sind inzwischen in
[B0.2 — Migrationsbaseline](accounting-migration-baseline.md) dokumentiert.
Der Diagnosetoolpfad wird ausdrücklich in PHPStan geprüft.
## H2.1b — Status-Lifecycle und Legacy-Jahrresolver

Statuswechsel sind auf `open → reconciliation`, `reconciliation → open/ready`
und `ready → reconciliation/closed` begrenzt. `closed` ist terminal; der
Übergang setzt `locked_at` und erhöht die Revision. `AccountingPeriodLifecycle`
prüft die WEG-Schreibberechtigung, verlangt einen gespeicherten Benutzer und
protokolliert Status vorher/nachher, Zeit und Pflichtgrund in einer additiven
Audit-Tabelle. `ready` bleibt gesperrt, bis periodweite Entry-Vollständigkeit
und Evidence-Prüfungen angeschlossen sind. H2.2a stellt Entry und Reviewstatus
bereit, aber noch keine Freigabe auf Basis dieser Daten.

`LegacyYearAccountingPeriodResolver` ordnet ausschließlich eine explizite
Periode vom 1. Januar bis 31. Dezember desselben Jahres innerhalb der
angegebenen WEG zu. Er leitet keine Grenzen aus Zahlungsdaten oder dem
historischen 30.12.-Filter ab und legt keine Perioden an. Fehlende und
mehrdeutige Treffer erhalten eigene Fehler.

Migration `Version20261018_H21bAccountingPeriodStatusChange` fügt nur die
Statusaudit-Tabelle mit Perioden- und Actor-FK hinzu. Legacy-Daten und IDs
bleiben unangetastet. Verifiziert durch Lifecycle- und Migrationstests sowie
den vollständigen PHPUnit/PHPStan/Style-Lauf.

## H2.2a — AccountingEntry und Revisionen

`AccountingEntry` bindet WEG und Periode konsistent und speichert EUR als
Integer-Minor-Units. Kategorie und Vorgangsart sind typisierte, begrenzte
Werte; Confidence wird optional als ganzzahlige Basispunkte (0–10000)
gespeichert. Buchungsdatum und Leistungszeitraum sind getrennt, sodass ein
Leistungszeitraum außerhalb des Buchungsdatums zulässig bleibt. Einträge in
geschlossenen Perioden lassen sich weder anlegen noch ändern.

Neue Einträge starten im Status `proposed`. Der Schreibservice erzwingt
Mitgliedschaft mit WEG-Schreibrecht, sperrt Periode und Entry in einer
Transaktion und persistiert für Erstellen, Ändern und Prüfen jeweils einen
nummerierten Snapshot mit Autor, Zeit und Grund. Änderungen bestätigter Werte
erzeugen eine neue Revision und setzen den Reviewstatus auf `proposed`;
Revisionen besitzen in der Entity keine Änderungs-API.

Die additive Migration
[`Version20261019_H22aAccountingEntry`](../../migrations/Version20261019_H22aAccountingEntry.php)
ergänzt Entry- und Revisionstabellen samt WEG-/Perioden-/Nutzer-FKs sowie dem
WEG/Periode/Review-Suchindex. Keine Legacy-Rechnung oder Zahlung wird verändert
oder migriert. Entity-, Mapping-, Migrations- und Resolvertests sowie der
synthetische MySQL-Replay prüfen Jahresgrenzen, Tenant-Konsistenz,
Review-Neuvorschlag, Snapshotstabilität, Schema-FKs und Legacy-Erhalt.

## H2.2b — Rechnungsbelege und Legacy-Quellidentität

`AccountingEntryInvoiceLink` verknüpft Einträge mit Rechnungen über eine
explizite WEG-Zuordnung, Linkrolle und stabile Positionsschlüssel. Eine
Rechnung kann so mehrere Kostenpositionen tragen; ein Eintrag kann mehrere
Rechnungsbelege referenzieren. Ein optionaler Betrag speichert einen exakten
Minor-Unit-Teilbetrag. Die Relation erzeugt weder Buchungen noch Zahlungsbelege.

`LegacySourceMapping` identifiziert Rechnung oder Zahlung über Typ, ID,
Quellversion, WEG, Zielrolle und Zielschlüssel. Der Service verlangt die
vorhandene explizite Legacy-WEG-Zuordnung und Schreibmitgliedschaft. Ein
wiederholter Lauf derselben Identität zum selben Entry liefert die bestehende
Zuordnung zurück; ein anderer Ziel-Entry wird als Konflikt abgewiesen. Eine
geänderte Quellversion erhält eine eigene Identität. Tenant-Schreibvorgänge
sperren WEG, Periode und Entry in derselben Reihenfolge.

Die additive Migration
[`Version20261020_H22bAccountingSourceLinks`](../../migrations/Version20261020_H22bAccountingSourceLinks.php)
fügt Rechnungslink und Legacy-Mapping mit Positions-/Idempotenz-Unique-Keys
sowie WEG-, Entry-, Rechnungs- und Nutzer-FKs hinzu. Legacy-Datensätze und IDs
bleiben unverändert. Domain-, Service-, Mapping- und Migrationstests prüfen
Rechnungssplitting, mehrere Rechnungen pro Entry, tenantgebundene Identitäten,
Wiederholung und Konfliktpfade. Der synthetische MySQL-Replay endete mit
`historical_replay_completed`; Probe-Schema und temporärer Nutzer wurden
entfernt.

## H2.3a — Unveränderliche Dokumentversionen

`DocumentVersion` speichert eine explizite WEG-/Dokumentbindung, Versionsnummer,
SHA-256, MIME-Typ, Bytezahl, Storage-Key, Autor und Zeit. Dokument, WEG und
Autor sind mit `RESTRICT` referenziert, damit Version-Metadaten nicht durch
Kaskadenlöschung verschwinden. Der Service verlangt eine bereits explizite
WEG-Zuordnung und Schreibmitgliedschaft; er leitet die WEG weder aus Rechnung
noch Dienstleister oder Jahr ab.

`DocumentVersionStorage` kopiert die geprüften Bytes in einen versionierten,
inhaltadressierten Pfad mit exklusiver Erstellung. Der Legacy-Pfad und die
ursprüngliche Datei bleiben unverändert. Wiederholung mit gleichem Dokument,
Version und Hash liefert denselben Storage-Key; geänderte Bytes für eine
vorhandene Version werden abgewiesen. Jede Ablage wird beim Lesen erneut gegen
den gespeicherten Hash geprüft.

Die additive Migration
[`Version20261021_H23aDocumentVersion`](../../migrations/Version20261021_H23aDocumentVersion.php)
fügt nur `document_version` mit WEG-, Dokument- und Autor-FKs sowie
Versions-/Storage-Unique-Keys hinzu. Synthetische Dateitests prüfen Kopie,
Wiederholung, zwei Dokumente mit gleichem Inhalt und Tamper-Erkennung;
Migration-, Mapping- und MySQL-Probe prüfen Schema und Legacy-Erhalt. Kein
Bestandsdokument wird überschrieben oder gelöscht.

## H2.3a — Verifikation

Der isolierte MySQL-Replay endete mit `historical_replay_completed`; das
synthetische Schema und der temporäre Probe-Nutzer wurden entfernt. Der lokale
Quality-Runner ist grün: 233 PHPUnit-Tests mit 919 Assertions, PHPStan ohne
Fehler und Style-Dry-Run ohne Korrekturen. `git diff --check` ist ebenfalls
sauber. Keine produktive Migration, kein Commit und kein Push.

## H2.3b — Evidence-Referenzen an Entry-Felder

`EvidenceReference` hält WEG, Quellenart, optionale unveränderliche
Dokumentversion, Locator, extrahierten Feldwert, Methode/Version, optionale
Confidence und Quellhash sowie einen expliziten Abwesenheitsgrund. Unterstützt
werden Dokumentversionen, CSV-Zeilen, manuelle und abgeleitete Werte sowie
unvollständige Legacy-Evidence. Fehlende Werte bleiben `null`; unbekannte
Confidence wird nicht ergänzt. Der Dokument-Quellhash muss dem Hash der
unveränderlichen Dokumentversion entsprechen. CSV-Evidence verlangt einen
formatgeprüften Quellhash und Zeilen-Locator; eine CSV-Importartefakt-Entity ist
noch nicht Teil dieses Tickets.

`AccountingEntryEvidence` bindet dieselbe Evidence-Referenz an ein typisiertes
Entry-Feld. Service und Entity weisen WEG-Mismatches ab, verlangen eine aktive
Schreibmitgliedschaft, persistierte Akteure und Einträge und sperren geschlossene
Perioden. Ein Dokument kann so mehrere Felder belegen; eine gleiche Referenz-
Feld-Verknüpfung ist idempotent. Keine Volltexte gelangen in Logs.

Die additive Migration
[`Version20261022_H23bAccountingEntryEvidence`](../../migrations/Version20261022_H23bAccountingEntryEvidence.php)
fügt `evidence_reference` und `accounting_entry_evidence` mit restriktiven
Quell-/Autor-FKs und Entry-Feld-Unique-Key hinzu. Die lokale Suite ist grün:
242 Tests, 957 Assertions, PHPStan ohne Fehler und Style-Dry-Run ohne
Korrekturen.

Der isolierte H2.3b-MySQL-Replay ist nach dem Start des lokalen MySQL erfolgreich:
`historical_replay_completed`, 13 Evidence-Referenzspalten, 6 Entry-Linkspalten,
6 Fremdschlüssel und ein synthetischer Feldbezug. Das Probe-Schema wurde mit
`owned_synthetic_schema_removed` und der temporäre Probe-Nutzer mit `removed`
bestätigt. Ein vorheriger Versuch vor dem MySQL-Start scheiterte bei `connect`
und legte keine Ressourcen an. Kein produktiver Migrationslauf, Commit oder
Push.

## H2.4a — Bankkonten und importierte Transaktionen

`BankAccount` bindet ein Hausgeld- oder Rücklagenkonto an genau eine WEG.
Zur Wiedererkennung wird nur ein normalisierter SHA-256-Fingerabdruck des
Kontokennzeichens gespeichert; Rohkennung und Bankreferenz werden nicht als
fachlicher Unique-Key verwendet. Mehrere Konten desselben Typs bleiben möglich.
`BankTransaction` hält den exakten vorzeichenbehafteten Betrag in Cent, EUR,
Buchungs-/Valutadatum, optionale Bankangaben und die unveränderliche Identität
aus Konto, Importart, Datei-SHA-256 und Zeilenschlüssel. Wiederholte Importe
derselben Identität sind idempotent; abweichende Nutzdaten werden als Konflikt
abgewiesen. Bankgebühren, Rückbuchungen und fehlende Referenzen bleiben dadurch
als getrennte Rohzeilen darstellbar. Es gibt keine automatische Kategorisierung.

Ein Legacy-Zahlungsbezug ist optional. Er wird nur mit einer vorhandenen,
expliziten WEG-Zuordnung und Schreibmitgliedschaft akzeptiert; Simulationen,
nicht persistierte Zahlungen und WEG-Abweichungen werden abgewiesen. Es wird
kein Konto oder WEG aus Legacy-Feldern erraten.

Die additive Migration
[`Version20261023_H24aBankAccountTransactions`](../../migrations/Version20261023_H24aBankAccountTransactions.php)
fügt zwei Tabellen mit restriktiven WEG-, Nutzer-, Evidence- und Legacy-FKs
sowie dem eindeutigen Importzeilen-Key hinzu. Entity- und Migrationstests
prüfen Fingerabdrucknormalisierung, mehrere Konten desselben Typs, exakte
positive/negative Beträge, fehlende Referenz und Konfliktvergleich. Der
synthetische historische MySQL-Replay endete auf MySQL 9.5.0 mit
`historical_replay_completed`; er prüfte 7 Kontospalten, 16 Transaktionsspalten,
4 FKs, den Importidentitätsindex und eine negative Gebührzeile. Probe-Schema und
temporärer Probe-Nutzer wurden entfernt.

Der vollständige lokale Quality-Runner ist grün: 247 Tests mit 977 Assertions,
PHPStan ohne Fehler und Style-Dry-Run ohne Korrekturen. Kein produktiver
Migrationslauf, Backfill, Commit oder Push.

## H2.4b — Bestätigte Teilzuordnungen

`AccountingEntryPaymentAllocation` verknüpft einen bestätigten Entry mit einer
Banktransaktion und speichert den Centbetrag unverändert in Bankrichtung.
Vorschläge und Ablehnungen zählen nicht zur Abstimmung. Nur bestätigte Beträge
werden gewertet; Bestätigung sperrt WEG, Konto, Transaktion und Entry in
stabiler Reihenfolge und prüft innerhalb derselben Transaktion, dass die
signierte Gesamtsumme den Bankbetrag nicht überschreitet. Wiederholte
Bestätigung ist idempotent. Eine Korrektur erzeugt einen neuen Datensatz,
verweist auf den ersetzten Datensatz und markiert diesen mit Autor, Zeit und
höherer Revision als superseded. Die alte Summe wird dadurch nicht doppelt
gezählt. WEG-/Währungs-Mismatches und Null-/Gegenvorzeichenbeträge werden
abgewiesen. Bankgebühren benötigen keine Rechnungsverknüpfung; sie können auf
einen bestätigten Gebühren-Entry verteilt werden. Es gibt keine Matching-Heuristik.

Die additive Migration
[`Version20261024_H24bSettlementAllocation`](../../migrations/Version20261024_H24bSettlementAllocation.php)
ergänzt eine eigene Zuordnungstabelle mit Entry-, Transaktions-, WEG-, Nutzer-
und optionalem Supersession-FK. Entity-, Service- und Migrationstests prüfen
60/40-Teilbeträge, mehrere Entries pro Zahlung, mehrere Teilzahlungen pro Entry,
Erstattungs-Vorzeichen, Überzuordnung, idempotente Wiederholung und atomare
Ersetzung. Der synthetische Replay endete auf MySQL 9.5.0 mit
`historical_replay_completed`; zwei bestätigte Teilbeträge −60/−40 ergaben −100,
und proposed-Zeilen wurden nicht mitgezählt. Probe-Schema und temporärer Nutzer
wurden entfernt. Kein produktiver Migrationslauf oder Backfill.

## H2.5a — Read-only Backfill-Vorschau

`accounting:backfill:preview` verlangt positive WEG- und Perioden-IDs,
validiert die WEG-Bindung und die aktive Schreibmitgliedschaft. Der Befehl führt
keine Persist-, Flush- oder Migrationsoperation aus. Der Planner erzeugt einen
deterministischen Dry-run-Bericht mit Quellhashen, Mappingkarten-Hash,
Zieltyp/-schlüssel, Ablehnungsgrund, Anzahlen und signierten Summen. Die
Zuordnungskarte dokumentiert die Grenzen; Namen, Bezeichnungen, Pfade und
Volltexte werden nicht ausgegeben.

Nur explizit WEG-zugeordnete Zahlungen und Rechnungen können akzeptiert werden.
Unzugeordnete, widersprüchliche oder jahresfremde Quellen werden abgewiesen;
Simulationen werden ausgeschlossen. Die Abrechnungsjahr-Zuordnung darf eine
Zahlung außerhalb ihres Buchungsjahres ausdrücklich einschließen, auch am
31.12.; ohne diese Zuordnung gelten die exakten Periodengrenzen einschließlich
30./31.12. Einheiten-/Rechnungs- und Dokument-WEG-Widersprüche sowie fehlende
Dateien erhalten Ablehnungsgründe. `Rechnung.ausstehend` wird bewusst nicht als
Settlement-Wahrheit verwendet. Offline-Tests decken diese Grenzfälle, stabile
Planhashes und den Abbruch vor jeder DB-Suche ohne Pflichtparameter ab.
Eine Legacy-Zahlung ohne bereits explizit verknüpfte Banktransaktion erhält nur
ein Entry-/Quellmapping-Ziel; es wird kein Bankkonto oder Bankumsatz erzeugt.

Der vollständige lokale Quality-Runner nach H2.5a ist grün: 261 Tests,
1.053 Assertions, PHPStan ohne Fehler und Style-Dry-Run ohne Korrekturen. Der
Preview-Befehl wurde nicht gegen produktive Daten ausgeführt; kein Backfill,
Commit oder Push.

### H2.5b — Idempotenter Backfill-Writer

Die additive Migration `Version20261025_H25bLegacyBackfillBatch` sowie Batch-
und Item-Entities halten Plan-/Mappinghash, Operator, Status, Quellhash,
freigegebene Operationshashes und Resume-Fortschritt fest. Der Writer sperrt
WEG, Periode, Batch und Items, begrenzt Arbeit pro Aufruf und lässt eine
abgeschlossene Batch idempotent. Operationen werden kanonisch gehasht;
Änderungen an freigegebenen Feldern passen nicht mehr zum gespeicherten Hash.
Bei Fehlern rollt der Writer die Transaktion zurück und leert den EntityManager,
damit ein Resume keine veralteten In-Memory-Zustände verwendet. Die additive
Migration ergänzt ausschließlich Batch-/Itemtabellen mit vier FKs und
Wiederholungsschutz; Rollback wird wegen der Auditdaten verweigert.

`CanonicalLegacyBackfillOperationApplier` verarbeitet nur explizite und
quellgebundene Operationsfelder. Invoice-Import prüft Betrag und Quellbuchungsdatum,
erzeugt einen proposed Entry und eine explizite Invoice-Positionsverknüpfung.
Payment-Import kann eine Zahlung zu einem revisionsgebundenen bestehenden Entry
zuordnen und dadurch einen zweiten Entry vermeiden. Alternativ entsteht bei
expliziter Betragsbasis ein proposed Entry. Ein Bankkonto, Bankumsatz, eine
Allocation oder menschliche Settlement-Bestätigung wird nie erfunden.
Dokumente erhalten bei direkter WEG-Zuordnung eine unveränderliche
DocumentVersion und EvidenceReference ohne Extraktion. Das Mappingkartenformat
[`legacy-mapping-v1.json`](../../resources/accounting/legacy-mapping-v1.json)
legt diese Operationfelder und Grenzen fest.

Synthetische SQLite-Replays prüfen Invoice-Erzeugung, Payment-Kosten-Vorzeichen,
Payment-Zuordnung auf einen bestehenden Invoice-Entry ohne Doppelzählung,
Dokumentversion/Evidence ohne Extraktion, unveränderte Legacyzeilen, identische
Wiederholung und Summen-/Zeilenzahlabgleich. Weitere Tests prüfen Quellenänderung
seit Preview, geänderte Targetrevision sowie einen echten SQLite-FK-Fehler mit
Rollback und anschließender Wiederaufnahme. Der Migrationstest prüft SQL-Plan,
FK-Anzahl, Additivität, Duplikatschutz und irreversiblen Rollback-Schutz.

Der vollständige lokale Qualitätslauf am 27.10.2026 ist grün: 277 Tests,
1.145 Assertions, PHPStan ohne Fehler, Style-Dry-Run ohne Korrekturen und
Symfony Container-Linter ohne Fehler. Die Mappingkarte ist gültiges JSON.
H2.4b-MySQL-Replay und H2.5a-Previewtests sind im vorigen Abschnitt belegt.
Keine produktiven Migrationen oder Backfills, kein Commit und kein Push.

## H2.6 — Vergleichsbetrieb begonnen (29.10.2026)

`accounting:backfill:preview --weg=<id> --period=<id> --compare` ergänzt
den bestehenden Dry-run um einen ausschließlich lesenden Herkunftsvergleich.
Für akzeptierte Rechnungs- und Zahlungsquellen prüft er persistierte
Canonical-Mappings auf Quellhash, WEG und Periode. Der Bericht nennt nur
Quelltyp/-ID und Differenzcodes (`not_backfilled`, `source_changed`,
`tenant_mismatch`, `period_mismatch`), keine Finanz- oder Personendaten.
Abgelehnte Quellen und Dokumente werden dabei nicht als gematcht gezählt.
Ein synthetischer Test prüft die Differenzklassen und eine SQLite-Backfill-
Wiederholung den echten Mappingtreffer. Dieser Vergleich beweist noch keine
Betrags-, HGA- oder PDF-Parität.

Der private Integritätsvergleich der eingefrorenen 2025-Baseline und des
zweiten ursprünglichen Captures bestand erneut für alle vier Einheiten samt
Inputs, Report, Tabellen und sichtbarem Text. Dies ist weiterhin ein
Legacy-zu-Legacy-Nachweis; ein Canonical-Kandidat wurde nicht erzeugt.
Der vollständige lokale Qualitätslauf nach dem ersten Vergleichsschritt war
grün: 279 Tests, 1.148 Assertions, PHPStan und Style ohne Fehler.
Der isolierte MySQL-9.5-Replay wurde bis H2.5b erweitert und endete mit
`historical_replay_completed`; Batch-/Itemtabellen, vier FKs und ein
synthetisches angewendetes Item wurden geprüft. Das temporäre Schema und der
Probe-Nutzer wurden entfernt. Die bisherige H2.4b-Probe summierte irrtümlich
auch eine nur vorgeschlagene Zuordnung; ihre Prüfabfrage zählt nun nur
bestätigte Beträge und wurde im erweiterten Replay grün geprüft.

Der Vergleich prüft inzwischen zusätzlich die Bruttobeträge akzeptierter
Rechnungen gegen die ausdrücklich zugeordneten Canonical-Positionen. Er erkennt
fehlende Positionen, unbekannte Aufteilung, Betrags-, WEG- und Periodenabweichungen;
Supporting-Invoice-Verweise zählen nicht als Kostenposition. Ein synthetischer
Test deckt diese Fälle ab. Vorgeschlagene oder abgelehnte Canonical-Entries
werden mit `entry_not_confirmed` ausgewiesen und nicht als betragsgleich
gezählt; damit kann der H2.5b-Backfill vor menschlicher Prüfung keine
Ergebnisparität vortäuschen. Ein SQLite-Test prüft den lesenden Herkunftsvergleich
über zwei WEGs und zwei Jahre, einschließlich der Abgrenzung fremder Quellen.
Ein weiterer lesender Vergleich prüft akzeptierte Legacy-Zahlungen mit ihrer
explizit verknüpften Banktransaktion auf WEG, Quell-ID, signierten Centbetrag
und Buchungsdatum. Er summiert nur bestätigte, nicht superseded Allocations
und verlangt bestätigte Entries derselben Periode. Fehlende Bankverknüpfung,
Teilzuordnung, unbestätigte Zuordnung und Abweichungen erhalten eigene Codes.
Ein synthetischer Fall prüft negative 60/40-Sammelzuordnung, positive Bewegung,
superseded/proposed Historie und mehrere Fehlerklassen. Ohne bestätigte
Bankzuordnung kann dieser Vergleich keinen Settlement-Match melden.

Die lokale Entwicklungsdatenbank wurde nach einer privaten SQL-Sicherung mit
Migrationshistorie von 21 auf 39 Tabellen auf den aktuellen Migrationsstand
gebracht: B0.2/B0.3 und alle additiven H2-Migrationen bis H2.5b. Es gab keinen
Legacy-Backfill. Die bestehende lokale Admin-Kennung wurde ausschließlich der
einzigen vorhandenen WEG zugeordnet; Login und WEG-Seite antworten wieder mit
HTTP 200. Die Migrationstabelle meldet 0 ausstehende Migrationen.
Die drei vorhandenen globalen Wirtschaftspläne (2024–2026) wurden nach Prüfung
der einzigen lokalen WEG ausdrücklich in deren neue WEG-gebundene Pläne kopiert;
die Legacy-Pläne blieben erhalten. Dadurch rendert der HGA-Preview wieder.
Ebenso wurden die beiden vorhandenen HGA-Textkonfigurationen ausdrücklich
unter die WEG-gebundenen Schlüssel kopiert; die globalen Werte blieben erhalten.
`doctrine:schema:validate` bestätigte das ORM-Mapping, meldete anfangs jedoch
32 rohe Schema-Diff-Anweisungen. Die vier neuen `CHAR(64)`-Hashspalten und 14
Indexnamen/Indizes der H2-/B0.3-Tabellen sind inzwischen in den ORM-Attributen
entsprechend den bereits ausgeführten Migrationen beschrieben. Der erneute
lesende Diff enthält noch 14 Anweisungen ausschließlich auf älteren
Legacy-Tabellen (`kategorisierung_correction`, `hga_quality_feedback`,
`ai_query_response`, `weg_kontostand`, `zahlung`). Die B0.2-Baseline bewertet
ihre semantische Form getrennt von generierten Namen; die verbliebenen rohen
Anweisungen werden nicht automatisch als Änderungen angewendet. Es wurde kein
`schema:update --force` ausgeführt.
Der vollständige lokale Qualitätslauf nach dem Bankbewegungsvergleich ist
grün: 282 Tests mit 1.163 Assertions, PHPStan ohne Fehler und Style-Dry-Run
ohne Korrekturen.
Ein neuer privater 2025-Capture der vier Einheiten hat exakt dieselben
Legacy-Input-Snapshots wie die eingefrorene Baseline, aber andere Reports,
Tabellen und sichtbare Texte in allen vier Einheiten. Kostenpositionen und
Zahlungen fehlen dort. Der WEG-gebundene Legacy-Lesezugriff verlangt explizite Quellzuordnungen; in der
lokalen Datenbank liegen dafür noch keine vor. Ein Teil der
Zahlungen und Rechnungen hat keine Referenz, aus der die WEG hervorgeht.
Diese nicht belegten Quellen wurden nicht pauschal der einzigen WEG zugeteilt.
Zwei private CSV-Prüflisten für die unverbundenen Zahlungen und
Rechnungen liegen neben den Regression-Artefakten; sie enthalten
keine Zugangsdaten und bleiben außerhalb Git.
Die private Kandidatenerfassung und der fehlgeschlagene exakte Vergleich sind
als getrennte, unveränderte Artefakte unter
`../homeadmin24-local/evaluation/regression/hga-2025-candidate-20261029-c/`
dokumentiert. Der aktuelle HGA-Preview
ist deshalb noch keine fachlich vollständige Abrechnung und darf nicht als
Paritätsnachweis verwendet werden.
Ein weiterer, ausdrücklich hypothetischer privater Diagnose-Capture hat alle
Zahlungen und Rechnungen nur innerhalb einer zurückgerollten Transaktion
der einzigen WEG zugeordnet. Danach waren die sichtbaren Tabellen und Texte
aller vier Einheiten exakt baselinegleich. Im strukturierten Report blieben je
Einheit 12 Differenzen: zwei globale gegenüber WEG-gebundenen HGA-Textkonfigurationen
und zehn Felder der Rechnungs-/Offene-Posten-Zusammenfassung für 2024/2025.
Der neue Rechnungs-Read bezieht explizit zugeordnete Rechnungen ein, die der
frühere Legacy-Read mangels Dokument-/Einheitsbezug ausgelassen hatte. Das ist
eine fachlich sichtbare Änderung im Datenvertrag, auch wenn diese Felder in
den geprüften PDF-Tabellen nicht erschienen. Die Hypothese ist keine
genehmigte Quellzuordnung; nach dem Rollback enthält `legacy_weg_assignment`
nachweislich weiterhin 0 Zeilen. Die zehn Rechnungsfelder wurden anschließend
durch Beibehaltung des Legacy-HGA-Umfangs behoben; die echte Quellzuordnung
bleibt vor der Abnahme zu entscheiden.
Eine getrennte lesende Auswertung der eingefrorenen Eingaben bestätigt die
Ursache: Keine der Rechnungen, die der aktuelle Jahresresolver 2024 und 2025
zuordnet, erfüllte den früheren Dokument-/Einheitsbezug zur WEG. Der neue Read
nahm im hypothetischen Vollmapping genau diese Rechnungen auf.
Nach der ausdrücklichen lokalen Übernahme der zwei HGA-Textkonfigurationen
bestätigte ein erneuter hypothetischer Capture: Die beiden Konfigurationsfelder
stimmen nun ebenfalls; genau die zehn Rechnungsfelder je Einheit bleiben
abweichend. Dieser zweite Capture wurde nicht als vollständiges PDF-Artefakt
gerendert, weil die vorherige PDF-/Textparität bereits nachgewiesen ist.
Die hypothetischen Artefakte liegen privat unter
`../homeadmin24-local/evaluation/regression/hga-2025-hypothetical-20261029/`
und `../homeadmin24-local/evaluation/regression/hga-2025-hypothetical-config-20261029/`.

Am 30.10.2026 wurde die Legacy-HGA-Rechnungsabfrage auf ihren bisherigen
fachlichen Umfang zurückgeführt: Auch bei expliziter WEG-Zuordnung zählen nur
Rechnungen mit Dokument- oder Einheitsbezug zu dieser WEG. Die WEG-Zuordnung
bleibt zusätzliche Zugriffsvoraussetzung. Der SQLite-Repositorytest prüft
beide WEGs, ausgeschlossene unverbundene Rechnungen und fremde Zahlungsbezüge.
Eine künftige Erweiterung der Rechnungsübersicht benötigt eine eigene
fachliche Entscheidung und einen gesonderten Vergleich, statt stillschweigend
den bestehenden HGA-Vertrag zu ändern.

Der private Capture-Adapter prüft vor der Eingabedatei, dass die drei neuen
WEG-Wirtschaftspläne bytegleich zu den globalen Plänen 2024–2026 und die zwei
WEG-Textkonfigurationen bytegleich zu den bisherigen HGA-Textwerten sind.
Erst danach blendet er diese abgeleiteten Kopien aus dem Legacy-Input-Snapshot
aus. Mit ausschließlich innerhalb der Transaktion hypothetisch zugeordneten
Zahlungen und Rechnungen bestand der versiegelte Vergleich unter
`../homeadmin24-local/evaluation/regression/hga-2025-hypothetical-parity-adapted-20261030/`
für alle vier Einheiten exakt: Inputs, strukturierte Reports, Tabellen und
sichtbarer Text. Der PDF-Renderer erzeugte vier neue PDFs; deren Bytes sind
kein Paritätskriterium. Der Controller-Render stimmt mit dem HGA-Service/Twig-
Render überein. Nach dem Rollback wurden 0 persistierte Quellzuordnungen
bestätigt. Dies beweist die Kompatibilität unter der **Hypothese**, alle
Quellen gehörten zur einzigen WEG. Es ist kein genehmigtes Mapping und kein
Canonical-HGA-Ergebnisnachweis.

### H2.6-Abnahmematrix (Stand 29.10.2026)

Überholt durch die Abschnitte „Vergleich alt und neu“, „Texte und Umlageschlüssel“ und
„Migrationen auf MySQL“ vom 25.12.2026.

| Anforderung | Nachweis | Stand |
| --- | --- | --- |
| Zwei WEGs und zwei Jahre | SQLite-Provenienzvergleich mit vier WEG-/Periodenkombinationen; Tenant-Repositorytest | Nur Herkunft und Zugriff verglichen, keine HGA-Ergebnisparität |
| MEA und Teilnehmer | Legacy-Distribution- und HGA-Validierungstests | Canonical-Ausgabe noch nicht verglichen |
| Positive und negative Kosten | Geld-/Vorzeichen- und Backfill-Tests | Kein vollständiger Legacy-/Canonical-Reportvergleich |
| Teil- und Sammelzahlung | H2.4b-Allocation-Tests, MySQL-Replay und lesender Bankbewegungs-/Allocation-Vergleich | Signierte Zuordnungen synthetisch geprüft; private HGA-Ergebnisparität offen |
| Vorauszahlungen und Rücklagen | Private Legacy-Baseline enthält sichtbare 2025-Ausgaben | Canonical-Projektion und Vergleich fehlen |
| Periodengrenzen, Sperren, Quellenänderung | H2.1-/H2.5-Tests sowie `source_changed`-Vergleich | Einzelverträge geprüft; Gesamtergebnis offen |
| Private Vier-Einheiten-Parität | Versiegelter exakter Input-/Report-/Tabellen-/Textvergleich | Unter zurückgerolltem Vollmapping für alle vier Einheiten grün; echte Zuordnung und Canonical-Ergebnisvergleich offen |
| Datenbank und Qualität | H2-Tabellen ohne ORM-Diff, MySQL-Replay und 282 lokale Tests grün | 14 rohe Legacy-Schema-Diffs; Hosted CI ohne Push nicht geprüft |

Der Invoice-Betragsvergleich zählt nur bestätigte Canonical-Entries als
fachlich gematcht. Die weiteren Zeilen dieser Matrix dürfen nicht aus
isolierten Unit-Tests als vollständige H2.6-Parität abgeleitet werden.
Die vollständige H2.6-Abnahme einschließlich Ergebnisparität und synthetischer
Zwei-WEG-/Zwei-Jahre-Matrix bleibt offen.

## H2.6 — lokaler Kostenvergleich vom 15.11.2026

Der vollständige Arbeitsstand wurde vor Änderungen privat archiviert. Eine
isolierte Kopie der lokalen Datenbank mit allen 39 Tabellen und bestehender
Migrationshistorie wurde verwendet. Der vorhandene Backfill-Writer hat anhand
expliziter Quellmerkmale und gesicherter historischer Dokumente vorgeschlagene
Kosten-Entries übernommen. Wiederholung einschließlich Planerweiterung erzeugt
keine doppelten Zielbuchungen. Neun geprüfte Legacy-Tabellen blieben zeilenweise
identisch zur lokalen Quelle.

`CanonicalHgaCostReader` projiziert reguläre Kostenpositionen aus kanonischen
Entry-Beträgen, mit Mitgliedschaftszugriff, Quellfingerprintprüfung und exakter
Ganzzahlverteilung durch `CentShare`. Vorgeschlagene Entries erfordern den
expliziten Draft-Aufruf. Der Bericht weist seinen eingeschränkten Umfang und
Rundungsreste aus. Kostenkonto- und Schlüsselmetadaten stammen weiterhin aus dem
Bestand und sind noch nicht als unveränderliche HGA-Basis versioniert.

Gegen die Oktober-Legacy-Vorschau stimmen die regulären Positionen bis auf eine
in angezeigten Centbeträgen, Gesamtkosten und Schlüsseln überein. Die Abweichung
entsteht, weil die Float-Vorschau einen Halbcentbetrag anders rundet als die exakte
Einzelrundung. Gesicherte gespeicherte Korrektur-PDFs teilen außerdem einen Umsatz
von Versorger A (Betrag X) in Verbrauchskosten (Betrag Y) und Gebühr (Betrag Z) auf. Diese Position und die endgültige Referenzfreigabe bleiben
offen. Die Summierung gerundeter Zeilen weicht teilweise um wenige Cents von der
Rundung der Gesamtsumme ab und wird ausdrücklich ausgewiesen.

Eine vollständige Accounting-HGA wurde noch nicht erzeugt. Externe Kosten,
Sollvorschüsse, Zahlungsübersichten, Vermögensdarstellung, Steueranteile und
ihr kanonischer Ausgabepfad bleiben offene Implementierung. Periodenfreigabe
und menschliche Entry-Bestätigung wurden nicht ersetzt. Private Referenzen,
Quell-ID-Listen, einzelne Vergleiche, Replay-Skripte, Sicherungen und Nachweise
liegen unter `../homeadmin24-local/evaluation/accounting-20261115/`.

### H2.6-Fortsetzung — vollständiger Accounting-Replay vom 15.11.2026

Die vier vollständigen Eigentümerberichte 2025 sind aus kanonischen
Zahlungs-Entries und einer unveränderlichen, gehashten
AccountingHgaInputSnapshot-Basis erzeugt. Externe Kosten, Sollvorschüsse,
Kontostände, Pläne, Steuerdaten und Schlüssel werden aus dieser versionierten
Basis gelesen. Die additive Snapshot-Migration wurde nur in der isolierten
lokalen Kopie angewendet. Der vollständige Bericht arbeitet über die vorhandenen
Berechnungsservices auf einer SQLite-Memory-Projektion ohne Legacy-Betragsfallback.
Die historische Float-Berechnung bleibt als ausdrücklicher Kompatibilitätsvertrag
benannt. Exakte Halbcent-Prüfung und historische Ausgabe werden getrennt belegt.

Snapshot 4 reproduziert alle regulären Positionen der drei Kostenansichten,
externen Kosten, Schlüssel/Bezugsgrößen, Sollvorschüsse und Deckblattwerte aller
vier Einheiten gegen die historischen April-/Oktober-Berichtsdaten. Vier PDFs
und die authentifizierte Controller-Vorschau wurden erzeugt. Wiederholung erzeugt
keine neuen Entries oder Eingabeversionen. Zusätzliche Quellenzuordnungen
wurden durch historische Ledger belegt und unabhängig validiert. Einzelne ältere
Quellen und unverbundene Rechnungen bleiben offen; keine pauschale Zuordnung.

Im Vollvergleich entdeckte Kategorienüberschreibungen in ZahlungRepository sind
mit Regressionstest korrigiert. Historische Kategorieabweichungen bleiben
ausdrücklich offen. Die Aufteilung des Umsatzes von Versorger A, die
Halbcent-/Summenrundung und die formelle Freigabe der maßgeblichen Referenzfassung bleiben ebenfalls
Abnahmepunkte. Es wird keine vollständige historische oder fachliche Freigabe
behauptet. Vorgeschlagene Entries und Snapshots wurden nicht künstlich bestätigt.

Der lokale Projekt-Quality-Runner besteht mit 304 Tests/1.254 Assertions,
PHPStan und Style ohne Fehler. Container-/Twig-Linter und git diff --check sind
erfolgreich. Aktuelle PDFs und vollständige Nachweise liegen privat unter
`../homeadmin24-local/evaluation/accounting-20261115/`, insbesondere
`VERGLEICHSBERICHT.md`, `canonical-print/` und `independent-comparison-v4.json`.

### H2.6 – Nachtrag zur April-Referenz

Die im lokalen WIP dokumentierte Nutzerentscheidung bestimmt die gespeicherten
April-Berichte als abgeschlossene HGA 2025. Damit ist die frühere Frage zur
Referenzwahl geklärt. Die März-PDFs bleiben eine historische Vergleichsfassung.

Der Offline-Abgleich mit Snapshot 4 prüft alle vier Referenz-Hashes. Dieselben
WEG-Kategorieabweichungen erscheinen in allen vier Berichten und lassen sich
überwiegend aus den April-Kostenkonten centgenau nachrechnen. Einzelne Zahlungen
sind im Bericht als leere Objekte gespeichert und bleiben ungeprüft.
Die fachliche Freigabe bleibt offen. Der Nachweis liegt in der privaten Ablage.

### H2.6 – Zahlungsprüfung vom 24.12.2026

Der Offline-Abgleich prüft die Quell-IDs jedes Berichts gegen den gesicherten
Datenbankauszug. Die Bewegungen lassen sich über separate April-Detailzeilen und
historische Einzelzeilen rekonstruieren. Damit sind die Kategoriedifferenzen
rechnerisch erklärt. Die fachliche Kategorisierung einzelner Zahlungen bleibt fraglich.

Die Bankexporte bestätigen den Endstand und den Gesamtbetrag von Versorger A. Der
Nachweis der Gebühr, einzelne Bankbelege und eine mögliche Doppelzählung bleiben
offen. Die Summe der gerundeten Spitzen kann um einen Cent von der WEG-Spitze
abweichen. Keine Änderung der Buchungen, Rechenlogik oder Freigabe. Acht lokale
Prüftests bestanden. Der Bericht mit den Einzelheiten liegt in der privaten Ablage.
Angaben aus der echten Abrechnung sind in diesem Dokument anonymisiert.

### H2.6 – Exakte Berechnung der Accounting-Vorschau (25.12.2026)

`ExactHgaReportCalculator` ersetzt in der Accounting-Vorschau alle Anteile aus der
bisherigen Float-Rechnung. Anteile werden als exakte Brüche eines Cents addiert
(`ExactCents`), und jeder ausgegebene Betrag wird genau einmal kaufmännisch gerundet.
Das betrifft Kostenpositionen, Zwischensummen, Gesamtkosten, Abrechnungsspitze,
Saldo, Steueranteile, Rücklagen, Nachzahlungen und den neuen Vorschuss. Der Vertrag heißt
`exact_cents_rounded_once_v1`.

Bestandsliste, Reihenfolge und Summen ganzer Centbeträge liefern weiterhin die
vorhandenen Services. Diese Summen entstehen dort als Float, werden danach auf ganze
Cents zurückgeführt und stoppen den Bericht mit Feldangabe, falls ein Bruchteil
übrig bleibt. Die produktive HGA und ihre Rechnung sind unverändert.

Der Lohnanteil einer Zahlung wird je Zahlung auf den Cent gerundet. Eine Abweichung
des Kontostands von einem Cent gilt nicht mehr als ausgeglichen.

Nachweis: `PrivateStatements2025Test` vergleicht mit eingefrorenen privaten Daten alle
acht verschickten Abrechnungen 2025 mit der bestehenden HGA und mit der Vorschau.
Die bestehende HGA stimmt vollständig überein, ebenso die vier Mieterabrechnungen der
Vorschau. Bei den Eigentümerabrechnungen weicht eine Einzelposition um einen Cent ab, weil Float einen halben Cent abgerundet hatte. Alle Summen und Salden sind gleich.
Die Referenz bleibt unverändert, der Unterschied ist privat getrennt gelistet.

Gerundete Einzelpositionen können weiterhin um wenige Cents von der einmal gerundeten
Summe abweichen. Das ist so entschieden, siehe „Fachliche Entscheidungen“.

Die Mieterabrechnung liegt unter `/abrechnung/accounting/{snapshotId}/{nummer}/mieter`.
Sie zählt wie bisher nach zugeordnetem Abrechnungsjahr statt nach Zahlungsdatum.

### H2.6 – Vergleich alt und neu mit erfundenen Daten (25.12.2026)

`HgaOldNewComparisonTest` vergleicht die bestehende HGA mit der Vorschau für zwei WEGs und die
Jahre 2024 und 2025, je Einheit für Eigentümer und Mieter (28 Abrechnungen). Beide WEGs liegen in
einer Datenbank und haben gleiche Einheitennummern. Jede Zahlung läuft über Übernahme, Buchung und
Eingabeversion. Verglichen werden alle Werte des Berichts und jedes gedruckte Wort. Enthalten sind
alle Umlageschlüssel, nicht beteiligte Einheiten, Erstattungen, Teil- und Sammelzahlungen,
Vorauszahlungen, Rücklagen, eine simulierte Zahlung, die Tage um den Jahreswechsel und eine
nachträglich geänderte Zahlung. Einzelne Summen sind zusätzlich von Hand gerechnet.

Der Vergleich hat zwei Fehler der Vorschau gefunden, beide sind behoben:

- Zahlungen vom 1. Januar ohne zugeordnetes Jahr fehlten in der Vorschau. Die Abfragen verglichen
  ein Datum mit einem Zeitpunkt, was nur MySQL richtig behandelt, die Vorschau rechnet mit SQLite.
- Eine Eingabeversion ließ keine Buchung der Art Rücklage zu, obwohl die Übernahme sie anbietet.

Verbleibende Unterschiede:

- Ein Cent an drei Abrechnungen. Alle Beträge liegen genau auf einem halben Cent, den Float
  abgerundet oder erst im Saldo gerundet hatte.
- Die bestehende HGA hält eine genau bezahlte Vorauszahlung in einem Fall für unterdeckt und druckt
  deshalb eine Jahresabgrenzung von 0,00 €. Die Vorschau druckt sie nicht.
- Die bestehende HGA zählt simulierte Zahlungen in einigen Vermögenswerten mit. Keine Vorlage druckt
  diese Werte.

### H2.6 – Fachliche Entscheidungen (25.12.2026)

Vom Nutzer entschieden:

- **Kosten vom 31. Dezember zählen im alten Jahr.** Bisher endete die Abfrage der
  Eigentümerabrechnung am 30. Dezember, diese Kosten standen in keinem Jahr. Die bestehende HGA und
  die Vorschau enden jetzt am 31. Dezember, ebenso die Vermögensabgrenzung ohne gespeichertes
  Periodenende. Ein gespeichertes Periodenende gilt weiter. Die acht Abrechnungen 2025 sind
  unverändert. Bei einer neu erzeugten Eigentümerabrechnung 2024 ändert sich nur die
  Vermögensabgrenzung, nicht Kosten oder Saldo.
- **Der eine Cent bei einer Einzelposition ist gewollt.** Die Vorschau rundet den halben Cent auf.
  Die verschickte Abrechnung bleibt die Referenz, der Unterschied bleibt dort getrennt gelistet.
- **Rundungsreste bleiben wie bisher.** Gerundete Einzelpositionen dürfen um wenige Cents von der
  einmal gerundeten Summe abweichen, Restcents werden nicht verteilt. Der Rundungsvorschlag in
  ADR 0001 ist damit für die Hausgeldabrechnung nicht übernommen.

### H2.6 – Texte und Umlageschlüssel 2025 (25.12.2026)

`PrivateStatements2025Test` vergleicht zusätzlich jedes gedruckte Wort in Reihenfolge. Die private
Referenz ist mit den verschickten PDFs abgeglichen: Wörter und Schlüssel je Konto sind in allen acht
Abrechnungen gleich. Verdeckter Text in abgeschnittenen Tabellenzellen der PDFs lässt sich dort
nicht vergleichen. Die Vorschau unterscheidet sich nur durch den Entwurfshinweis und den bekannten
einen Cent.

### H2.6 – Migrationen auf MySQL (25.12.2026)

In einem eigenen Wegwerf-Container mit MySQL 9.5 liefen alle 27 Migrationen über
`doctrine:migrations:migrate`, auf einer leeren Datenbank und auf einer Kopie des Stands vor den
Migrationen dieser Phase (15 davon offen). Ein zweiter Lauf hatte nichts mehr zu tun. Zeilenzahl und Prüfsumme aller
20 alten Tabellen sind unverändert. Der Vergleich alt und neu lief dort auf dem migrierten Schema
ebenfalls grün. Der Container ist gelöscht, die lokale Datenbank wurde nicht verwendet.

`doctrine:schema:update --dump-sql` nennt keine Abweichung an den neuen Tabellen. An älteren
Tabellen bleiben Unterschiede bei Indexnamen, Vorgabewerten und Spaltentypen. Bei
`hga_quality_feedback` fehlen im Bestand das Löschen über den Fremdschlüssel und vier Indizes.

### H2.6 – Noch offen für die Abnahme von Phase 2 (25.12.2026)

Die Tickets H2.1 bis H2.4 des Masterplans sind lokal umgesetzt. Der synthetische Vergleich, der
Textvergleich, der MySQL-Lauf und die [Gesamtdokumentation](accounting-overview.md) liegen vor.
ADR 0001 und 0002 sind seit dem 26.12.2026 freigegeben, die Vorschau lässt sich in der Anwendung
erzeugen (siehe unten). Es fehlt die gehostete CI, die einen Push braucht.

Vor dem echten Einsatz sind außerdem die Bedingungen der Freigabe zu erfüllen: Eigentümerwechsel
und frühere Miteigentumsanteile speichern, Aufbewahrung und Löschen von Belegen regeln.
Für Belege ist seit dem 26.12.2026 entschieden: unbegrenzt aufbewahren, nur Admins löschen. Die
Umsetzung steht aus. Für den Eigentümerwechsel ist am selben Tag entschieden: eine Abrechnung pro
Einheit und Jahr, siehe ADR 0001. Auch das ist noch nicht umgesetzt.

### H2.6 – Vorschau in der Anwendung (26.12.2026)

`/abrechnungsperioden/{id}/vorschau` zeigt, welche Buchungen für das Jahr noch fehlen, erzeugt
Eingabeversionen und verlinkt je Einheit die Vorschau für Eigentümer und Mieter. Nötig sind alle
Zahlungen mit Datum oder Zuordnung im Jahr und bis zum Stichtag der erfassten Kontostände. Deshalb
können auch Buchungen des Vor- und Folgejahrs fehlen. Lässt sich eine Version nicht berechnen, wird
sie nicht gespeichert. Ein unveränderter Stand ergibt keine zweite Version. Anlegen dürfen nur
Mitglieder mit Schreibrecht.

Geprüft im Browser mit einer privaten Kopie in einem Wegwerf-Container: Alle Beträge der acht
Vorschauen 2025 gleichen der bestehenden HGA auf denselben Daten, bis auf den entschiedenen einen
Cent. `HgaOldNewComparisonTest` läuft jetzt ebenfalls über diesen Weg.

## H2.1b – Vollständigkeitsprüfung und Periodenabschluss (25.12.2026)

Die frühere Sperre von `ready` ist durch `CanonicalAccountingPeriodReadiness`
ersetzt. Die Prüfung liest nur und meldet jeden offenen Punkt:

- keine bestätigte Buchung oder noch ungeprüfte Buchungen in der Periode
- bestätigte Buchungen ohne belegten Betrag oder belegtes Buchungsdatum. Ein
  abgelegtes Dokument ohne geprüften Wert zählt nicht als Nachweis.
- Zahlungen und Rechnungen, die nicht übernommen, seitdem geändert, nicht
  bestätigt oder nur teilweise durch Buchungen gedeckt sind
- Zahlungen und Rechnungen ohne WEG-Zuordnung, deren Datum in der Periode liegt
  oder fehlt. Gemeldet wird nur die Anzahl, weil die WEG unbekannt ist.
- Bankumsätze der Periode, die nicht vollständig bestätigten Buchungen
  zugeordnet sind

Die Prüfung läuft vor `ready` und noch einmal vor `closed`. Nach dem Abschluss
weist auch `SettlementAllocationService` Änderungen an Zuordnungen ab. Die
Seite `/abrechnungsperioden` zeigt die offenen Punkte, legt Kalenderjahre an und
wechselt den Status mit Pflichtgrund.

Grenzen: Eine Zahlung ohne verknüpften Bankumsatz blockiert nicht allein
deshalb, denn Betrag und Datum brauchen ohnehin einen Nachweis. Der Abschluss
sperrt die Buchungen des neuen Modells, nicht die bisherigen Zahlungen und
Rechnungen.

## Buchungen übernehmen, belegen und bestätigen (25.12.2026)

`/abrechnungsperioden/{id}/buchungen` führt eine Periode bis zum Abschluss:

- Jede Zahlung wird eine Buchung, weil Kosten im Jahr der Zahlung zählen und
  `CanonicalHgaCostReader` eine Zahlung je Buchung erwartet. Eine Rechnung wird
  mit den Buchungen ihrer Zahlungen verknüpft. Nur ein offener Restbetrag wird
  eine eigene Buchung. Kommt später eine Zahlung dazu, wird der Rest
  zurückgewiesen und nicht doppelt gezählt.
- Die Art (Kosten, Einnahme, Rücklage, Umbuchung) ist nur vorgeschlagen. Neue
  Buchungen sind `proposed`.
- Ein Nachweis zählt nur, solange sein Wert zur Buchung passt
  (`EntryEvidenceCheck`). Er kommt aus einer eindeutigen Zeile eines
  gespeicherten Bankauszugs oder aus einem Vergleich, den ein Mensch mit
  Fundstelle bestätigt. Gibt es mehrere mögliche Zeilen, wird keine genommen.
- Ohne Nachweis für Betrag und Datum lässt sich nichts bestätigen. Ändert sich
  eine Zahlung danach, wird dieselbe Buchung aktualisiert und erneut geprüft.
- Wechselt eine Zahlung das Jahr, muss die alte Buchung erst zurückgewiesen
  werden. Vorher meldet die Vollständigkeitsprüfung die alte Periode als offen.

Grenzen: Die Hausgeldabrechnung rechnet weiter mit den bisherigen Zahlungen.
Bankkonten und Bankumsätze des neuen Modells legt die Seite nicht an. Gehört die
Zahlung zu einer anderen Periode als ihre Rechnung, gilt der Betrag in der
Rechnungsperiode als offen.
