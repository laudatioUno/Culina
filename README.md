# Culina

Menüplaner für die Familie: Rezepte sammeln, die Woche abwechslungsreich planen und daraus die Einkaufsliste rechnen.

- **Rezepte** im Tool erfassen oder als JSON importieren (aufbereitet im Chat mit Claude)
- **Wochenplan** Montag bis Sonntag, automatisch gewürfelt mit Abwechslung über das Grundnahrungsmittel
- **Rezeptbilder** auf Wunsch per KI erzeugt (optional)
- **Einkaufsliste** skaliert auf die Personenzahl, summiert, nach Migros-Laufweg sortiert, als PDF druckbar

PHP + SQLite, ohne Framework. Einziger externer Dienst ist die optionale Bildgenerierung.

## Installation

Voraussetzungen: PHP 8.2 oder neuer mit `pdo_sqlite`, `mbstring`, `iconv` (und `zlib` für kleinere PDFs).

1. Neuestes Release (`culina-x.y.z.zip`) herunterladen und in ein Verzeichnis auf dem Webhoster entpacken, z. B. als Subdomain.
2. Sicherstellen, dass PHP in `data/` schreiben darf.
3. Seite aufrufen und beim ersten Besuch das Passwort festlegen.

Unter Apache schützen die mitgelieferten `.htaccess`-Dateien die Ordner `data/`, `src/`, `views/`, `tests/` und `docs/`. Bei nginx diese Ordner in der Serverkonfiguration sperren oder `data_dir` in `config.php` ausserhalb des Web-Verzeichnisses setzen (siehe `config.sample.php`).

Lokal testen:

```bash
php -S 127.0.0.1:8080
```

## Bedienung

| Bereich | Was es tut |
| --- | --- |
| Woche | Plan würfeln, Tage fixieren, neu würfeln, Rezept per Suche wählen, manuelles Menü eintragen, Personen pro Tag |
| Einkauf | Liste der Woche, Vorhandenes abhaken, Artikel ergänzen («2 l Milch»), PDF drucken |
| Rezepte | Suchen, filtern, erfassen, importieren, Kochansicht, Favoriten, Archiv |
| Zutaten | Basiseinheit, Ladenrubrik, Vorrat und Umrechnungen pflegen, Duplikate zusammenführen |
| Einstellungen | Planungsregeln, Reihenfolge der Ladenrubriken, Grundnahrungsmittel, Passwort |

Rezepte per Chat aufbereiten: siehe [docs/import.md](docs/import.md).

## Rezeptbilder einrichten (optional)

Culina erzeugt die Bilder mit FLUX.2 [klein] 4B über Cloudflare Workers AI.

1. Im [Cloudflare-Dashboard](https://dash.cloudflare.com/?to=/:account/ai/workers-ai) die Seite **Workers AI** öffnen und **Use REST API** wählen.
2. **Create a Workers AI API Token** wählen (Rechte *Workers AI – Read* und *Workers AI – Edit*) und den Token kopieren. Auf derselben Seite die **Account ID** kopieren.
3. `config.sample.php` als `config.php` kopieren und beide Werte bei `cloudflare_account_id` und `cloudflare_api_token` eintragen. `config.php` gehört nicht ins Git-Repository.
4. Der Webhoster muss die PHP-Erweiterung `curl` und ausgehende HTTPS-Verbindungen zu `api.cloudflare.com` erlauben. `gd` ist empfohlen: Damit entstehen kleine Vorschaubilder, und Bilder im PNG- oder WebP-Format werden in JPEG umgewandelt.

Danach erzeugt Culina nach jedem Import Bilder für die neuen Rezepte. Bestehende Rezepte holt man unter *Rezepte → Fehlende Bilder erzeugen* nach.

An Cloudflare gehen nur die Bildbeschreibung oder, wenn sie fehlt, Titel und Hauptzutaten.

**Kosten:** Im Free-Plan sind 10'000 Neurons pro Tag gratis, das reicht für rund 60 Bilder (1280 × 720). Das Kontingent wird um 00:00 UTC zurückgesetzt. Ist es aufgebraucht, hält die Warteschlange an und kann später fortgesetzt werden. Ohne hinterlegtes Zahlungsmittel fallen keine Kosten an.

Mehr Details liefert `@cf/black-forest-labs/flux-2-klein-9b`, eingetragen als `image_model` in `config.php`. Es kostet etwa 15-mal so viel.

## Backup

Alles liegt in `data/`: die Datenbank `culina.sqlite` und die Bilder in `images/`. Beides sichern. Zusätzlich exportiert *Rezepte → Alle Rezepte als JSON exportieren* die Rezeptsammlung im Import-Format.

## Entwicklung

```bash
php tests/run.php
```

Die Version steht in `src/version.php`. Wird sie auf `main` erhöht, erstellt die GitHub Action ein Release mit den Notes aus `CHANGELOG.md`.
