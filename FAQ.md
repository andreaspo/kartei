# FAQ — kartei

Erstellt von: Claude Code (Opus 5.5)
Stand: 02.11.2026 · erstellt mit Claude Code GUI (Opus 5.5)

Je Eintrag: Frage, fertiger Befehl (absolute Pfade), Gegenprobe. Hintergrund und Regeln: [AGENTS.md](AGENTS.md).

## Wie lege ich einen Kapitel-Auszug an und bringe ihn live?

Hintergrund: [AGENTS.md](AGENTS.md), Abschnitt „Teil-Auszüge einzelner Kapitel“. Der Auszug ist eine eigene CSV im Root, Name `latein_Gym4_Kap<NN>.csv`, und startet mit eigenem Lernstand bei Fach 1.

1. Gegenprobe Zeilenzahl (Beispiel Kapitel 18 — muss gleich sein):

   ```bash
   grep -c '^"Kapitel 18"' "$HOME/KI-Projekte/kartei/latein_Gym4.csv"
   grep -c '^"Kapitel 18"' "$HOME/KI-Projekte/kartei/latein_Gym4_Kap18.csv"
   ```

2. Commit und Push (`main`, Remotes `loki` und `origin`):

   ```bash
   git -C "$HOME/KI-Projekte/kartei" add latein_Gym4_Kap18.csv
   git -C "$HOME/KI-Projekte/kartei" commit -m "Vokabel-Auszug Kapitel 18"
   git -C "$HOME/KI-Projekte/kartei" push loki main
   git -C "$HOME/KI-Projekte/kartei" push origin main
   ```

3. Auf `go` hochladen (eine Datei pro `scp`):

   ```bash
   scp "$HOME/KI-Projekte/kartei/latein_Gym4_Kap18.csv" go:go.p5k.eu/kartei/latein_Gym4_Kap18.csv
   ```

4. Gegenprobe live — muss `200` liefern, danach erscheint die Datei im Dropdown:

   ```bash
   curl -s -o /dev/null -w "%{http_code}\n" https://go.p5k.eu/kartei/latein_Gym4_Kap18.csv
   ```

5. README (Lehrstoff-Sammlungen und Verzeichnisbaum) und AGENTS.md (Liste der Auszüge) nachziehen.
