<link rel="manifest" href="manifest.webmanifest">
  <meta name="theme-color" content="#b2040f">
  <meta name="mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-title" content="GEEM Hub">
  <link rel="apple-touch-icon" href="assets/pwa/apple-touch-icon.png">
  <link rel="stylesheet" href="assets/pwa/pwa.css?v=20261222pwa3">
  <script defer src="assets/pwa/pwa.js?v=20261222pwa3" data-app-name="GEEM Hub"></script>
<?php
require_once __DIR__ . '/classes/Tenant.php';
require_once __DIR__ . '/classes/User.php';
require_once __DIR__ . '/classes/OrganizationType.php';
require_once __DIR__ . '/classes/ActivationRequests.php';

$current_page = basename($_SERVER['PHP_SELF']);
$roleName = $_SESSION['role'] ?? 'Utente';
$isAdminNav = User::isAdmin();
$isGeneralAdminNav = User::isGeneralAdmin();

$navEventiPages = ['gestione_eventi.php','evento_dashboard.php','entra_evento.php','brogliaccio.php','brogliaccio_evento.php','censimento.php','gestione_forze.php','strutture.php','pma.php','pma_monitor.php','tracciamento.php','mappa_secondaria.php'];
$navOperativitaActive = in_array($current_page, $navEventiPages, true)
    || strpos($current_page, 'magazzino') === 0
    || in_array($current_page, ['rubrica_volontari.php','gestione_mezzi.php','gestione_radio.php'], true);
$navAdminActive = in_array($current_page, ['admin_users.php','admin_log.php','gestione_logo.php','sincronizzazione.php','admin_richieste.php'], true);
$currentOrgType = Tenant::getCurrentType();
$currentOrgLabel = OrganizationType::label($currentOrgType);
$currentOrgSingular = OrganizationType::singular($currentOrgType);
$pendingRequests = $isGeneralAdminNav ? ActivationRequests::pendingCount() : 0;
$navAccountActive = in_array($current_page, ['cambia_password.php','sicurezza_2fa.php'], true);

$currentTenantLogo = Tenant::getCurrentLogo();
$currentTenantName = Tenant::getCurrentName();
$currentTenantId = Tenant::getCurrentId();
?>
<link rel="stylesheet" href="assets/geem.css?v=20261220multiorg1">
<link rel="stylesheet" href="assets/multiorg.css?v=20261220multiorg2">
<script>document.body.classList.add(<?= json_encode(Tenant::themeClass()) ?>);</script>
<link rel="stylesheet" href="assets/comitato-autocomplete.css?v=20261218switchermobile1">
<link rel="stylesheet" href="assets/design-system.css?v=20261222grafica3">
<div class="navbar-container">
    <nav class="app-navbar-island" aria-label="Menu principale">
        <div class="nav-brand">
            <a href="dashboard.php" class="brand-link" title="Dashboard">
                <img src="<?= htmlspecialchars($currentTenantLogo) ?>" alt="Logo organizzazione" class="nav-tenant-logo">
                <div class="brand-text-group">
                    <span class="brand-title">GEEM Hub</span>
                    <span class="brand-sub"><?= htmlspecialchars($currentTenantName) ?></span><?php if($currentTenantId!==null): ?><span class="org-type-badge"><?= htmlspecialchars($currentOrgLabel) ?></span><?php endif; ?>
                </div>
            </a>
        </div>
        
        <div class="nav-links" id="navLinks">
            <a href="dashboard.php" class="nav-top-link <?= $current_page === 'dashboard.php' ? 'active' : '' ?>">Dashboard</a>
            <div class="nav-item <?= $navOperativitaActive ? 'has-active' : '' ?>" data-dropdown>
            <button type="button" class="nav-dropdown-btn" aria-haspopup="true" aria-expanded="false" aria-controls="nav-operativita">Operatività</button>
            <div class="nav-dropdown-panel" id="nav-operativita">
            <a href="gestione_eventi.php" class="<?= in_array($current_page, $navEventiPages, true) ? 'active' : '' ?>">Eventi</a>
            <a href="magazzino.php" class="<?= strpos($current_page, 'magazzino') === 0 ? 'active' : '' ?>">Magazzino</a>
            <a href="rubrica_volontari.php" class="<?= $current_page === 'rubrica_volontari.php' ? 'active' : '' ?>">Volontari</a>
            <a href="gestione_mezzi.php" class="<?= $current_page === 'gestione_mezzi.php' ? 'active' : '' ?>">Mezzi</a>
            <a href="gestione_radio.php" class="<?= $current_page === 'gestione_radio.php' ? 'active' : '' ?>">Radio</a>
            </div></div>
            <?php if ($currentTenantId !== null): ?><a href="rendicontazione.php" class="nav-top-link <?= $current_page === 'rendicontazione.php' ? 'active' : '' ?>">Rendicontazione</a><?php endif; ?>
            <a href="reportistica.php" class="nav-top-link <?= $current_page === 'reportistica.php' ? 'active' : '' ?>">Report</a>
            <?php if ($isAdminNav): ?>
            <div class="nav-item align-right <?= $navAdminActive ? 'has-active' : '' ?>" data-dropdown>
            <button type="button" class="nav-dropdown-btn" aria-haspopup="true" aria-expanded="false" aria-controls="nav-amministrazione">Amministrazione</button>
            <div class="nav-dropdown-panel" id="nav-amministrazione">
            <a href="admin_users.php" class="<?= $current_page === 'admin_users.php' ? 'active' : '' ?>">Utenti</a>
            <a href="admin_log.php" class="<?= $current_page === 'admin_log.php' ? 'active' : '' ?>">Log</a>
            <a href="gestione_logo.php" class="<?= $current_page === 'gestione_logo.php' ? 'active' : '' ?>">Identità <?= htmlspecialchars($currentOrgSingular) ?></a>
            <?php if ($isGeneralAdminNav): ?><a href="admin_richieste.php" class="<?= $current_page === 'admin_richieste.php' ? 'active' : '' ?>">Richieste attivazione<?= $pendingRequests ? ' ('.$pendingRequests.')' : '' ?></a><a href="sincronizzazione.php" class="<?= $current_page === 'sincronizzazione.php' ? 'active' : '' ?>">Sincronizzazione GEEM</a><?php endif; ?>
            </div></div>
            <?php endif; ?>
            <div class="nav-item align-right <?= $navAccountActive ? 'has-active' : '' ?>" data-dropdown>
            <button type="button" class="nav-dropdown-btn" aria-haspopup="true" aria-expanded="false" aria-controls="nav-account">Account</button>
            <div class="nav-dropdown-panel" id="nav-account">
            <a href="cambia_password.php" class="<?= $current_page === 'cambia_password.php' ? 'active' : '' ?>">Password</a>
            <a href="sicurezza_2fa.php" class="<?= $current_page === 'sicurezza_2fa.php' ? 'active' : '' ?>">Sicurezza 2FA</a>
            </div></div>
        </div>

        <div class="nav-actions">
            <?php if ($isGeneralAdminNav): ?>
                <div class="nav-tenant-switcher-box">
                    <form method="POST" action="switch_comitato.php" class="nav-tenant-switcher-form"><?= geem_csrf_field() ?><input type="search" id="geemtComitatoSearch" placeholder="Cerca organizzazione" aria-label="Cerca organizzazione scrivendo anche solo una parte del nome" class="nav-tenant-select" data-comitato-target="geemtTenantSelect"><select name="comitato_id" id="geemtTenantSelect" onchange="this.form.submit()" class="nav-tenant-select" title="Seleziona organizzazione per operare come Admin Generale">
                        <option value="admin_generale" <?= ($currentTenantId === null) ? 'selected' : '' ?>>Tutte le organizzazioni (Admin Gen)</option>
                        <?php foreach (Tenant::getAll() as $tc): ?>
                            <option value="<?= (int)$tc['id'] ?>" <?= ($currentTenantId === (int)$tc['id']) ? 'selected' : '' ?>>
                                <?= htmlspecialchars($tc['nome']) ?> — <?= htmlspecialchars(OrganizationType::label($tc['tipo_organizzazione'] ?? null)) ?>
                            </option>
                        <?php endforeach; ?>
                    </select></form>
                </div>
            <?php endif; ?>

            <span class="nav-user"><?= htmlspecialchars($_SESSION['nome'] ?? 'Operatore') ?></span>
            <form method="POST" action="logout.php" class="nav-logout-form">
                <?= function_exists('geem_csrf_field') ? geem_csrf_field() : '' ?>
                <button type="submit" class="nav-logout" style="border:0; cursor:pointer; font:inherit;">Esci</button>
            </form>
            <button type="button" class="mobile-menu-btn" id="mobileMenuBtn" onclick="toggleMobileMenu(event)" aria-label="Apri menu" aria-controls="navLinks" aria-expanded="false">
                <span></span>
                <span></span>
                <span></span>
            </button>
        </div>
    </nav>
    <?php if (!empty($_SESSION['active_event_id'])): ?>
    <a class="active-event-bar" href="evento_dashboard.php" aria-label="Evento attivo: <?= htmlspecialchars($_SESSION['active_event_name'] ?? 'Evento operativo') ?>. Apri dashboard evento">
        <span class="active-event-label">Evento attivo</span>
        <span class="active-event-name"><?= htmlspecialchars($_SESSION['active_event_name'] ?? 'Evento operativo') ?></span>
        <span class="active-event-open">Apri evento →</span>
    </a>
    <?php endif; ?>
</div>



<script>
(function () {
    var navLinks = document.getElementById('navLinks');
    var menuBtn = document.getElementById('mobileMenuBtn');
    if (!navLinks) return;
    var items = Array.prototype.slice.call(navLinks.querySelectorAll('.nav-item[data-dropdown]'));

    function setOpen(item, open) {
        item.classList.toggle('open', open);
        var btn = item.querySelector('.nav-dropdown-btn');
        if (btn) btn.setAttribute('aria-expanded', open ? 'true' : 'false');
    }
    function closeDropdowns(except) {
        items.forEach(function (item) { if (item !== except) setOpen(item, false); });
    }
    function closeMobile() {
        navLinks.classList.remove('open', 'show');
        if (menuBtn) {
            menuBtn.setAttribute('aria-expanded', 'false');
            menuBtn.setAttribute('aria-label', 'Apri menu');
        }
    }
    window.toggleMobileMenu = function (event) {
        if (event) event.stopPropagation();
        var open = navLinks.classList.toggle('open');
        navLinks.classList.toggle('show', open);
        if (menuBtn) {
            menuBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
            menuBtn.setAttribute('aria-label', open ? 'Chiudi menu' : 'Apri menu');
        }
        if (!open) closeDropdowns(null);
    };

    items.forEach(function (item) {
        var btn = item.querySelector('.nav-dropdown-btn');
        var panel = item.querySelector('.nav-dropdown-panel');
        if (!btn || !panel) return;
        btn.addEventListener('click', function (event) {
            event.stopPropagation();
            var willOpen = !item.classList.contains('open');
            closeDropdowns(item);
            setOpen(item, willOpen);
        });
        item.addEventListener('mouseenter', function () {
            if (window.innerWidth > 1050) { closeDropdowns(item); setOpen(item, true); }
        });
        item.addEventListener('mouseleave', function () {
            if (window.innerWidth > 1050 && !item.contains(document.activeElement)) setOpen(item, false);
        });
        btn.addEventListener('keydown', function (event) {
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                event.preventDefault();
                closeDropdowns(item); setOpen(item, true);
                var links = panel.querySelectorAll('a, button');
                if (links.length) links[event.key === 'ArrowDown' ? 0 : links.length - 1].focus();
            }
        });
        panel.addEventListener('keydown', function (event) {
            var links = Array.prototype.slice.call(panel.querySelectorAll('a, button'));
            var index = links.indexOf(document.activeElement);
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                event.preventDefault();
                var next = event.key === 'ArrowDown'
                    ? links[(index + 1) % links.length]
                    : links[(index - 1 + links.length) % links.length];
                if (next) next.focus();
            } else if (event.key === 'Home' && links.length) {
                event.preventDefault(); links[0].focus();
            } else if (event.key === 'End' && links.length) {
                event.preventDefault(); links[links.length - 1].focus();
            }
        });
    });

    document.addEventListener('click', function (event) {
        if (!navLinks.contains(event.target)) {
            closeDropdowns(null);
            if (window.innerWidth <= 1050 && !(menuBtn && menuBtn.contains(event.target))) closeMobile();
        }
    });
    document.addEventListener('keydown', function (event) {
        if (event.key !== 'Escape') return;
        var openItem = navLinks.querySelector('.nav-item.open');
        closeDropdowns(null);
        if (window.innerWidth <= 1050) closeMobile();
        if (openItem) {
            var btn = openItem.querySelector('.nav-dropdown-btn');
            if (btn) btn.focus();
        }
    });
})();
</script>
<script src="assets/comitato-autocomplete.js?v=20261218switchermobile1" defer></script>

<?php if (!empty($_SESSION['user_id']) && !empty($_SESSION['session_is_admin'])): ?>
<div id="session-expiry-warning" role="alert" style="display:none;position:fixed;left:50%;transform:translateX(-50%);bottom:18px;z-index:2000;background:#991b1b;color:#fff;padding:12px 18px;border-radius:10px;box-shadow:0 8px 30px rgba(0,0,0,.3);font-weight:700;max-width:92vw;text-align:center"></div>
<script>(function(){var exp=Math.min(<?= (int)($_SESSION['session_idle_expires_at'] ?? 0) ?>,<?= (int)($_SESSION['session_absolute_expires_at'] ?? 0) ?>)*1000;var box=document.getElementById('session-expiry-warning');function tick(){var left=Math.ceil((exp-Date.now())/1000);if(left<=0){window.location.href='login.php?timeout=1';return;}if(left<=300){box.style.display='block';box.textContent='Sessione amministratore in scadenza tra '+Math.floor(left/60)+':'+('0'+(left%60)).slice(-2)+'. Salva il lavoro o ricarica una pagina per restare collegato.';}setTimeout(tick,1000);}tick();})();</script>
<?php endif; ?>
