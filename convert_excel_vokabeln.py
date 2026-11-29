"""Konvertiert ein Vocabularium-Excel in Lernkartei-CSVs, aufgeteilt nach Schuljahr.

Ohne Parameter: fester Split in AUSGABE_1/AUSGABE_2 (siehe KONFIGURATION).
Mit --kapitel 15-17 --out latein_Gym4_Kap15-17.csv: nur diesen Kapitelbereich
als Teil-Auszug schreiben (eigener Lernstand, siehe AGENTS.md).

Erstellt von: Claude Code (Opus 5); --kapitel/--out ergänzt von Claude Code (Opus 5.5)

Bei einem neuen Buch oder Import-Fehler: nur den KONFIGURATION-Block unten anpassen.
Ändert sich der Spaltenaufbau des Excels grundlegend, ggf. auch build_begriff()/
kapitel_aus_lektion() anpassen.
"""

import argparse
import csv
import re
import sys
import openpyxl

# ============================= KONFIGURATION =============================

INPUT_DATEI = '0514180101_0514190101_WM_199_Vocabularium_filterbar.xlsx'
SHEET_NAME = 'Vocabularium'

# Wird für ALLE Einträge unverändert ins Quelle-Feld geschrieben.
BUCH_QUELLE = 'Medias In Res! L6. 3-4'

# Kapitelnummer <= SPLIT -> erste Ausgabedatei, > SPLIT -> zweite Ausgabedatei.
KAPITEL_SPLIT = 14
AUSGABE_1 = 'latein_Gym3.csv'       # Kapitel 0-14, 3. Schuljahr
AUSGABE_2 = 'latein_Gym4.csv'       # Kapitel >14, 4. Schuljahr

# Reihenfolge der Excel-Spalten (0-indiziert), Kopfzeile in Zeile 1.
COL_LEKTION, COL_WORTART, COL_DEKLKONJ, COL_THEMA, COL_LATEINISCH, COL_DEUTSCH = range(6)

# ============================================================================


def clean_text(text):
    if text is None:
        return ''
    text = re.sub(r'\s+', ' ', str(text))
    return text.strip()


def kapitel_aus_lektion(wert):
    # Mehrfach-Lektionen wie "4;8" -> erste genannte Lektion verwenden
    text = str(wert).split(';')[0].strip()
    return int(text)


def build_begriff(lateinisch, wortart, deklkonj):
    lateinisch = clean_text(lateinisch)
    wortart = clean_text(wortart)
    deklkonj = clean_text(deklkonj)

    if not wortart:
        return lateinisch
    info = f"{wortart} ({deklkonj})" if deklkonj else wortart
    return f"{lateinisch} {{{info}}}"


def lies_zeilen(debug=False):
    """Liefert [(kapitel_nr, [Kategorie, Begriff, Definition, Quelle]), ...] in Excel-Reihenfolge."""
    wb = openpyxl.load_workbook(INPUT_DATEI, data_only=True)
    ws = wb[SHEET_NAME]
    ergebnis = []
    for row in ws.iter_rows(min_row=2, values_only=True):
        lateinisch = clean_text(row[COL_LATEINISCH])
        deutsch = clean_text(row[COL_DEUTSCH])
        if not lateinisch or not deutsch:
            continue
        kapitel_nr = kapitel_aus_lektion(row[COL_LEKTION])
        begriff = build_begriff(lateinisch, row[COL_WORTART], row[COL_DEKLKONJ])
        ergebnis.append((kapitel_nr, [f"Kapitel {kapitel_nr}", begriff, deutsch, BUCH_QUELLE]))
        if debug:
            print(f"[debug] {row[COL_LEKTION]!r} -> Kapitel {kapitel_nr}: {begriff}", file=sys.stderr)
    return ergebnis


def schreibe_csv(pfad, rows):
    header = ["Kategorie", "Begriff", "Definition", "Quelle"]
    with open(pfad, 'w', newline='', encoding='utf-8') as f_out:
        writer = csv.writer(f_out, delimiter=',', quotechar='"', quoting=csv.QUOTE_ALL)
        writer.writerow(header)
        writer.writerows(rows)
    print(f"Fertig! {len(rows)} Vokabeln -> {pfad}")


def parse_bereich(text):
    """'20' -> (20, 20), '15-17' -> (15, 17)."""
    teile = text.split('-')
    if len(teile) == 1:
        von = bis = int(teile[0])
    elif len(teile) == 2:
        von, bis = int(teile[0]), int(teile[1])
    else:
        raise argparse.ArgumentTypeError(f"ungültiger Kapitelbereich: {text}")
    if von > bis:
        raise argparse.ArgumentTypeError(f"von > bis: {text}")
    return von, bis


def konvertiere(debug=False):
    rows_1, rows_2 = [], []
    for kapitel_nr, zeile in lies_zeilen(debug):
        (rows_1 if kapitel_nr <= KAPITEL_SPLIT else rows_2).append(zeile)
    schreibe_csv(AUSGABE_1, rows_1)
    schreibe_csv(AUSGABE_2, rows_2)


def auszug(von, bis, out, debug=False):
    rows = [z for k, z in lies_zeilen(debug) if von <= k <= bis]
    if not rows:
        sys.exit(f"Keine Vokabeln für Kapitel {von}-{bis} gefunden.")
    schreibe_csv(out, rows)


def main():
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument('-k', '--kapitel', type=parse_bereich, help="Kapitelbereich für einen Auszug, z. B. 20 oder 15-17")
    ap.add_argument('-o', '--out', help="Ausgabedatei für den Auszug (Pflicht mit --kapitel)")
    ap.add_argument('-d', '--debug', action='store_true', help="jede gelesene Zeile auf stderr ausgeben")
    args = ap.parse_args()
    if args.kapitel:
        if not args.out:
            ap.error("--kapitel braucht --out")
        auszug(*args.kapitel, args.out, args.debug)
    elif args.out:
        ap.error("--out nur zusammen mit --kapitel")
    else:
        konvertiere(args.debug)


if __name__ == '__main__':
    main()
