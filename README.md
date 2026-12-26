# homeadmin24 - WEG-Verwaltungssystem

[![Deploy to DigitalOcean](https://img.shields.io/badge/Deploy%20to-DigitalOcean-0080FF?logo=digitalocean&logoColor=white)](https://cloud.digitalocean.com/apps/new?repo=https://github.com/homeadmin24/homeadmin24/tree/main)
[![License: AGPL v3](https://img.shields.io/badge/License-AGPL_v3-blue.svg)](https://www.gnu.org/licenses/agpl-3.0)

[Demo öffnen](https://demo.homeadmin24.de) · [Lokales Setup](docs/setup-local.md) · [Produktions-Setup](docs/setup-production.md)

Umfassendes Immobilienverwaltungssystem für deutsche Wohnungseigentümergemeinschaften (WEG).

## Lokal entwickeln

Die Befehle `docker compose ...` funktionieren mit OrbStack oder Docker Desktop.
Beides sind mögliche lokale Container-Laufzeiten; du brauchst nur
eine davon. `docker context show` zeigt den aktuell gewählten Docker-Kontext.
Ein Wechsel der Laufzeit ist kein Schritt der HomeAdmin24-Installation.

Der [lokale Setup-Guide](docs/setup-local.md) trennt einen **neuen Demo-Stack**
von einer **bestehenden Installation mit Daten**. Seine Schema- und
Demo-Fixture-Befehle niemals ungeprüft auf einer bestehenden Datenbank ausführen.

## ✨ Funktionen

- Immobilienverwaltung: WEGs, Eigentumseinheiten, Stimmrechte und Miteigentumsanteile
- Finanzverfolgung und Zahlungsverwaltung: Zahlungen, Kostenkonten und Kontostände
- Rechnungsverarbeitung: Dienstleister, Verträge, Fälligkeiten und §35a EStG
- Automatisierte Hausgeldabrechnungen: PDF-Generierung, Eigentümeranteile und Wirtschaftsplan
- CSV-Import: Sparkasse-Import, Auto-Kategorisierung und Duplikaterkennung

![Dashboard von homeadmin24](docs/images/dashboard.png)

## 🧭 Zielarchitektur

Die langfristige Architektur verbindet Dokument Intelligence, Accounting,
WEG-Governance und versioniertes Rechtswissen mit einer gemeinsamen,
deterministischen Audit Engine. KI unterstützt beim Lesen und Erklären;
Berechnungen und Prüfentscheidungen bleiben nachvollziehbar und reproduzierbar.

![HomeAdmin24 Zielarchitektur: Accounting, Governance, Knowledge und Audit](docs/architecture/accounting-audit-target.svg)

[Ausführliches Architekturkonzept mit bearbeitbarer Mermaid-Version](docs/architecture/accounting-audit-target.md)

## Private lokale Daten

Backups, private Dokumente und Evaluationsfälle gehören außerhalb der Repositories nach `../homeadmin24-local/`. Einmal auf dem Host `bash bin/setup-local-data.sh` ausführen; alternativ einen absoluten Pfad über `HOMEADMIN24_LOCAL_DIR` setzen. `bash bin/backup_db.sh before_migration` nutzt die private Backupablage. Das Setup verschiebt keine bestehenden App-Daten und richtet keine Uploads oder Docker-Mounts ein.

[Einheitlicher Ablagevertrag für Forks und Entwicklung](docs/architecture/local-data-layout.md)

---

## 🛠️ Technischer Stack

- **Backend**: Symfony 8.1 (PHP 8.4+)
- **Frontend**: Node.js 22, Webpack Encore 7, Babel 8
- **Datenbank**: MySQL 9
- **Frontend**: Tailwind CSS, Flowbite, Stimulus.js, Webpack Encore
- **PDF**: Headless Chrome (Puppeteer)

---

## 🤝 Beiträge & Lizenz

Beiträge sind willkommen. Bitte nutze [GitHub Issues](https://github.com/homeadmin24/homeadmin24/issues)
und beachte den [Developer Guide](docs/setup-local.md).

homeadmin24 ist unter der [GNU Affero General Public License v3.0](LICENSE)
lizenziert. Das bedeutet:
- ✅ Freie Nutzung, Änderung und Verteilung
- ✅ Kommerzielle Nutzung erlaubt (Hosting, Beratung, Support)
- ✅ Transparenz und Community-Beiträge willkommen
- ⚠️ Änderungen müssen unter derselben Lizenz veröffentlicht werden
- ⚠️ Netzwerk-Nutzer haben Anspruch auf den Quellcode (AGPL §13)
