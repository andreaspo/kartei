# FAQ — kartei

Erstellt von: Claude Code (Opus 5.5)
Stand: 29.11.2026 · erstellt mit Claude Code GUI (Opus 5.5)

Je Eintrag: Frage, fertiger Befehl (absolute Pfade), Gegenprobe. Hintergrund und Regeln: [AGENTS.md](AGENTS.md).

## Wie lege ich einen Kapitel-Auszug an und bringe ihn live?

Hintergrund: [AGENTS.md](AGENTS.md), Abschnitt „Teil-Auszüge einzelner Kapitel“. Der Auszug ist eine eigene CSV im Root, Name `latein_Gym4_Kap<NN>.csv`, und startet mit eigenem Lernstand bei Fach 1.

1. Auszug erzeugen (Excel liegt nur lokal; Bereich wie `15-17` geht auch):

   ```bash
   cd "$HOME/KI-Projekte/kartei" && uv run --with openpyxl python3 "$HOME/KI-Projekte/kartei/convert_excel_vokabeln.py" --kapitel 18 --out "$HOME/KI-Projekte/kartei/latein_Gym4_Kap18.csv"
   ```

2. Gegenprobe Zeilenzahl (Beispiel Kapitel 18 — muss gleich sein):

   ```bash
   grep -c '^"Kapitel 18"' "$HOME/KI-Projekte/kartei/latein_Gym4.csv"
   grep -c '^"Kapitel 18"' "$HOME/KI-Projekte/kartei/latein_Gym4_Kap18.csv"
   ```

3. Commit und Push (`main`, Remotes `loki` und `origin`):

   ```bash
   git -C "$HOME/KI-Projekte/kartei" add latein_Gym4_Kap18.csv
   git -C "$HOME/KI-Projekte/kartei" commit -m "Vokabel-Auszug Kapitel 18"
   git -C "$HOME/KI-Projekte/kartei" push loki main
   git -C "$HOME/KI-Projekte/kartei" push origin main
   ```

4. Auf `go` hochladen (eine Datei pro `scp`):

   ```bash
   scp "$HOME/KI-Projekte/kartei/latein_Gym4_Kap18.csv" go:go.p5k.eu/kartei/latein_Gym4_Kap18.csv
   ```

5. Gegenprobe live — muss `200` liefern, danach erscheint die Datei im Dropdown:

   ```bash
   curl -s -o /dev/null -w "%{http_code}\n" https://go.p5k.eu/kartei/latein_Gym4_Kap18.csv
   ```

6. README (Lehrstoff-Sammlungen und Verzeichnisbaum) und AGENTS.md (Liste der Auszüge) nachziehen.
