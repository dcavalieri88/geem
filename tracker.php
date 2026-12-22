<?php
// SPDX-License-Identifier: AGPL-3.0-only
// GEEM Hub - Copyright (C) 2026 GEEM Hub contributors
require_once __DIR__ . '/classes/Security.php';
geem_session_start();

ini_set('display_errors', 0);
error_reporting(E_ALL);

$pdo = null;

if (file_exists(__DIR__ . '/classes/DB.php')) {
    require_once __DIR__ . '/classes/DB.php';
    if (class_exists('DB') && method_exists('DB', 'pdo')) {
        try { $pdo = DB::pdo(); } catch (Throwable $t) {}
    }
}

if (!$pdo && file_exists(__DIR__ . '/classes/User.php')) {
    require_once __DIR__ . '/classes/User.php';
    if (class_exists('DB') && method_exists('DB', 'pdo')) {
        try { $pdo = DB::pdo(); } catch (Throwable $t) {}
    }
}

if (!$pdo && file_exists(__DIR__ . '/config/local.php')) {
    require_once __DIR__ . '/config/local.php';
}

if (!$pdo) {
    die("<div style='font-family:sans-serif; text-align:center; padding:30px;'><h2>Errore Database</h2><p>Impossibile connettersi al database.</p></div>");
}

$token = $_GET['token'] ?? '';

if (empty($token)) {
    die("<div style='font-family:sans-serif; text-align:center; padding:30px;'><h2>Accesso Negato</h2><p>Token mancante.</p></div>");
}

$operatore = null;

try {
    $stmtTok = $pdo->prepare("
        SELECT st.squad_id, st.intervento_id, st.token, st.pin, st.token_scadenza AS scadenza
        FROM squad_tokens st
        WHERE st.token = ?
    ");
    $stmtTok->execute([$token]);
    $tokData = $stmtTok->fetch(PDO::FETCH_ASSOC);

    if (!$tokData) {
        die("<div style='font-family:sans-serif; text-align:center; padding:30px;'><h2>Accesso Negato</h2><p>Token non valido o link inesistente.</p></div>");
    }

    if (empty($tokData['scadenza']) || strtotime($tokData['scadenza']) < time()) {
        die("<div style='font-family:sans-serif; text-align:center; padding:30px;'><h2>Link Scaduto</h2><p>Questo link di lavoro è scaduto. Contatta la Sala Operativa.</p></div>");
    }

    $sqId = $tokData['squad_id'];
    $intId = $tokData['intervento_id'];

    $stmtSq = $pdo->prepare("SELECT * FROM event_squads WHERE id = ?");
    $stmtSq->execute([$sqId]);
    $sqData = $stmtSq->fetch(PDO::FETCH_ASSOC);

    if (!$sqData) {
        die("<div style='font-family:sans-serif; text-align:center; padding:30px;'><h2>Errore Squadra</h2><p>Squadra non trovata nel sistema.</p></div>");
    }

    $codice = trim($sqData['codice_squadra'] ?? $sqData['codice'] ?? $sqData['sigla'] ?? '');
    $nomeSquadra = $sqData['nome_squadra'] ?? 'Squadra';
    $nomeDisplay = $codice !== '' ? ($codice . ' | ' . $nomeSquadra) : $nomeSquadra;

    $intData = null;
    if ($intId) {
        try {
            $stI = $pdo->prepare("SELECT * FROM interventi WHERE id = ?");
            $stI->execute([$intId]);
            $intData = $stI->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {}
    }

    $operatore = [
        'operatore_id' => $sqId,
        'nome' => $nomeDisplay,
        'pin' => $tokData['pin'],
        'titolo_attivita' => $intData['titolo_attivita'] ?? 'Nessun intervento assegnato',
        'indirizzo_destinazione' => $intData['indirizzo'] ?? '',
        'contatto_nome' => $intData['contatto_nome'] ?? '',
        'contatto_telefono' => $intData['contatto_telefono'] ?? '',
        'note' => $intData['note'] ?? ''
    ];

} catch (Throwable $e) {
    die("<div style='font-family:sans-serif; text-align:center; padding:30px;'><h2>Errore lettura dati</h2><p>" . htmlspecialchars($e->getMessage()) . "</p></div>");
}

$pinError = '';
$sessionKey = 'auth_pin_' . $token;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['pin_input'])) {
    $attemptKey = 'pin_attempts_' . hash('sha256', $token);
    $lockKey = 'pin_locked_until_' . hash('sha256', $token);
    if (!empty($_SESSION[$lockKey]) && $_SESSION[$lockKey] > time()) {
        $pinError = 'Troppi tentativi PIN. Riprova tra qualche minuto.';
    } else {
        $insertedPin = trim($_POST['pin_input']);
        if (hash_equals((string)$operatore['pin'], $insertedPin)) {
            $_SESSION[$sessionKey] = true;
            unset($_SESSION[$attemptKey], $_SESSION[$lockKey]);
            session_regenerate_id(true);
        } else {
            $_SESSION[$attemptKey] = (int)($_SESSION[$attemptKey] ?? 0) + 1;
            if ($_SESSION[$attemptKey] >= 5) {
                $_SESSION[$lockKey] = time() + 15 * 60;
                $_SESSION[$attemptKey] = 0;
                $pinError = 'Troppi tentativi PIN. Riprova tra 15 minuti.';
            } else {
                $pinError = 'PIN errato. Riprova.';
            }
        }
    }
}

$isAuthenticated = $_SESSION[$sessionKey] ?? false;

$numeroSalaOperativa = preg_replace('/[^0-9+]/', '', (string)(getenv('GEEM_SALA_TELEFONO') ?: ''));
$linkWhatsApp = $numeroSalaOperativa !== '' ? 'https://wa.me/' . ltrim($numeroSalaOperativa, '+') : '';
?>
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Scheda Lavoro Operatore</title>
        <link rel="stylesheet" href="assets/geem.css?v=20261217e">
    <style>
        * { box-sizing: border-box; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; }
        body { background-color: #f4f6f9; padding: 15px; margin: 0; display: flex; justify-content: center; }
        .container { background: #ffffff; padding: 20px; border-radius: 12px; width: 100%; max-width: 480px; box-shadow: 0 4px 10px rgba(0,0,0,0.05); }
        h1 { font-size: 18px; color: #0f172a; margin-top: 0; text-align: center; }
        
        .pin-box { background: #f8fafc; border: 1px solid #cbd5e1; border-radius: 8px; padding: 20px; text-align: center; margin-top: 15px; }
        .pin-input { font-size: 24px; letter-spacing: 5px; text-align: center; width: 160px; padding: 10px; border: 2px solid #E30613; border-radius: 6px; margin: 15px 0; font-weight: bold; }
        .btn-unlock { width: 100%; padding: 12px; background: #E30613; color: #fff; border: none; border-radius: 6px; font-weight: bold; font-size: 15px; cursor: pointer; }
        .error-msg { color: #dc2626; font-weight: bold; font-size: 13px; margin-top: 10px; }

        .info-card { background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 15px; margin-bottom: 20px; text-align: left; }
        .info-card h3 { margin-top: 0; font-size: 14px; color: #E30613; text-transform: uppercase; border-bottom: 1px solid #cbd5e1; padding-bottom: 5px; font-weight: bold; }
        .info-row { margin-bottom: 10px; font-size: 14px; color: #334155; line-height: 1.4; }
        .info-row strong { color: #0f172a; }
        
        .btn-nav-universal { 
            display: block;
            width: 100%; 
            padding: 12px; 
            background: #2563eb; 
            color: #ffffff; 
            text-align: center; 
            border: none;
            font-weight: bold; 
            border-radius: 6px; 
            font-size: 14px; 
            margin-top: 10px;
            cursor: pointer;
            text-decoration: none;
        }
        
        .btn-action { display: block; width: 100%; padding: 10px; color: #fff; text-align: center; text-decoration: none; font-weight: bold; border-radius: 6px; font-size: 13px; margin-top: 6px; }
        .btn-call-loco { background-color: #475569; }
        .btn-call-sala { background-color: #0284c7; flex: 1; }
        .btn-wa-sala { background-color: #25d366; flex: 1; }

        .nav-buttons { display: flex; gap: 10px; margin-top: 5px; }

        .btn-group { display: flex; flex-direction: column; gap: 10px; margin-top: 15px; }
        .btn { width: 100%; padding: 15px; font-size: 15px; font-weight: bold; border: none; border-radius: 8px; cursor: pointer; color: #ffffff; }
        .btn-posizione-attuale { background-color: #3b82f6; } /* Stile dedicato per il nuovo pulsante */
        .btn-operativo { background-color: #0284c7; }
        .btn-partito { background-color: #d97706; }
        .btn-arrivato { background-color: #16a34a; }
        .btn-ripartito { background-color: #9333ea; }
        .btn-rientrato { background-color: #475569; }
        .btn-non-operativo { background-color: #dc2626; }
        
        #status-box { margin-top: 15px; padding: 12px; border-radius: 8px; font-weight: bold; display: none; text-align: center; font-size: 13px; line-height: 1.4; }
        .status-info { background: #e0f2fe; color: #0369a1; }
        .status-success { background: #dcfce7; color: #15803d; }
        .status-error { background: #fee2e2; color: #b91c1c; }
        .status-warning { background: #fef3c7; color: #b45309; }
        .section-divider { border-top: 1px solid #cbd5e1; margin: 12px 0; padding-top: 8px; }
    </style>
<link rel="stylesheet" href="assets/design-system.css?v=20261222grafica3">
<script defer src="assets/accessibility.js?v=20261222grafica3"></script>
</head>
<body>

<div class="container">
    <h1>Squadra: <?php echo htmlspecialchars($operatore['nome']); ?></h1>

    <?php if (!$isAuthenticated): ?>
        <div class="pin-box">
            <h3 style="margin:0; color:#0f172a;">Accesso Protetto</h3>
            <p style="font-size:13px; color:#64748b; margin-top:5px;">Inserisci il PIN numerico a 6 cifre comunicato dalla Sala Operativa.</p>
            <form method="POST">
<?= geem_csrf_field() ?>
                <input type="text" name="pin_input" class="pin-input" maxlength="6" pattern="[0-9]*" inputmode="numeric" required placeholder="000000" autofocus>
                <button type="submit" class="btn-unlock">Sblocca Scheda</button>
            </form>
            <?php if ($pinError): ?>
                <div class="error-msg"><?php echo htmlspecialchars($pinError); ?></div>
            <?php endif; ?>
        </div>
    <?php else: ?>

        <div class="info-card">
            <h3>Dettagli Incarico</h3>

            <div class="info-row">
                <strong>Attività:</strong> <?php echo htmlspecialchars($operatore['titolo_attivita']); ?>
            </div>

            <?php if (!empty($operatore['note'])): ?>
                <div class="info-row" style="background:#fff; padding:8px; border-radius:4px; border:1px solid #e2e8f0;">
                    <strong>Note Operative:</strong><br><?php echo nl2br(htmlspecialchars($operatore['note'])); ?>
                </div>
            <?php endif; ?>

            <?php if (!empty($operatore['contatto_nome']) || !empty($operatore['contatto_telefono'])): ?>
                <div class="info-row">
                    <strong>Referente in Loco:</strong> <?php echo htmlspecialchars($operatore['contatto_nome']); ?>
                    <?php if (!empty($operatore['contatto_telefono'])): ?>
                        <a href="tel:<?php echo htmlspecialchars($operatore['contatto_telefono']); ?>" class="btn-action btn-call-loco">📞 Chiama Referente in Loco (<?php echo htmlspecialchars($operatore['contatto_telefono']); ?>)</a>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <?php if (!empty($operatore['indirizzo_destinazione'])): ?>
                <div class="info-row" style="margin-top:10px;">
                    <strong>Destinazione:</strong><br><?php echo htmlspecialchars($operatore['indirizzo_destinazione']); ?>
                </div>
                <button type="button" class="btn-nav-universal" onclick="apriNavigatore('<?php echo addslashes($operatore['indirizzo_destinazione']); ?>')">
                    🧭 Avvia Navigatore
                </button>
            <?php endif; ?>

            <div class="section-divider">
                <strong style="font-size:13px; color:#0f172a;">Supporto Sala Operativa:</strong>
                <div class="nav-buttons">
                    <?php if ($numeroSalaOperativa !== ''): ?><a href="tel:<?php echo htmlspecialchars($numeroSalaOperativa); ?>" class="btn-action btn-call-sala">📞 Chiama Sala</a><?php endif; ?>
                    <?php if ($linkWhatsApp !== ''): ?><a href="<?php echo htmlspecialchars($linkWhatsApp); ?>" target="_blank" class="btn-action btn-wa-sala">💬 WhatsApp Sala</a><?php endif; ?>
                </div>
            </div>
        </div>

        <p style="font-size:13px; color:#64748b; text-align:center;">Seleziona lo stato per registrare la tua posizione GPS:</p>

        <div class="btn-group">
            <button class="btn btn-posizione-attuale" onclick="inviaStato('POSIZIONE ATTUALE')">POSIZIONE ATTUALE</button>
            <button class="btn btn-operativo" onclick="inviaStato('OPERATIVO')">OPERATIVO</button>
            <button class="btn btn-partito" onclick="inviaStato('PARTITO')">PARTITO</button>
            <button class="btn btn-arrivato" onclick="inviaStato('ARRIVATO')">ARRIVATO</button>
            <button class="btn btn-ripartito" onclick="inviaStato('RIPARTITO')">RIPARTITO</button>
            <button class="btn btn-rientrato" onclick="inviaStato('RIENTRATO IN SEDE')">RIENTRATO IN SEDE</button>
            <button class="btn btn-non-operativo" onclick="inviaStato('NON OPERATIVO')">NON OPERATIVO</button>
        </div>

        <div id="status-box"></div>

        <script>
        const tokenOperatore = "<?php echo htmlspecialchars($token); ?>";

        function apriNavigatore(indirizzo) {
            if (!indirizzo) return;
            const query = encodeURIComponent(indirizzo);
            const isIOS = /iPad|iPhone|iPod/.test(navigator.userAgent) && !window.MSStream;
            if (isIOS) {
                window.open('https://maps.apple.com/?daddr=' + query, '_blank');
            } else {
                window.open('https://www.google.com/maps/dir/?api=1&destination=' + query, '_blank');
            }
        }

        function inviaStato(stato) {
            const statusBox = document.getElementById('status-box');
            const buttons = document.querySelectorAll('.btn');

            if (!navigator.geolocation) {
                mostraStato('Geolocalizzazione non supportata dal tuo dispositivo', 'error');
                return;
            }

            buttons.forEach(b => b.disabled = true);
            mostraStato('Rilevamento GPS in corso...', 'info');

            navigator.geolocation.getCurrentPosition(
                (position) => {
                    const acc = position.coords.accuracy;

                    const payload = {
                        token: tokenOperatore,
                        stato: stato,
                        latitude: position.coords.latitude,
                        longitude: position.coords.longitude,
                        accuracy: acc
                    };

                    fetch('invia_stato.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify(payload)
                    })
                    .then(res => res.json())
                    .then(data => {
                        if (data.success) {
                            if (acc > 300) {
                                mostraStato('Stato "' + stato + '" inviato con successo, ma attenzione: segnale approssimativo (scarto di ' + Math.round(acc) + 'm).', 'warning');
                            } else {
                                mostraStato('Stato "' + stato + '" inviato con precisione di ' + Math.round(acc) + 'm alle ' + data.orario, 'success');
                            }
                        } else {
                            mostraStato('Errore: ' + data.message, 'error');
                        }
                    })
                    .catch(() => mostraStato('Errore di connessione', 'error'))
                    .finally(() => buttons.forEach(b => b.disabled = false));
                },
                (error) => {
                    buttons.forEach(b => b.disabled = false);
                    let msg = 'Errore GPS';
                    if (error.code === 1) msg = 'Permesso GPS negato dal telefono';
                    if (error.code === 2) msg = 'Segnale GPS non disponibile';
                    if (error.code === 3) msg = 'Tempo di attesa GPS scaduto';
                    mostraStato(msg, 'error');
                },
                { enableHighAccuracy: true, timeout: 20000, maximumAge: 30000 }
            );
        }

        function mostraStato(msg, tipo) {
            const box = document.getElementById('status-box');
            box.style.display = 'block';
            box.className = 'status-' + tipo;
            box.innerText = msg;
        }
        </script>
    <?php endif; ?>
</div>

</body>
</html>