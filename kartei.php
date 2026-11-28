<?php
// Session-Cookie härten (Sicherheitsbericht 28.11.2026, N2)
session_set_cookie_params(['httponly' => true, 'secure' => !empty($_SERVER['HTTPS']), 'samesite' => 'Lax']);
session_start();
if (file_exists('config.php')) {
    include 'config.php';
} else {
    // Fallback falls config.php fehlt (nur für Testzwecke, sollte im Live-Betrieb existieren)
    $authorizedUsers = [];
    $googleClientId = "";
    $debugMode = false;
}

if (isset($debugMode) && $debugMode) {
    ini_set('display_errors', 1);
    error_reporting(E_ALL);
}

$storageDir = __DIR__ . DIRECTORY_SEPARATOR . 'storage';
if (!is_dir($storageDir)) mkdir($storageDir, 0750, true);

// Prüft ein Google-ID-Token über Googles tokeninfo-Endpunkt (Signatur, aud, iss, exp).
// Gibt das Payload-Array zurück, wenn gültig, sonst null.
function verifyGoogleIdToken($idToken, $expectedAud) {
    if (!$idToken || !$expectedAud) return null;
    $url = 'https://oauth2.googleapis.com/tokeninfo?id_token=' . urlencode($idToken);
    $response = false;
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_FAILONERROR => false,
        ]);
        $response = curl_exec($ch);
        curl_close($ch);
    } elseif (ini_get('allow_url_fopen')) {
        $response = @file_get_contents($url, false, stream_context_create(['http' => ['timeout' => 5]]));
    }
    if (!$response) return null;

    $payload = json_decode($response, true);
    if (!is_array($payload) || isset($payload['error'])) return null;
    if (empty($payload['sub'])) return null;
    if (!isset($payload['aud']) || !hash_equals((string)$expectedAud, (string)$payload['aud'])) return null;
    if (!isset($payload['iss']) || !in_array($payload['iss'], ['accounts.google.com', 'https://accounts.google.com'], true)) return null;
    if (!isset($payload['exp']) || (int)$payload['exp'] <= time()) return null;

    return $payload;
}

// Schickt eine Textnachricht an einen ntfy-Topic. ntfy.p5k.eu steht auf deny-all:
// ohne $ntfyToken (config.php) antwortet der Server ggf. mit 403 -> wird ins Error-Log geschrieben.
function sendNtfyNotification($message, $title) {
    global $ntfyToken;
    $url = 'https://ntfy.p5k.eu/kids-todos';
    $title = str_replace(["\r", "\n"], ' ', $title);
    $headers = ['Title: ' . $title, 'Content-Type: text/plain; charset=utf-8'];
    if (!empty($ntfyToken)) $headers[] = 'Authorization: Bearer ' . $ntfyToken;
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $message,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 5,
        ]);
        curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($code < 200 || $code >= 300) error_log("kartei: ntfy-Meldung fehlgeschlagen (HTTP $code)");
    } elseif (ini_get('allow_url_fopen')) {
        $context = stream_context_create(['http' => [
            'method' => 'POST',
            'header' => implode("\r\n", $headers),
            'content' => $message,
            'timeout' => 5,
        ]]);
        if (@file_get_contents($url, false, $context) === false) error_log("kartei: ntfy-Meldung fehlgeschlagen");
    }
}

// Nur Dateinamen zulassen, die als CSV im Lernordner liegen (Sicherheitsbericht M2/M3).
function isKnownCsv($name) {
    return is_string($name) && in_array($name, glob("*.csv"), true);
}

$isAdmin = isset($_SESSION['user_id']) && in_array($_SESSION['user_id'], $authorizedUsers, true);

// Upload/Merge/Datei-Verwaltung sind nach admin.php umgezogen (konsolidierter Admin-Bereich).

// --- SERVER LOGIK: AJAX (Login / Load) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if ($_POST['action'] === 'login') {
        header('Content-Type: application/json');
        $payload = verifyGoogleIdToken($_POST['id_token'] ?? '', $googleClientId);
        if ($payload) {
            $_SESSION['user_id'] = $payload['sub'];
            $_SESSION['user_name'] = $payload['name'] ?? '';
            echo json_encode(["status" => "success"]); exit;
        }
        echo json_encode(["status" => "error", "message" => "Ungültiges Login-Token"]); exit;
    }
    // Gast-Modus: kein echtes Google-Konto nötig, alle Gäste teilen sich
    // bewusst einen gemeinsamen Lernstand pro Datei (feste Kennung "guest").
    if ($_POST['action'] === 'guestLogin') {
        header('Content-Type: application/json');
        $_SESSION['guest_mode'] = true;
        echo json_encode(["status" => "success"]); exit;
    }
    if ($_POST['action'] === 'load') {
        header('Content-Type: application/json');
        $csvFile = $_POST['csvFile'] ?? '';
        $filename = $storageDir . DIRECTORY_SEPARATOR . 'prog_' . ($_SESSION['user_id'] ?? 'guest') . '_' . md5($csvFile) . '.json';
        if (file_exists($filename)) {
            echo file_get_contents($filename);
        } else {
            echo json_encode(["status" => "no_file"]);
        }
        exit;
    }
}

// --- SERVER LOGIK: SAVE / FEHLERMELDUNG (JSON-Body) ---
$jsonInput = json_decode(file_get_contents('php://input'), true);
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($jsonInput['action']) && $jsonInput['action'] === 'save') {
    header('Content-Type: application/json');
    $progressJson = json_encode($jsonInput['progress'] ?? null);
    if (!isKnownCsv($jsonInput['csvFile'] ?? null) || strlen($progressJson) > 200000) {
        echo json_encode(["status" => "error", "message" => "Ungültige Datei oder zu groß"]); exit;
    }
    if (isset($_SESSION['user_id']) || !empty($_SESSION['guest_mode'])) {
        $userKey = $_SESSION['user_id'] ?? 'guest';
        $filename = $storageDir . DIRECTORY_SEPARATOR . 'prog_' . $userKey . '_' . md5($jsonInput['csvFile']) . '.json';
        file_put_contents($filename, $progressJson);
        echo json_encode(["status" => "saved"]);
    }
    exit;
}

// Sammelt CSV-Parse-Fehler ein, die das Frontend beim Einlesen einer Datei
// entdeckt hat, und meldet sie gebündelt (eine Nachricht pro Ladevorgang) an ntfy.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($jsonInput['action']) && $jsonInput['action'] === 'reportParseError') {
    header('Content-Type: application/json');
    $csvFile = $jsonInput['csvFile'] ?? '';
    $hasSession = isset($_SESSION['user_id']) || !empty($_SESSION['guest_mode']);
    $_SESSION['ntfy_reports'] = ($_SESSION['ntfy_reports'] ?? 0) + 1;
    if (!$hasSession || !isKnownCsv($csvFile) || $_SESSION['ntfy_reports'] > 5) {
        echo json_encode(["status" => "ignored"]); exit;
    }
    $errors = is_array($jsonInput['errors'] ?? null) ? $jsonInput['errors'] : [];
    if ($errors) {
        $lines = array_map(function ($e) {
            $line = $e['line'] ?? '?';
            $reason = $e['reason'] ?? 'unbekannter Fehler';
            $raw = mb_substr((string)($e['raw'] ?? ''), 0, 120);
            return "Zeile $line: $reason -> $raw";
        }, array_slice($errors, 0, 10));
        $body = "Datei: $csvFile\n" . count($errors) . " fehlerhafte Zeile(n) übersprungen:\n" . implode("\n", $lines);
        if (count($errors) > 10) {
            $body .= "\n… und " . (count($errors) - 10) . " weitere.";
        }
        sendNtfyNotification($body, "Lernkartei CSV-Fehler: $csvFile");
    }
    echo json_encode(["status" => "reported"]);
    exit;
}

if (isset($_GET['logout'])) { session_destroy(); header("Location: kartei.php"); exit; }
$csvFiles = glob("*.csv");
$isGuest = !isset($_SESSION['user_id']) && !empty($_SESSION['guest_mode']);
$isLoggedIn = isset($_SESSION['user_id']) || $isGuest;
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="utf-8" />
    <title>Lernkartei Pro</title>
    <meta name="viewport" content="width=device-width,initial-scale=1" />
    <script src="https://accounts.google.com/gsi/client" async defer></script>
    <script><?php readfile(__DIR__ . '/p5k-theme.js'); /* einheitlicher Hell/Dunkel-Schalter, kanonisch: ~/KI-Projekte/tools/theme */ ?></script>
    <style>
        /* Styles identisch wie in deiner Version, nur Card-Panel leicht optimiert */
        * { box-sizing: border-box; }
        body { font-family: -apple-system, sans-serif; margin: 0; padding: 0.5rem; background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); min-height: 100vh; color: #1a202c; }
        .container { max-width: 800px; margin: 0 auto; padding: 0.5rem; }
        h1 { color: white; text-align: center; margin-bottom: 0.5rem; }
        .user-bar { text-align: right; color: white; font-size: 0.85rem; margin-bottom: 10px; background: rgba(255,255,255,0.15); padding: 8px 15px; border-radius: 20px; }
        .logout-link { color: #ffbcbc; text-decoration: none; margin-left: 10px; font-weight: bold; }
        .admin-link { color: white; text-decoration: underline; margin-right: 15px; }
        .card-panel { background: white; padding: 1.5rem; border-radius: 12px; box-shadow: 0 10px 30px rgba(0,0,0,0.2); margin-bottom: 1rem; }
        select, button, input { font-size: 0.9rem; padding: 0.6rem; border-radius: 8px; border: 2px solid #e2e8f0; width: 100%; margin-bottom: 0.5rem; }
        button { background: #667eea; color: white; border: none; font-weight: bold; cursor: pointer; transition: opacity 0.2s; }
        button:active { opacity: 0.8; }
        .flashcard { background: white; padding: 2rem; border-radius: 12px; min-height: 250px; text-align: center; display: flex; flex-direction: column; justify-content: center; align-items: center; border: 2px solid #e2e8f0; margin-bottom: 1rem; position: relative; }
        #term { font-size: 1.8rem; font-weight: 700; }
        #definition { display: none; margin-top: 1.5rem; border-top: 2px solid #f0f4f8; padding-top: 1rem; width: 100%; font-size: 1.4rem; color: #4a5568; }
        .stats-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 10px; text-align: center; background: rgba(255,255,255,0.9); padding: 10px; border-radius: 8px; margin-top: 10px; }
        #login-overlay { position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.9); z-index: 1000; display: flex; justify-content: center; align-items: center; flex-direction: column; color: white; }

        .user-bar { margin-right: 48px; } /* Platz für den Hell/Dunkel-Knopf oben rechts */
        /* Dunkler Modus – nur aktiv, wenn p5k-theme.js data-theme="dark" setzt (16.11.2026, Claude Code Opus 5.5) */
        [data-theme="dark"] body { background: linear-gradient(135deg, #1e1b4b 0%, #2e1065 100%); color: #e5e7eb; }
        [data-theme="dark"] .card-panel, [data-theme="dark"] .flashcard { background: #1f2937; color: #e5e7eb; border-color: #374151; box-shadow: 0 10px 30px rgba(0,0,0,0.45); }
        [data-theme="dark"] select, [data-theme="dark"] input, [data-theme="dark"] textarea { background: #111827; color: #e5e7eb; border-color: #374151; }
        [data-theme="dark"] [style*="color:#718096"], [data-theme="dark"] [style*="color:#a0aec0"] { color: #9ca3af !important; }
        [data-theme="dark"] [style*="background:#e2e8f0"] { background: #374151 !important; color: #e5e7eb !important; }
        [data-theme="dark"] [style*="color:#667eea"] { color: #a5b4fc !important; }
        [data-theme="dark"] #definition { color: #d1d5db; border-top-color: #374151; }
        [data-theme="dark"] .stats-grid { background: rgba(31,41,55,0.92); color: #e5e7eb; }
    </style>
</head>
<body>

<?php if (!$isLoggedIn): ?>
<div id="login-overlay">
    <h2>Lernkartei</h2>
    <div id="g_id_onload" data-client_id="<?= $googleClientId ?>" data-callback="handleCredentialResponse"></div>
    <div class="g_id_signin" data-type="standard"></div>
    <button id="guestBtn" style="margin-top:20px; max-width:280px;">Ohne Anmeldung fortfahren (Gast)</button>
</div>
<?php endif; ?>

<div class="container" style="display: <?= $isLoggedIn ? 'block' : 'none' ?>;">
    <div class="user-bar">
        <?php if ($isAdmin): ?><a href="admin.php" class="admin-link">🛠 Admin</a><?php endif; ?>
        👤 <?= $isGuest ? 'Gast' : htmlspecialchars($_SESSION['user_name'] ?? '') ?> <a href="?logout=1" class="logout-link">Logout</a>
    </div>

    <h1>Lernkartei</h1>
    
    <div class="card-panel" id="setup-area">
        <label>CSV-Datei wählen:</label>
        <select id="csvSelect">
            <option value="">-- Bitte wählen --</option>
            <?php foreach ($csvFiles as $file): ?>
                <option value="<?= htmlspecialchars($file) ?>"><?= htmlspecialchars($file) ?></option>
            <?php endforeach; ?>
        </select>
        <label>Abfragerichtung:</label>
        <select id="directionSelect">
            <option value="begriff">Begriff → Definition (z.B. LAT → DE)</option>
            <option value="definition">Definition → Begriff (z.B. DE → LAT)</option>
        </select>
        <button id="loadBtn">Lernen starten</button>
    </div>

    <div id="card-area" style="display:none;">
        <div class="flashcard">
            <div id="meta" style="font-size:0.75rem; color:#718096; margin-bottom:1rem;"></div>
            <div id="term"></div>
            <div id="definition"></div>
            <div id="source" style="font-size:0.7rem; color:#a0aec0; margin-top:10px;"></div>
        </div>
        
        <button id="showBtn">Antwort zeigen</button>
        
        <div id="answer-options" style="display:none; gap:10px;">
            <button id="wrongBtn" style="background:#fc8181; flex:1;">❌ Falsch</button>
            <button id="rightBtn" style="background:#68d391; flex:1;">✅ Richtig</button>
        </div>

        <div class="stats-grid">
            <div><span style="display:block; font-weight:bold; color:#667eea;" id="s1">0</span><small>Stufe 1</small></div>
            <div><span style="display:block; font-weight:bold; color:#667eea;" id="s2">0</span><small>Stufe 2</small></div>
            <div><span style="display:block; font-weight:bold; color:#667eea;" id="s3">0</span><small>Stufe 3 ✓</small></div>
        </div>
        <button id="homeBtn" style="background:#e2e8f0; color:#4a5568; margin-top:15px;">🏠 Zur Dateiauswahl</button>
        <button id="resetBtn" style="background:#e2e8f0; color:#4a5568; margin-top:10px;">Fortschritt zurücksetzen</button>
    </div>
</div>

<script>
let allCards = [], stage1 = [], stage2 = [], stage3 = [], recentShown = [];
let currentCard = null, csvFilename = "", direction = "begriff";

function shuffle(a) {
    let array = [...a];
    for (let i = array.length - 1; i > 0; i--) {
        const j = Math.floor(Math.random() * (i + 1));
        [array[i], array[j]] = [array[j], array[i]];
    }
    return array;
}

function handleCredentialResponse(response) {
    const body = new FormData();
    body.append('action', 'login');
    body.append('id_token', response.credential);
    fetch('', { method: 'POST', body })
        .then(r => r.json())
        .then(data => {
            if (data.status === 'success') {
                location.reload();
            } else {
                alert('Login fehlgeschlagen: ' + (data.message || 'Unbekannter Fehler'));
            }
        });
}

// guestBtn existiert nur im Login-Overlay (nicht gerendert, wenn schon
// eingeloggt) - ohne diese Prüfung würde das Script bei eingeloggten Usern
// hier mit einer Exception abbrechen und alle folgenden Event-Listener
// (loadBtn, showBtn, rightBtn, ...) nie registrieren.
const guestBtn = document.getElementById("guestBtn");
if (guestBtn) {
    guestBtn.addEventListener("click", async () => {
        const body = new FormData();
        body.append('action', 'guestLogin');
        await fetch('', { method: 'POST', body });
        location.reload();
    });
}

async function saveProgress() {
    const payload = { 
        action: 'save', 
        csvFile: csvFilename, 
        progress: { stage1, stage2, stage3, direction } 
    };
    await fetch('', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(payload) });
}

// Zerlegt eine einzelne CSV-Zeile in Felder (quotiert oder unquotiert,
// Kommas innerhalb von Anführungszeichen sind erlaubt). Gibt null zurück,
// wenn die Zeile syntaktisch kaputt ist (z.B. nicht geschlossenes Zitat).
function parseCsvLine(line) {
    const fields = [];
    let i = 0;
    const n = line.length;
    for (;;) {
        while (line[i] === ' ' || line[i] === '\t') i++;
        if (line[i] === '"') {
            i++;
            let field = '';
            while (i < n && line[i] !== '"') { field += line[i]; i++; }
            if (line[i] !== '"') return null; // nicht geschlossenes Anführungszeichen
            i++;
            fields.push(field.trim());
        } else {
            const start = i;
            while (i < n && line[i] !== ',') i++;
            fields.push(line.slice(start, i).trim());
        }
        while (line[i] === ' ' || line[i] === '\t') i++;
        if (i >= n) break;
        if (line[i] !== ',') return null; // unerwartetes Zeichen nach einem Feld
        i++;
    }
    return fields;
}

// Meldet gesammelte Parse-Fehler einer Datei in EINER Nachricht an ntfy,
// statt bei jeder kaputten Zeile einzeln zu spammen.
function reportParseErrors(csvFile, errors) {
    fetch('', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'reportParseError', csvFile, errors })
    }).catch(err => console.error('Fehlermeldung konnte nicht gesendet werden:', err));
}

function parseCSV(text, csvFile) {
    const lines = text.split(/\r?\n/);
    const idCounts = new Map();
    const errors = [];
    const cards = [];

    for (let i = 1; i < lines.length; i++) {
        const raw = lines[i];
        if (raw.trim() === '') continue;
        const lineNr = i + 1; // menschenlesbar, Zeile 1 = Header

        const fields = parseCsvLine(raw);
        if (!fields) {
            errors.push({ line: lineNr, reason: 'Fehlerhafte CSV-Syntax (z.B. nicht geschlossenes Anführungszeichen)', raw });
            continue;
        }

        const cat = fields[0] || '', term = fields[1] || '', def = fields[2] || '';
        if (!term || !def) {
            errors.push({ line: lineNr, reason: !term ? 'Begriff fehlt' : 'Definition fehlt', raw });
            continue;
        }

        // ID aus Kategorie+Begriff+Definition, damit gleicher Begriff in
        // unterschiedlichen Kapiteln nicht kollidiert. Echte Dubletten
        // (identische Kategorie+Begriff+Definition) bekommen zusätzlich
        // einen Zähler angehängt, damit jede Karte eine eindeutige ID behält.
        const baseId = btoa(unescape(encodeURIComponent(cat + '|' + term + '|' + def)));
        const n = idCounts.get(baseId) || 0;
        idCounts.set(baseId, n + 1);
        const id = n === 0 ? baseId : (baseId + '_' + n);
        cards.push({ id, cat, term, def, src: fields[3] || '', wrongCount: 0 });
    }

    if (errors.length > 0) {
        reportParseErrors(csvFile, errors);
    }
    return cards;
}

// Gleicht den gespeicherten Lernfortschritt mit den aktuell aus der CSV
// geladenen Karten ab (per ID statt per Objekt-Snapshot). So bleiben
// Lernstände auch erhalten, wenn die CSV-Datei nachträglich ergänzt oder
// korrigiert wird - neue Karten landen automatisch in Stufe 1, entfernte
// Karten verschwinden aus dem Fortschritt.
// Rückgabewert: true, wenn bereits performFullReset() (inkl. startLearning) ausgelöst wurde.
function reconcileProgress(saved) {
    const byId = new Map(allCards.map(c => [c.id, c]));
    const known = new Set();

    function rebuild(savedStage) {
        const result = [];
        for (const oldCard of (savedStage || [])) {
            const fresh = byId.get(oldCard && oldCard.id);
            if (fresh) {
                // wrongCount aus dem gespeicherten Fortschritt übernehmen, sonst
                // würde die Gewichtung in pickNextCard() nach jedem Neuladen verloren gehen.
                result.push({ ...fresh, wrongCount: (oldCard && oldCard.wrongCount) || 0 });
                known.add(fresh.id);
            }
        }
        return result;
    }

    stage1 = rebuild(saved.stage1);
    stage2 = rebuild(saved.stage2);
    stage3 = rebuild(saved.stage3);
    recentShown = [];

    const neueKarten = allCards.filter(c => !known.has(c.id));
    stage1.push(...shuffle(neueKarten));

    // Nur wenn wirklich alle aktuellen Karten in Stufe 3 sind (keine neuen,
    // keine offenen) -> Reset anbieten.
    if (stage1.length === 0 && stage2.length === 0 && stage3.length > 0) {
        if (confirm("Du hast diese Datei bereits abgeschlossen! Möchtest du von vorne beginnen?")) {
            performFullReset();
            return true;
        }
    }
    return false;
}

document.getElementById("loadBtn").addEventListener("click", async () => {
    csvFilename = document.getElementById("csvSelect").value;
    direction = document.getElementById("directionSelect").value;
    if (!csvFilename) return;

    const text = await fetch(csvFilename, { cache: "no-store" }).then(r => r.text());
    allCards = parseCSV(text, csvFilename);

    const body = new FormData();
    body.append('action', 'load');
    body.append('csvFile', csvFilename);
    const res = await fetch('', { method: 'POST', body });
    const saved = await res.json();

    let handled = false;
    if (saved && saved.stage1) {
        handled = reconcileProgress(saved);
    } else {
        performFullReset(false);
    }

    if (!handled) startLearning();
});

function performFullReset(doSave = true) {
    stage1 = shuffle(allCards.map(c => ({...c})));
    stage2 = [];
    stage3 = [];
    recentShown = [];
    if(doSave) saveProgress().then(startLearning);
    else startLearning();
}

function startLearning() {
    document.getElementById("setup-area").style.display = "none";
    document.getElementById("card-area").style.display = "block";
    pickNextCard();
}

// Wählt die nächste Karte gewichtet aus Stufe 1+2 statt aus einem stumpf
// gemischten Stapel: Stufe-1-Karten (noch nicht einmal richtig) sind doppelt
// so wahrscheinlich wie Stufe-2-Karten, und jeder Fehlversuch erhöht das
// Gewicht zusätzlich - schwierige Karten kommen so gezielt öfter dran.
// Ein Cooldown-Fenster (recentShown) schließt zuletzt gezeigte Karten kurz
// aus, damit ein rein zufälliger Treffer nicht sofort wiederholt wird oder
// sich Karten aus derselben Kategorie sichtbar häufen - genau das wirkt bei
// echtem Gleichverteilungs-Zufall oft "unzufällig", obwohl es korrekt ist.
function pickNextCard() {
    const entries = [
        ...stage1.map(c => ({ card: c, weight: 2 * (1 + (c.wrongCount || 0)) })),
        ...stage2.map(c => ({ card: c, weight: 1 * (1 + (c.wrongCount || 0)) })),
    ];

    if (entries.length === 0) {
        // Falls wirklich gar nichts mehr da ist -> Fertig!
        document.getElementById("card-area").innerHTML = "<h2>🎉 Alles gelernt!</h2><button onclick='location.reload()'>Zum Hauptmenü</button>";
        return;
    }

    const cooldownSize = Math.min(recentShown.length, Math.max(0, entries.length - 1));
    const recentIds = new Set(recentShown.slice(-cooldownSize));
    let candidates = entries.filter(e => !recentIds.has(e.card.id));
    if (candidates.length === 0) candidates = entries;

    const total = candidates.reduce((sum, e) => sum + e.weight, 0);
    let r = Math.random() * total;
    let chosen = candidates[candidates.length - 1];
    for (const e of candidates) {
        r -= e.weight;
        if (r <= 0) { chosen = e; break; }
    }
    currentCard = chosen.card;

    recentShown.push(currentCard.id);
    // Bewusst klein und von der Deckgröße (fast) unabhängig: Ein Cooldown von
    // der halben Stapelgröße würde bei großen Decks die Gewichtung (wrongCount)
    // dominieren und effektiv aushebeln, da er selbst zur Obergrenze für die
    // Wiederholungsrate wird, bevor das Gewicht überhaupt greifen kann.
    const maxCooldown = Math.min(15, Math.max(1, Math.floor(entries.length / 5)));
    while (recentShown.length > maxCooldown) recentShown.shift();

    // UI Update
    document.getElementById("meta").textContent = currentCard.cat;
    document.getElementById("term").textContent = (direction === "begriff") ? currentCard.term : currentCard.def;
    document.getElementById("definition").textContent = (direction === "begriff") ? currentCard.def : currentCard.term;
    document.getElementById("source").textContent = currentCard.src ? "Quelle: " + currentCard.src : "";
    
    document.getElementById("definition").style.display = "none";
    document.getElementById("showBtn").style.display = "block";
    document.getElementById("answer-options").style.display = "none";
    
    document.getElementById("s1").textContent = stage1.length;
    document.getElementById("s2").textContent = stage2.length;
    document.getElementById("s3").textContent = stage3.length;
}

document.getElementById("showBtn").addEventListener("click", () => {
    document.getElementById("definition").style.display = "block";
    document.getElementById("showBtn").style.display = "none";
    document.getElementById("answer-options").style.display = "flex";
});

document.getElementById("rightBtn").addEventListener("click", () => {
    const id = currentCard.id;
    // Verschiebe Karte in der Logik
    if (stage1.some(c => c.id === id)) {
        stage1 = stage1.filter(c => c.id !== id);
        stage2.push(currentCard);
    } else {
        stage2 = stage2.filter(c => c.id !== id);
        stage3.push(currentCard);
    }
    // Sofort weiter zur nächsten Karte - nicht auf den Netzwerk-Roundtrip warten.
    // Das Speichern läuft im Hintergrund; das entkoppelt gleichzeitig zwei
    // schnell aufeinanderfolgende Klicks, da currentCard schon aktualisiert ist,
    // bevor ein zweiter Klick überhaupt verarbeitet werden könnte.
    pickNextCard();
    saveProgress().catch(err => console.error("Fortschritt konnte nicht gespeichert werden:", err));
});

document.getElementById("wrongBtn").addEventListener("click", () => {
    const id = currentCard.id;
    currentCard.wrongCount = (currentCard.wrongCount || 0) + 1;
    // Wenn in Stufe 2, zurück zu Stufe 1
    if (stage2.some(c => c.id === id)) {
        stage2 = stage2.filter(c => c.id !== id);
        stage1.push(currentCard);
    }
    // Die Karte bleibt kurzzeitig durchs Cooldown-Fenster (recentShown) von der
    // Auswahl ausgeschlossen, hat aber wegen des erhöhten wrongCount ab jetzt
    // ein höheres Gewicht und kommt dadurch tendenziell schneller wieder dran.
    pickNextCard();
    saveProgress().catch(err => console.error("Fortschritt konnte nicht gespeichert werden:", err));
});

document.getElementById("homeBtn").addEventListener("click", () => {
    location.reload();
});

document.getElementById("resetBtn").addEventListener("click", () => {
    if (confirm("Wirklich den gesamten Fortschritt für diese Datei löschen?")) {
        performFullReset();
    }
});
</script>
</body>
</html>
