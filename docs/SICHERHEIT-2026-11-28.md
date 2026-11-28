# Sicherheitsbericht kartei — 28.11.2026

Erstellt von: Claude Code (Opus 5.5) mit dem Skill `/code-sicherheit`
Stand: 28.11.2026 · erstellt mit Claude Code GUI (Opus 5.5)

Geprüft: Quellcode (`kartei.php`, `admin.php`, `admin-doku.php`, `p5k-theme.js`, Python-Hilfsskripte),
Git-Historie, Live-Seite <https://go.p5k.eu/kartei/> (nur lesende HTTP-Abrufe, `config.php` auf `go` per `grep`).
Rohbefunde: `python3 "$HOME/KI-Projekte/tools/scripts/code_sicherheit.py" "$HOME/KI-Projekte/kartei"`
(0 hoch · 1 mittel · 2 niedrig). Die Funde unten stammen überwiegend aus der Prüfung von Hand.

## Umsetzung (28.11.2026, nach Freigabe)

H1, M1–M4 und N1–N3 behoben und live auf `go` ausgerollt; Sicherungen der vorherigen Fassungen
liegen dort als `*.bak-20261128_224228`. Gegenprobe (HTTP-Codes nach dem Deploy):

| Pfad | vorher | nachher |
|---|---|---|
| `storage/` (Verzeichnisliste) | 200 | **403** |
| `AGENTS.md`, `config.php.example`, `convert2.py`, `prompt.txt`, `.gitignore` | 200/500 | **403** |
| `old-latein/`, `ITIL/` (Verzeichnislisten) | — | **403** |
| `kartei.php`, CSV-Dateien, `p5k-theme.js` | 200 | 200 |
| `admin.php` ohne Anmeldung | 302 | 302 |

Session-Cookie jetzt `secure; HttpOnly; SameSite=Lax`; `reportParseError` ohne Session → `ignored`;
`save` mit unbekannter CSV → abgelehnt; live `$debugMode = false`.
**Offen:** ob `kids-todos` ohne Token Meldungen annimmt — sonst `$ntfyToken` in `config.php` auf `go`
eintragen (Token-Weg: `~/KI-Projekte/CLAUDE.md`, Abschnitt ntfy). Fehlschläge stehen jetzt im PHP-Error-Log.

## Zusammenfassung

| Stufe | Anzahl | Kern |
|---|---|---|
| **hoch** | 1 | Verzeichnisliste von `storage/` öffentlich — zeigt die Google-Kennungen aller Lernenden |
| **mittel** | 4 | Debug-Modus live an, offener Meldeweg nach ntfy ohne Anmeldung, unbegrenztes Schreiben im Gastmodus, Projektdoku öffentlich |
| **niedrig** | 4 | `mkdir 0777`, Session-Cookie ohne `HttpOnly`/`Secure`/`SameSite`, `in_array` ohne `strict` in `kartei.php`, `innerHTML` mit Festwert |

Positiv: `admin.php` ist sauber gebaut — CSRF-Token mit `hash_equals`, `basename()` plus Abgleich gegen
Liste vorhandener Dateien bei jeder Dateiaktion, Upload nur `.csv` ohne `<?php`, Ausgaben mit
`htmlspecialchars`. Google-Login prüft `aud`, `iss` und `exp`. `.git/` ist live gesperrt (404),
`config.php` ist in `.gitignore` und nie in der Historie.

## Funde

### H1 — `storage/` zeigt eine Verzeichnisliste (hoch)

- **Beleg:** `https://go.p5k.eu/kartei/storage/` antwortet mit `200` und „Index of“; die Liste enthält
  9 Dateinamen der Form `prog_<Google-sub>_<md5>.json`.
- **Risiko:** Jeder sieht die Google-Konto-Kennungen (`sub`) aller angemeldeten Nutzer — hier Kinder —
  und kann deren Lernstand abrufen. Personenbezogene Daten (DSGVO).
- **Korrektur:** `storage/.htaccess` mit `Require all denied`; zusätzlich in `kartei/.htaccess`
  `Options -Indexes`. Die App liest `storage/` serverseitig, braucht also keinen Webzugriff.
- **Gegenprobe:** `curl -s -o /dev/null -w '%{http_code}' https://go.p5k.eu/kartei/storage/` → `403`.

### M1 — Debug-Modus live eingeschaltet (mittel)

- **Beleg:** `config.php` auf `go`, Zeile 13: `$debugMode = true;` → `display_errors` an
  (`kartei.php:13`, `admin.php:12`). Auch der Rückfall ohne `config.php` setzt `true`.
- **Risiko:** PHP-Fehler zeigen Serverpfade und Code-Ausschnitte.
- **Korrektur:** live auf `false`; Rückfall im Code auf `false`; `config.php.example` auf `false`.

### M2 — Meldeweg nach ntfy ohne Anmeldung (mittel)

- **Beleg:** `kartei.php:127–146` (`reportParseError`) — kein Login nötig, Dateiname und Fehlertexte
  kommen ungeprüft vom Browser und landen in Titel und Text der ntfy-Nachricht an `kids-todos`.
- **Risiko:** Jeder kann beliebige Nachrichten an das Thema schicken (Spam an die Kinder-Handys,
  Phishing-Text). Zudem steht im Kommentar „offener Endpunkt, kein Auth nötig“ — laut
  `~/KI-Projekte/AGENTS.md`/`CLAUDE.md` steht `ntfy.p5k.eu` seit 03.09.2026 auf `deny-all`; dann
  kommt die Meldung **gar nicht** an und der Fehler wird verschluckt (HTTP-Code wird nicht geprüft).
  *Ungeprüft*, ob `kids-todos` eine Ausnahme hat.
- **Korrektur:** nur für angemeldete Nutzer (Session prüfen), `csvFile` gegen `glob("*.csv")` prüfen,
  Titel ohne Zeilenumbrüche, HTTP-Code auswerten; falls nötig ntfy-Token aus `config.php`.

### M3 — Gastmodus schreibt unbegrenzt (mittel)

- **Beleg:** `kartei.php:94–98`, `114–123` — `guestLogin` braucht nichts; `save` legt je beliebigem
  `csvFile`-Wert eine neue Datei an, Größe von `progress` unbegrenzt.
- **Risiko:** Platte des Shared-Hostings lässt sich vollschreiben; Gäste überschreiben den
  gemeinsamen Gast-Lernstand (bewusst so, aber auch für Fremde).
- **Korrektur:** `csvFile` gegen vorhandene CSV-Dateien prüfen, Größe begrenzen (z. B. 200 KB).

### M4 — Projektdoku öffentlich abrufbar (mittel)

- **Beleg:** `AGENTS.md` und `config.php.example` antworten mit `200` (Deploy per `git archive` legt alles ab).
- **Risiko:** Verrät Aufbau, Deploy-Weg, SSH-Alias und Benutzer (`dh_td5fy7`).
- **Korrektur:** in `kartei/.htaccess` `*.md`, `*.example`, `*.py`, `*.xlsx` sperren
  (`<FilesMatch "\.(md|example|py|xlsx|txt)$"> Require all denied </FilesMatch>`) oder im Deploy
  ausschließen (`.gitattributes` mit `export-ignore`).

### N1–N4 (niedrig)

| # | Fundstelle | Korrektur |
|---|---|---|
| N1 | `kartei.php:18`, `admin.php:25` `mkdir(..., 0777)` | `0750` |
| N2 | `session_start()` ohne Optionen; Cookie nur `path=/` | `session_set_cookie_params(['httponly'=>true,'secure'=>true,'samesite'=>'Lax'])` vor `session_start()` |
| N3 | `kartei.php:76` `in_array($_SESSION['user_id'], $authorizedUsers)` ohne `true` | `strict` setzen wie in `admin.php:18` |
| N4 | `p5k-theme.js:66` `innerHTML` | Festwert (SVG-Konstante), kein Risiko — Fehlalarm, bleibt |

## Nicht geprüft

Abhängigkeiten (keine Paketdateien), Rate Limits des Hosters, Inhalt der Lernstand-Dateien
(bewusst nicht abgerufen — personenbezogen).
