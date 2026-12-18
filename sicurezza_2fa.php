<?php
// SPDX-License-Identifier: AGPL-3.0-only
// GEEM Hub - Copyright (C) 2026 GEEM Hub contributors
require_once __DIR__ . '/classes/Security.php';
geem_session_start();
require_once __DIR__ . '/classes/User.php';
require_once __DIR__ . '/classes/Totp.php';
if (!isset($_SESSION['user_id'])) { header('Location: login.php'); exit; }
header('Cache-Control: private, no-store');
$pdo = DB::pdo(); $userId = (int)$_SESSION['user_id'];
$stmt = $pdo->prepare('SELECT username, password FROM users WHERE id=? AND active=1'); $stmt->execute([$userId]); $me = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$me) { header('Location: login.php'); exit; }
$message=''; $error=''; $recoveryCodes=[]; $pendingSecret=null;
$verifyPassword = static fn(string $p): bool => $p !== '' && password_verify($p, $me['password']);
if ($_SERVER['REQUEST_METHOD']==='POST') {
    $action = $_POST['action'] ?? '';
    if ($action==='start') {
        if (!$verifyPassword($_POST['password'] ?? '')) $error='Password non corretta.';
        elseif (Totp::isEnabled($userId)) $error='Autenticazione a due fattori gia attiva.';
        else { try { $pendingSecret=Totp::beginEnrollment($userId); User::audit('totp_enrollment_started','user',$userId); } catch (Throwable $e) { $error='Impossibile avviare attivazione. Riprova.'; } }
    } elseif ($action==='confirm') {
        $codes = Totp::confirmEnrollment($userId, $_POST['code'] ?? '');
        if ($codes === null) { $error='Codice non valido o scaduto. Inquadra di nuovo il QR e riprova.'; $pendingSecret=Totp::pendingSecret($userId); }
        else { $recoveryCodes=$codes; $message='Autenticazione a due fattori attivata.'; User::audit('totp_enabled','user',$userId); }
    } elseif ($action==='disable') {
        if (!$verifyPassword($_POST['password'] ?? '')) $error='Password non corretta.';
        elseif (!Totp::verifyLogin($userId, $_POST['code'] ?? '')) $error='Codice di autenticazione o recupero non valido.';
        else { Totp::disable($userId); $message='Autenticazione a due fattori disattivata.'; User::audit('totp_disabled','user',$userId); }
    }
}
if ($pendingSecret===null && !Totp::isEnabled($userId)) $pendingSecret=Totp::pendingSecret($userId);
$enabled=Totp::isEnabled($userId);
$pendingExpiresAt=$pendingSecret ? Totp::pendingExpiresAt($userId) : null;
$label = $me['username'] . (!empty($_SESSION['comitato_nome']) ? ' - ' . $_SESSION['comitato_nome'] : ' - Amministrazione Generale');
$otpauth = $pendingSecret ? 'otpauth://totp/'.rawurlencode(Totp::APP_NAME.':'.$label).'?secret='.$pendingSecret.'&issuer='.rawurlencode(Totp::APP_NAME).'&algorithm=SHA1&digits=6&period=30' : '';
function e($s){ return htmlspecialchars((string)$s,ENT_QUOTES,'UTF-8'); }
?>
<!DOCTYPE html><html lang="it"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Sicurezza 2FA • <?= e(Totp::APP_NAME) ?></title><link rel="stylesheet" href="assets/geem.css?v=20261218totp2">
<style>.wrap{max-width:680px;margin:32px auto;padding:0 16px}.card{background:#fff;border:1px solid #d2d2d7;border-radius:16px;padding:24px;margin-bottom:18px}.qr{width:min(280px,90vw);margin:16px auto;background:#fff;line-height:0}.qr svg{display:block;width:100%;height:auto;max-width:280px}.field{width:100%;padding:12px;border:1px solid #d2d2d7;border-radius:8px;font-size:16px;margin:6px 0 14px}.btn{background:#E30613;color:#fff;border:0;border-radius:8px;padding:13px 18px;font-weight:700;width:100%;min-height:48px}.msg{background:#f0fdf4;border:1px solid #bbf7d0;padding:14px;border-radius:10px;margin-bottom:16px}.err{background:#fef2f2;border:1px solid #fecaca;padding:14px;border-radius:10px;margin-bottom:16px}.warn{background:#fff7ed;border:1px solid #fed7aa;padding:14px;border-radius:10px}.codes{display:grid;grid-template-columns:1fr 1fr;gap:10px;font-family:monospace;font-size:1.05rem;margin:14px 0}.codes span{background:#f5f5f7;padding:12px;border-radius:8px;text-align:center}code{overflow-wrap:anywhere}@media(max-width:480px){.codes{grid-template-columns:1fr}}</style></head>
<body><?php include 'nav.php'; ?><main class="wrap"><h1>Autenticazione a due fattori</h1>
<p>Protezione facoltativa con Google Authenticator, Microsoft Authenticator o altra app compatibile TOTP. Nessun costo e nessun servizio esterno.</p>
<?php if($message): ?><div class="msg"><?=e($message)?></div><?php endif; ?><?php if($error): ?><div class="err"><?=e($error)?></div><?php endif; ?>
<?php if($recoveryCodes): ?><section class="card"><h2>Conserva i codici di recupero</h2><div class="warn"><strong>Importante:</strong> questi 8 codici sono mostrati una sola volta. Stampali o conservali in un luogo sicuro, separato dal telefono. Ogni codice funziona una sola volta se perdi l'app authenticator. Senza codici, un altro amministratore dovra azzerare la tua 2FA.</div><div class="codes"><?php foreach($recoveryCodes as $c): ?><span><?=e($c)?></span><?php endforeach; ?></div></section><?php endif; ?>
<?php if($enabled): ?><section class="card"><h2>2FA attiva</h2><p>Al login, dopo la password, ti verra chiesto il codice dell'app oppure un codice di recupero.</p>
<form method="post"><?=geem_csrf_field()?><input type="hidden" name="action" value="disable"><label>Password<input class="field" type="password" name="password" required autocomplete="current-password"></label><label>Codice app o recupero<input class="field" name="code" required autocomplete="one-time-code" autocapitalize="characters"></label><button class="btn" onclick="return confirm('Disattivare autenticazione a due fattori?')">Disattiva 2FA</button></form></section>
<?php elseif($pendingSecret): ?><section class="card" id="totp-pending"><h2>1. Inquadra il QR code</h2><p>Apri Google Authenticator o Microsoft Authenticator, aggiungi un account e inquadra il codice.</p><div class="warn"><strong>Questo QR scade tra <span id="totp-countdown">5:00</span>.</strong> <span id="totp-expiry-warning">Se scade, dovrai generare un nuovo QR code.</span></div><div class="qr"><?=Totp::qrSvg($otpauth)?></div><p>Se non puoi inquadrare, inserisci manualmente questa chiave:</p><p><code><?=e($pendingSecret)?></code></p><h2>2. Conferma</h2><form method="post"><?=geem_csrf_field()?><input type="hidden" name="action" value="confirm"><label>Codice di 6 cifre<input class="field" name="code" inputmode="numeric" pattern="[0-9 ]{6,7}" required autocomplete="one-time-code"></label><button class="btn">Attiva 2FA</button></form></section>
<?php else: ?><section class="card"><h2>Attiva la 2FA</h2><p>Conferma la password per generare il QR code. L'attivazione avviene solo dopo la verifica del primo codice.</p><form method="post"><?=geem_csrf_field()?><input type="hidden" name="action" value="start"><label>Password<input class="field" type="password" name="password" required autocomplete="current-password"></label><button class="btn">Genera QR code</button></form></section><?php endif; ?>
<section class="card"><h2>Scarica un'app authenticator gratuita</h2><p>Usa solo le app ufficiali. GEEM Hub non invia il segreto TOTP a Google o Microsoft: il QR viene generato localmente.</p><ul>
<li><strong>Google Authenticator</strong>: <a href="https://play.google.com/store/apps/details?id=com.google.android.apps.authenticator2&hl=it" target="_blank" rel="noopener noreferrer">Android</a> · <a href="https://apps.apple.com/it/app/google-authenticator/id388497605" target="_blank" rel="noopener noreferrer">iPhone/iPad</a></li>
<li><strong>Microsoft Authenticator</strong>: <a href="https://play.google.com/store/apps/details?id=com.azure.authenticator&hl=it" target="_blank" rel="noopener noreferrer">Android</a> · <a href="https://apps.apple.com/it/app/microsoft-authenticator/id983156458" target="_blank" rel="noopener noreferrer">iPhone/iPad</a></li></ul></section>
<section class="card"><h2>Se perdi il telefono</h2><p>Usa uno degli 8 codici di recupero. Se non li hai, chiedi a un altro amministratore di azzerare la tua 2FA da Gestione Utenti. Non esiste un bypass pubblico sul sito.</p></section>
</main><?php if($pendingSecret && $pendingExpiresAt): ?><script>(function(){var expires=<?=(int)$pendingExpiresAt?>*1000;var el=document.getElementById('totp-countdown');var warn=document.getElementById('totp-expiry-warning');var box=el?el.closest('.warn'):null;function tick(){var left=Math.max(0,Math.ceil((expires-Date.now())/1000));var m=Math.floor(left/60);var sec=('0'+(left%60)).slice(-2);if(el)el.textContent=m+':'+sec;if(left>0&&left<60){if(box){box.style.background='#fef2f2';box.style.borderColor='#fca5a5';box.style.color='#991b1b';}if(warn)warn.textContent='Attenzione: manca meno di un minuto, completa subito la conferma.';}if(left<=0){var pending=document.getElementById('totp-pending');if(pending){pending.innerHTML='<h2>QR code scaduto</h2><p>Il codice di configurazione non è più valido. Genera un nuovo QR code e inquadralo entro 5 minuti.</p><button class="btn" type="button" onclick="window.location.reload()">Rigenera QR code</button>';}return;}setTimeout(tick,1000);}tick();})();</script><?php endif; ?></body></html>
