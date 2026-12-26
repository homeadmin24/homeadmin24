# Lokale Entwicklungsumgebung

## Voraussetzungen

- Docker-CLI mit Compose und **eine** lokale Container-Laufzeit: Docker Desktop
  **oder** OrbStack. OrbStack ist kein zusätzlicher HomeAdmin24-Dienst, sondern
  kann Docker Desktop als Laufzeit ersetzen.
- Git
- Node.js 22 für die Asset-Entwicklung

`docker context show` zeigt den gewählten Kontext; `docker compose ps` zeigt
die HomeAdmin24-Container. Die `docker compose`-Befehle unten sind für beide
Laufzeiten gleich. Auf einem Rechner mit mehreren Kontexten vor Schreibbefehlen
prüfen, welcher Kontext aktiv ist. `docker ps` listet Container; es sagt nichts
darüber aus, ob eine Datenbank leer ist.

Docker Desktop und OrbStack verwalten ihre Container und Volumes getrennt:
Ein Wechsel des Kontexts kann wie eine neue, leere Installation aussehen,
obwohl die Daten noch im bisherigen Kontext liegen. Nicht durch einen
Demo-Quick-Start oder Reset im anderen Kontext „reparieren“.

## Quick Start: ausschließlich neuer Demo-Stack

Dieser Block gilt für einen **frischen Clone mit leerer lokaler Datenbank**.
Nicht auf einer bestehenden HomeAdmin24-Installation oder einem vorhandenen
MySQL-Volume ausführen: `doctrine:schema:update --force` verändert das Schema,
und `doctrine:fixtures:load` ersetzt vorhandene Daten durch Demo-Daten.

```bash
git clone https://github.com/homeadmin24/homeadmin24.git
cd homeadmin24
bash bin/setup-local-data.sh
cp .env.local.example .env.local
docker compose up -d --build
sleep 10
docker compose exec web composer install --no-interaction
docker compose exec web php bin/console doctrine:database:create --if-not-exists
docker compose exec web php bin/console doctrine:schema:update --force
docker compose exec web php bin/console doctrine:fixtures:load --group=demo-data --no-interaction
docker compose exec web php bin/console cache:clear
npm install
npm run dev
```

Die Anwendung läuft unter <http://127.0.0.1:8000>. Anmeldung:
`wegadmin@demo.local` / `demo123`.

## Bestehende lokale Installation fortsetzen

Im Repository-Verzeichnis zuerst `docker context show` und `docker compose ps`
prüfen. Nur im **bisher verwendeten Kontext**: Wenn die HomeAdmin24-Container
gestoppt sind, startet `docker compose up -d` sie mit ihrem vorhandenen Volume.
Für eine bereits laufende Installation ist kein erneuter Quick Start nötig.

Bestehende `.env.local`, MySQL-Volumes, Uploads und private Regression-Fixtures
behalten. Insbesondere **nicht** `cp .env.local.example .env.local`,
`doctrine:schema:update --force`, `doctrine:fixtures:load` oder
`docker compose down -v` als allgemeinen Neustart verwenden. Vor einer
beabsichtigten Schemaänderung separat sichern und den vorgesehenen
Migrations-/Upgradepfad prüfen; der Demo-Quick-Start ist dafür kein Ersatz.

`.env.local` ist nur lokal und darf keine Production-Secrets enthalten. Die
Vorlage enthält zueinander passende lokale MySQL-Zugangsdaten.

Private Dokumente, Backups und Evaluationsfälle liegen getrennt in `../homeadmin24-local/`. `bash bin/backup_db.sh before_migration` schreibt jetzt dort nach `backups/homeadmin24/`. Für alternative Pfade und explizite Restore-Aufrufe siehe [lokaler Ablagevertrag](architecture/local-data-layout.md). App-Uploads und Regression-Fixtures bleiben unverändert.

## Häufige Befehle

```bash
# Container und Logs
docker compose up -d
docker compose down
docker compose logs -f web

# Symfony
docker compose exec web php bin/console cache:clear

# Qualität
docker compose exec web composer cs-fix-dry
docker compose exec web composer phpstan
docker compose exec web composer test

# Frontend
npm run watch
npm run build

# MySQL-Konsole
docker compose exec mysql sh -c 'exec mysql -uroot -p"$MYSQL_ROOT_PASSWORD" homeadmin24'
```

## Optional: AI und DocIntel

AI ist standardmäßig deaktiviert. Der Compose-Stack startet keinen
Ollama-Container. Für Claude oder einen externen Ollama-Host konfiguriere die
nicht versionierte `.env.local`. DocIntel kann bei Bedarf mit dem normalen
Compose-Stack gebaut werden; ohne den Dienst bleibt die Text-Extraktion aktiv.

## Troubleshooting

```bash
# Nach Änderungen an Symfony-Konfiguration
docker compose exec web php bin/console cache:clear
```

Ein vollständiger Demo-Reset mit `docker compose down -v` löscht das lokale
MySQL-Volume. Er ist **kein** Troubleshooting-Schritt für eine Installation mit
eigenen Daten. Vor einem bewusst gewünschten Reset Ziel und Backup prüfen.

Wenn `127.0.0.1:8000` belegt ist, ändere in `docker-compose.yaml` die linke
Portseite, zum Beispiel auf `127.0.0.1:8001:80`.

## Weiterführend

- [Core System](core-system.md)
- [AI-Übersicht](al-overview.md)
- [Production Deployment](setup-production.md)
