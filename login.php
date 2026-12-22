<?php
require_once __DIR__ . '/classes/Security.php';
geem_session_start();
require_once __DIR__ . '/classes/User.php';
require_once __DIR__ . '/classes/Tenant.php';
require_once __DIR__ . '/classes/Totp.php';
require_once __DIR__ . '/classes/PasswordPolicy.php';
require_once __DIR__ . '/classes/PasswordReset.php';
require_once __DIR__ . '/classes/OrganizationType.php';
OrganizationType::ensureSchema();
PasswordReset::ensureSchema();

$err = '';
if (!empty($_SESSION['user_id']) && $_SERVER['REQUEST_METHOD'] === 'GET') {
    header('Location: dashboard.php');
    exit;
}
if (isset($_GET['csrf'])) {
    $err = 'La pagina di accesso era scaduta. Inserisci di nuovo le credenziali.';
}
if (isset($_GET['timeout'])) {
    $err = 'Sessione scaduta per inattivita. Accedi di nuovo.';
}
$msg = '';

if (!function_exists('e')) {
    function e($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
}

if (isset($_GET['logout'])) {
    $msg = 'Disconnessione effettuata con successo.';
}

$comitati = Tenant::getAll();
$orgTypes = OrganizationType::all();
$selectedType = OrganizationType::normalize($_POST['tipo_organizzazione'] ?? $_GET['tipo'] ?? $_COOKIE['geem_last_tipo'] ?? OrganizationType::CROCE_ROSSA);
if (($_GET['comitato'] ?? '') === 'admin_generale' || ($_POST['comitato_id'] ?? '') === 'admin_generale') $selectedType = OrganizationType::CROCE_ROSSA;

// Determine selected comitato
$selectedComitato = $_POST['comitato_id'] ?? $_GET['comitato'] ?? $_COOKIE['geem_last_comitato'] ?? '';

// Build map of logo URLs for JS dynamic logo update
$comitatiLogos = [
    'admin_generale' => Tenant::DEFAULT_LOGO
];
foreach ($comitati as $c) {
    $comitatiLogos[(string)$c['id']] = Tenant::logoPathFromRow($c);
}

// Current logo to display
$currentLogo = Tenant::DEFAULT_LOGO;
if ($selectedComitato !== '' && isset($comitatiLogos[(string)$selectedComitato])) {
    $currentLogo = $comitatiLogos[(string)$selectedComitato];
}

$explicitType = $_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['tipo']) && OrganizationType::isValid((string)$_GET['tipo']);
foreach ($comitati as $c) {
    if ((string)$selectedComitato === (string)$c['id']) {
        $committeeType = OrganizationType::normalize($c['tipo_organizzazione'] ?? null);
        if ($explicitType && $committeeType !== $selectedType) {
            $selectedComitato = '';
            $currentLogo = Tenant::DEFAULT_LOGO;
        } elseif (!$explicitType) {
            $selectedType = $committeeType;
        }
    }
}
$totpPending = !empty($_SESSION['totp_pending']) && is_array($_SESSION['totp_pending']);
if ($totpPending && (int)($_SESSION['totp_pending']['expires'] ?? 0) < time()) { unset($_SESSION['totp_pending']); $totpPending=false; $err='Verifica scaduta. Accedi di nuovo.'; }
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'totp_verify') {
    if (!$totpPending) $err='Verifica scaduta. Accedi di nuovo.';
    else {
        $pending=$_SESSION['totp_pending']; $selectedComitato=(string)$pending['selected_comitato']; $selectedType=OrganizationType::normalize($pending['tipo_organizzazione'] ?? $selectedType);
        $pendingUser=User::getById((int)$pending['user_id']);
        $contextOk=$pendingUser && !empty($pendingUser['active']) && (($selectedComitato==='admin_generale' && $pendingUser['comitato_id']===null) || ($selectedComitato!=='admin_generale' && (int)$pendingUser['comitato_id']===(int)$selectedComitato));
        if (!$contextOk) { unset($_SESSION['totp_pending']); $totpPending=false; $err='Credenziali non valide per il contesto selezionato.'; }
        elseif (Totp::verifyLogin((int)$pending['user_id'], $_POST['totp_code'] ?? '')) {
            unset($_SESSION['totp_pending']); session_regenerate_id(true);
            $_SESSION['user_id']=$pendingUser['id']; $_SESSION['session_version']=(int)($pendingUser['session_version'] ?? 1); $_SESSION['role']=$pendingUser['role_name']; $_SESSION['role_id']=$pendingUser['role_id']; $_SESSION['nome']=$pendingUser['nome']; $_SESSION['cognome']=$pendingUser['cognome'] ?? '';
            $_SESSION['account_comitato_id']=$pendingUser['comitato_id']===null?null:(int)$pendingUser['comitato_id'];
            if ($selectedComitato==='admin_generale') { $_SESSION['auth_context']='generale'; $_SESSION['is_general_admin']=true; Tenant::setCurrent(null); }
            else { $_SESSION['auth_context']='comitato'; $_SESSION['is_general_admin']=false; Tenant::setCurrent((int)$selectedComitato); }
            $_SESSION['login_time']=time(); $_SESSION['last_activity']=time(); unset($_SESSION['csrf_token']);
            User::recordLoginAttempt($pending['username'], true); User::audit('login_success_totp','user',$pendingUser['id']);
            setcookie('geem_last_comitato',$selectedComitato,time()+3600*24*30,'/'); setcookie('geem_last_tipo',$selectedType,time()+3600*24*30,'/');
            $_SESSION['must_change_password']=PasswordPolicy::mustChange((int)$pendingUser['id']); header('Location: '.($_SESSION['must_change_password']?'cambia_password.php':'dashboard.php')); exit;
        } else {
            $_SESSION['totp_pending']['attempts']=(int)($pending['attempts'] ?? 0)+1;
            User::recordLoginAttempt($pending['username'], false); User::audit('login_totp_failed','user',$pending['user_id']);
            if ($_SESSION['totp_pending']['attempts']>=5) { unset($_SESSION['totp_pending']); $totpPending=false; $err='Troppi codici non validi. Accedi di nuovo.'; }
            else $err='Codice di autenticazione o recupero non valido.';
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $selectedComitato = trim($_POST['comitato_id'] ?? '');
    $selectedType = OrganizationType::normalize($_POST['tipo_organizzazione'] ?? $selectedType);
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';

    $validComitatoIds = array_map(static fn($c) => (string)(int)$c['id'], array_filter($comitati, static fn($c) => OrganizationType::normalize($c['tipo_organizzazione'] ?? null) === $selectedType));
    $isGeneralContext = ($selectedComitato === 'admin_generale');
    $isCommitteeContext = in_array($selectedComitato, $validComitatoIds, true);
    if (!$isGeneralContext && !$isCommitteeContext) {
        if ($username !== '') {
            User::recordLoginAttempt($username, false);
            User::audit('login_failed', 'user', $username, 'contesto=non_valido');
        }
        $err = 'Credenziali non valide per il contesto selezionato.';
    } elseif ($username === '' || $password === '') {
        $err = 'Compila tutti i campi obbligatori.';
    } elseif (User::loginIsLocked($username)) {
        User::audit('login_locked', 'user', $username, 'contesto=' . ($isGeneralContext ? 'generale' : 'comitato:' . $selectedComitato));
        $err = 'Troppi tentativi di accesso non riusciti. Riprova tra 15 minuti.';
        $user = null;
    } else {
        $comitatoIdParam = ($selectedComitato === 'admin_generale') ? null : (int)$selectedComitato;
        $user = User::authenticate($username, $password, $comitatoIdParam, $comitatoIdParam === null ? null : $selectedType);
        User::recordLoginAttempt($username, (bool)$user);
        if ($user && Totp::isEnabled((int)$user['id'])) {
            session_regenerate_id(true);
            unset($_SESSION['user_id'],$_SESSION['role'],$_SESSION['role_id'],$_SESSION['nome'],$_SESSION['cognome'],$_SESSION['account_comitato_id'],$_SESSION['auth_context'],$_SESSION['is_general_admin'],$_SESSION['comitato_id'],$_SESSION['comitato_nome'],$_SESSION['comitato_logo']);
            $_SESSION['totp_pending']=['user_id'=>(int)$user['id'],'username'=>$username,'selected_comitato'=>$selectedComitato,'tipo_organizzazione'=>$selectedType,'expires'=>time()+300,'attempts'=>0];
            $totpPending=true; User::audit('login_totp_challenge','user',$user['id']);
        } elseif ($user) {
            session_regenerate_id(true);
            $_SESSION['user_id'] = $user['id']; $_SESSION['session_version'] = (int)($user['session_version'] ?? 1);
            $_SESSION['role'] = $user['role_name'];
            $_SESSION['role_id'] = $user['role_id'];
            $_SESSION['nome'] = $user['nome'];
            $_SESSION['cognome'] = $user['cognome'] ?? '';

            $_SESSION['account_comitato_id'] = $user['comitato_id'] === null ? null : (int)$user['comitato_id'];
            if ($comitatoIdParam === null) {
                $_SESSION['auth_context'] = 'generale';
                $_SESSION['is_general_admin'] = true;
                Tenant::setCurrent(null);
            } else {
                $_SESSION['auth_context'] = 'comitato';
                $_SESSION['is_general_admin'] = false;
                Tenant::setCurrent($comitatoIdParam);
            }
            $_SESSION['login_time'] = time();
            $_SESSION['last_activity'] = time();
            unset($_SESSION['csrf_token']);
            User::audit('login_success', 'user', $user['id']);

            // Save choice in cookie for 30 days
            setcookie('geem_last_comitato', $selectedComitato, time() + 3600 * 24 * 30, '/'); setcookie('geem_last_tipo', $selectedType, time() + 3600 * 24 * 30, '/');

            $_SESSION['must_change_password']=PasswordPolicy::mustChange((int)$user['id']); header('Location: '.($_SESSION['must_change_password']?'cambia_password.php':'dashboard.php'));
            exit;
        } elseif ($err === '') {
            unset($_SESSION['user_id'], $_SESSION['role'], $_SESSION['role_id'], $_SESSION['nome'], $_SESSION['cognome'], $_SESSION['account_comitato_id'], $_SESSION['auth_context'], $_SESSION['is_general_admin'], $_SESSION['comitato_id'], $_SESSION['comitato_nome'], $_SESSION['comitato_logo'], $_SESSION['login_time'], $_SESSION['last_activity']);
            User::audit('login_failed', 'user', $username, 'contesto=' . ($isGeneralContext ? 'generale' : 'comitato:' . $selectedComitato));
            $err = 'Credenziali non valide per il contesto selezionato.';
        }
    }
}

$title = 'Login';
?>
<!doctype html>
<html lang="it">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <link rel="manifest" href="manifest.webmanifest">
  <meta name="theme-color" content="#b2040f">
  <meta name="mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-title" content="GEEM Hub">
  <link rel="apple-touch-icon" href="assets/pwa/apple-touch-icon.png">
  <link rel="stylesheet" href="assets/pwa/pwa.css?v=20261222pwa3">
  <script defer src="assets/pwa/pwa.js?v=20261222pwa3" data-app-name="GEEM Hub"></script>

  <title><?= e($title) ?> • GEEM Hub</title>
  <link rel="stylesheet" href="assets/multiorg.css?v=20261220multiorg2">
  <link rel="stylesheet" href="assets/comitato-autocomplete.css?v=20261220multiorg1">
  <style>
    * { box-sizing: border-box; margin: 0; padding: 0; }

    body {
      font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
      background: linear-gradient(135deg, #E30613 0%, #b2040f 100%);
      min-height: 100vh;
      display: flex;
      flex-direction: column;
      align-items: center;
      justify-content: center;
      padding: 20px;
      color: #333;
    }

    .login-card {
      background: #fff;
      width: 100%;
      max-width: 440px;
      border-radius: 16px;
      padding: 32px 28px;
      box-shadow: 0 15px 35px rgba(0,0,0,0.22);
      text-align: center;
      animation: fadeIn 0.3s ease;
    }

    @keyframes fadeIn {
      from { opacity: 0; transform: translateY(10px); }
      to { opacity: 1; transform: translateY(0); }
    }

    .logo-container {
      min-height: 85px;
      display: flex;
      flex-direction: column;
      align-items: center;
      justify-content: center;
      margin-bottom: 12px;
    }

    .logo {
      display: block;
      margin: 0 auto;
      max-width: 250px;
      max-height: 90px;
      width: auto;
      height: auto;
      object-fit: contain;
      transition: all 0.25s ease;
    }

    h1 { 
      font-size: 1.25rem; 
      font-weight: 700; 
      margin-bottom: 4px; 
      color: #1d1d1f; 
    }

    .subtitle {
      font-size: 0.85rem;
      color: #86868b;
      margin-bottom: 16px;
    }

    .msg { 
      margin: 10px 0 14px; 
      font-size: 0.9rem; 
      padding: 8px 12px; 
      border-radius: 8px; 
      text-align: left;
    }
    .msg.err { 
      color: #b2040f; 
      background: #fdf2f2; 
      border: 1px solid #f9d2d2; 
    }
    .msg.ok { 
      color: #155724; 
      background: #d4edda; 
      border: 1px solid #c3e6cb; 
    }

    .form-group { 
      text-align: left; 
      margin-bottom: 14px; 
    }
    .form-group label { 
      font-size: 0.85rem; 
      font-weight: 600; 
      margin-bottom: 5px; 
      display: block; 
      color: #1d1d1f; 
    }

    .form-control {
      width: 100%;
      border: 1px solid #ccd0d5;
      border-radius: 8px;
      padding: 0.65rem 0.8rem;
      font-size: 0.95rem;
      transition: border-color 0.2s, box-shadow 0.2s;
      background: #fff;
    }
    .form-control:focus { 
      outline: none; 
      border-color: var(--org-primary,#D71920); 
      box-shadow: 0 0 0 3px color-mix(in srgb,var(--org-primary,#D71920) 20%,transparent); 
    }

    .comitato-select {
      font-weight: 600;
      color: #1d1d1f;
      background-color: #fbfbfd;
      border: 1.5px solid #d2d2d7;
    }

    .btn-cri {
      width: 100%;
      border: 0;
      border-radius: 8px;
      background: var(--org-primary,#D71920); box-shadow: inset 0 -4px var(--org-secondary,#fff);
      color: #fff;
      padding: 0.8rem;
      font-size: 1rem;
      font-weight: 600;
      cursor: pointer;
      margin-top: 6px;
      transition: background 0.2s, transform 0.1s;
    }
    .btn-cri:hover { background: var(--org-dark,#A90410); }
    .btn-cri:active { transform: scale(0.99); }

    .tenant-badge {
      display: inline-block;
      margin-top: 10px;
      font-size: 0.78rem;
      color: #6e6e73;
      background: #f5f5f7;
      padding: 3px 8px;
      border-radius: 12px;
    }
    .actions { margin-top: 10px; display: flex; gap: 10px; justify-content: center; flex-wrap: wrap; }
    .password-help { margin-top: 14px; color: #4b5563; font-size: .88rem; line-height: 1.45; text-align: center; }
    .link { color: #E30613; text-decoration: none; font-size: .9rem; }
    .link:hover { text-decoration: underline; }

    @media (max-width: 768px) {
      html, body { width: 100%; max-width: 100%; overflow-x: hidden; }
      body { min-height: 100dvh; padding: 12px; align-items: center; justify-content: flex-start; }
      .login-card { width: calc(100vw - 24px); max-width: 430px; margin: 0 auto; padding: 20px 18px 22px; overflow: visible; }
      .logo-container { min-height: 0; margin-bottom: 10px; }
      .logo { max-width: min(190px, 62vw); max-height: 92px; margin-bottom: 0; }
      h1 { font-size: 1.28rem; line-height: 1.25; margin-bottom: 5px; overflow-wrap: break-word; }
      .subtitle { font-size: .95rem; line-height: 1.35; margin-bottom: 18px; overflow-wrap: break-word; }
      .form-group { width: 100%; margin-bottom: 13px; }
      .form-group label { font-size: .95rem; line-height: 1.3; margin-bottom: 6px; }
      .form-control { width: 100%; min-height: 50px; padding: .72rem .85rem; font-size: 16px; }
      .form-control::placeholder { font-size: 15px; opacity: 1; }
      #togglePassword { min-height: 44px; font-size: .95rem; }
      .btn-cri { width: 100%; min-height: 54px; font-size: 1.05rem; }
      .tenant-badge { display: block; width: 100%; margin-top: 12px; padding: 7px 10px; font-size: .85rem; line-height: 1.35; }
      .password-help { font-size: .92rem; }
      .comitato-autocomplete, .comitato-suggestions { width: 100%; max-width: 100%; }
    }
    @media (max-width: 430px) {
      body { padding: 10px; }
      .login-card { width: calc(100vw - 20px); padding: 18px 16px 20px; border-radius: 18px; }
    }


    .return-links { display:grid; grid-template-columns:1fr 1fr; gap:10px; margin-top:16px; padding-top:16px; border-top:1px solid #e5e7eb; }
    .return-links a { display:flex; align-items:center; justify-content:center; min-height:44px; padding:9px 10px; border:1px solid #d2d2d7; border-radius:9px; background:#fff; color:var(--org-dark,#A90410); font-size:.92rem; font-weight:700; line-height:1.25; text-align:center; text-decoration:none; overflow-wrap:anywhere; }
    .return-links a:hover, .return-links a:focus-visible { border-color:var(--org-primary,#D71920); background:var(--org-accent,#fff1f2); outline:none; }
    @media (max-width: 380px) { .return-links { grid-template-columns:1fr; } }

    
    body{transition:background .25s ease}
    body.org-croce-rossa{background:linear-gradient(135deg,#D71920 0%,#A90410 72%,#ffffff 150%)}
    body.org-protezione-civile{background:linear-gradient(135deg,#0057A8 0%,#003D75 72%,#FFCC00 145%)}
    body.org-anpas{background:linear-gradient(135deg,#F97316 0%,#C2410C 58%,#ffffff 150%)}
    body.org-misericordie{background:linear-gradient(135deg,#35B6E9 0%,#006FA8 58%,#FFD200 145%)}
    .org-paths{display:grid;grid-template-columns:1fr 1fr;gap:9px;margin:4px 0 16px;text-align:left}
    .org-path{position:relative;display:block;border:2px solid #d2d2d7;border-radius:12px;padding:11px 10px;cursor:pointer;background:#fff;font-weight:750;line-height:1.25}
    .org-path small{display:block;margin-top:3px;color:#64748b;font-weight:600}
    .org-path input{position:absolute;opacity:0;pointer-events:none}
    .org-path:has(input:checked){border-color:var(--path-color);box-shadow:inset 0 -5px var(--path-accent),0 0 0 3px color-mix(in srgb,var(--path-color) 18%,transparent)}
    .org-path:focus-within{outline:3px solid rgba(0,87,168,.25);outline-offset:2px}
    .request-link{display:block;margin-top:12px;color:#334155;font-size:.92rem}
    .admin-link{margin-top:10px;background:none;border:0;color:#475569;text-decoration:underline;cursor:pointer;font:inherit;font-size:.9rem;min-height:44px}
    @media(max-width:430px){.org-paths{grid-template-columns:1fr 1fr}.org-path{padding:10px 8px;font-size:.92rem}}
    /* Accessibilità */
    .sr-only { position:absolute; width:1px; height:1px; padding:0; margin:-1px; overflow:hidden; clip:rect(0,0,0,0); white-space:nowrap; border:0; }
  </style>
<link rel="stylesheet" href="assets/design-system.css?v=20261222grafica4">
</head>
<body class="<?= e(OrganizationType::cssClass($selectedType)) ?>">

  <div class="login-card" role="dialog" aria-label="Accesso GEEM Hub">
    <div class="logo-container">
      <img id="loginLogo" src="<?= e($currentLogo) ?>" alt="Logo organizzazione" class="logo">
    </div>

    <h1>GEEM Hub</h1>
    <div class="subtitle" id="comitatoSubtitle">
      <?= ($selectedComitato === 'admin_generale') ? 'Accesso Amministrazione Generale' : 'Piattaforma Operativa Locale • ' . e(OrganizationType::label($selectedType)) ?>
    </div>

    <div aria-live="polite">
      <?php if (!empty($msg)): ?>
        <div class="msg ok"><?= e($msg) ?></div>
      <?php endif; ?>
      <?php if (!empty($err)): ?>
        <div class="msg err"><?= e($err) ?></div>
      <?php endif; ?>
    </div>

    <?php if ($totpPending): ?>
    <p>Password corretta. Inserisci il codice di Google Authenticator, Microsoft Authenticator oppure un codice di recupero.</p>
    <form method="post" novalidate><?= geem_csrf_field() ?><input type="hidden" name="action" value="totp_verify">
      <div class="form-group"><label for="totp_code">Codice di autenticazione</label><input id="totp_code" name="totp_code" class="form-control" required autofocus autocomplete="one-time-code" autocapitalize="characters"></div>
      <button class="btn-cri" type="submit">Verifica e accedi</button></form>
    <?php else: ?>
    <form method="post" novalidate id="loginForm">
      <div class="form-group">
        <label>1. Scegli il percorso</label>
        <div class="org-paths" role="radiogroup" aria-label="Tipo di organizzazione">
          <?php foreach ($orgTypes as $type => $meta): ?>
          <label class="org-path" style="--path-color:<?= e($meta['primary']) ?>;--path-accent:<?= e($meta['secondary']) ?>">
            <input type="radio" name="tipo_organizzazione" value="<?= e($type) ?>" <?= $selectedType === $type ? 'checked' : '' ?> onchange="onTypeChange(this.value)">
            <?= e($meta['label']) ?><small><?= $meta['pma'] ? 'Con modulo PMA' : 'Senza modulo PMA' ?></small>
          </label>
          <?php endforeach; ?>
        </div>
      </div>
      <div class="form-group">
        <label for="comitato_search">2. Scegli la tua organizzazione</label>
        <input id="comitato_search" type="search" class="form-control" placeholder="Scrivi una parte del nome" autocomplete="off" data-comitato-target="comitato_id" aria-label="Cerca organizzazione scrivendo anche solo una parte del nome">
        <select id="comitato_id" name="comitato_id" class="form-control comitato-select" required onchange="onComitatoChange(this.value)">
          <option value="">-- Seleziona l'organizzazione --</option>
          <option value="admin_generale" data-type="ADMIN" <?= ($selectedComitato === 'admin_generale') ? 'selected' : '' ?> hidden disabled>Amministrazione Generale (Super Admin)</option>
          <?php foreach ($comitati as $c): $ctype=OrganizationType::normalize($c['tipo_organizzazione'] ?? null); ?>
            <option value="<?= (int)$c['id'] ?>" data-type="<?= e($ctype) ?>" <?= ((string)$selectedComitato === (string)$c['id']) ? 'selected' : '' ?> <?= $ctype !== $selectedType ? 'hidden disabled' : '' ?>>
              <?= e($c['nome']) ?>
            </option>
          <?php endforeach; ?>
        </select>
        <button type="button" class="admin-link" id="superAdminToggle">Accesso Amministrazione Generale</button>
      </div>

<?= geem_csrf_field() ?>
      <div class="form-group">
        <label for="username">3. Email o Username</label>
        <input id="username" name="username" type="text" class="form-control" required
               placeholder="admin o username"
               autocomplete="username">
      </div>

      <div class="form-group">
        <label for="password">4. Password</label>
        <input id="password" name="password" type="password" class="form-control" required
               placeholder="••••••••"
               autocomplete="current-password">
        <button type="button" class="link" id="togglePassword" aria-controls="password"
                style="background:none;border:0;padding:6px 0;cursor:pointer;">Mostra password</button>
      </div>

      <button class="btn-cri" type="submit" aria-label="Accedi">Accedi a GEEM Hub</button>
      <div class="tenant-badge" id="tenantBadge">
        Accesso sicuro multi-tenant isolato
      </div>
      <a class="request-link" id="requestActivationLink" href="richiesta_attivazione.php?tipo=<?= e($selectedType) ?>">La tua organizzazione non è presente? Richiedi attivazione</a><p class="password-help">Password dimenticata? Contatta un amministratore della tua organizzazione per ricevere un link di reset.</p>
    </form>
    <?php endif; ?>
    <nav class="return-links" aria-label="Collegamenti al sito GEEM">
      <a href="https://example.org/">Torna al sito</a>
      <a href="https://example.org/accesso.html">Pagina accesso</a>
    </nav>
  </div>

  <script>
    const logosMap = <?= json_encode($comitatiLogos) ?>;
    const orgLabels = <?= json_encode(array_map(static fn($m)=>$m['label'],$orgTypes)) ?>;
    let superAdminMode = <?= $selectedComitato === 'admin_generale' ? 'true' : 'false' ?>;
    function onTypeChange(type){
      superAdminMode=false;
      document.body.className='org-'+type.toLowerCase().replaceAll('_','-');
      const select=document.getElementById('comitato_id');
      [...select.options].forEach(o=>{ const show=o.value===''||o.dataset.type===type; o.hidden=!show; o.disabled=!show; });
      if(select.selectedOptions[0]?.dataset.type!==type) select.value='';
      select.dispatchEvent(new Event('geem:options-changed'));
      document.getElementById('comitatoSubtitle').textContent='Piattaforma Operativa Locale • '+orgLabels[type];
      document.getElementById('requestActivationLink').href='richiesta_attivazione.php?tipo='+encodeURIComponent(type);
      document.getElementById('superAdminToggle').textContent='Accesso Amministrazione Generale';
      onComitatoChange(select.value);
    }
    document.getElementById('superAdminToggle')?.addEventListener('click',function(){
      const select=document.getElementById('comitato_id');
      if(!superAdminMode){
        superAdminMode=true;
        [...select.options].forEach(o=>{const show=o.value==='admin_generale';o.hidden=!show;o.disabled=!show;});
        select.value='admin_generale'; select.dispatchEvent(new Event('geem:options-changed'));
        document.getElementById('comitato_search').value='Amministrazione Generale (Super Admin)';
        this.textContent='Torna ai percorsi organizzazione'; onComitatoChange('admin_generale');
      } else {
        const type=document.querySelector('input[name=tipo_organizzazione]:checked')?.value||'CROCE_ROSSA'; onTypeChange(type);
      }
    });

    function onComitatoChange(val) {
      const logoImg = document.getElementById('loginLogo');
      const subtitle = document.getElementById('comitatoSubtitle');
      const select = document.getElementById('comitato_id');
      const selectedText = select.options[select.selectedIndex]?.text || '';

      if (val && logosMap[val]) {
        logoImg.src = logosMap[val];
      } else {
        logoImg.src = 'assets/image/logo-geem-default.png';
      }

      if (val === 'admin_generale') {
        subtitle.textContent = 'Accesso Amministrazione Generale';
      } else if (val && selectedText) {
        subtitle.textContent = selectedText + ' • ' + orgLabels[document.querySelector('input[name=tipo_organizzazione]:checked')?.value||'CROCE_ROSSA'];
      } else {
        subtitle.textContent = 'Piattaforma Operativa Locale • ' + orgLabels[document.querySelector('input[name=tipo_organizzazione]:checked')?.value||'CROCE_ROSSA'];
      }
    }

    document.addEventListener('DOMContentLoaded', () => {
      const sel = document.getElementById('comitato_id').value;
      if (sel) onComitatoChange(sel);
    });
  </script>
<script>
document.getElementById('togglePassword')?.addEventListener('click', function () {
  const input = document.getElementById('password');
  const show = input.type === 'password';
  input.type = show ? 'text' : 'password';
  this.textContent = show ? 'Nascondi password' : 'Mostra password';
  input.focus();
});
</script>
<script src="assets/comitato-autocomplete.js?v=20261220multiorg1" defer></script>
</body>
</html>
