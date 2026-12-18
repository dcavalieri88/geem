<?php
// SPDX-License-Identifier: AGPL-3.0-only
// GEEM Hub - Copyright (C) 2026 GEEM Hub contributors
require_once __DIR__ . '/classes/Tenant.php';
require_once __DIR__ . '/classes/User.php';

$current_page = basename($_SERVER['PHP_SELF']);
$roleName = $_SESSION['role'] ?? 'Utente';
$isAdminNav = User::isAdmin();
$isGeneralAdminNav = User::isGeneralAdmin();

$currentTenantLogo = Tenant::getCurrentLogo();
$currentTenantName = Tenant::getCurrentName();
$currentTenantId = Tenant::getCurrentId();
?>
<link rel="stylesheet" href="assets/geem.css?v=20261218switchermobile1">
<link rel="stylesheet" href="assets/comitato-autocomplete.css?v=20261218switchermobile1">
<style>
.nav-links { flex-wrap:wrap; justify-content:center; min-width:0; }
</style>
<div class="navbar-container">
    <nav class="app-navbar-island">
        <div class="nav-brand">
            <a href="dashboard.php" class="brand-link" title="Dashboard">
                <img src="<?= htmlspecialchars($currentTenantLogo) ?>" alt="Logo Comitato" class="nav-tenant-logo">
                <div class="brand-text-group">
                    <span class="brand-title">GEEM Hub</span>
                    <span class="brand-sub"><?= htmlspecialchars($currentTenantName) ?></span>
                </div>
            </a>
        </div>
        
        <div class="nav-links" id="navLinks">
            <a href="dashboard.php" class="<?= $current_page === 'dashboard.php' ? 'active' : '' ?>">Dashboard</a>
            <a href="gestione_eventi.php" class="<?= $current_page === 'gestione_eventi.php' ? 'active' : '' ?>">Eventi</a>
            <a href="magazzino.php" class="<?= strpos($current_page, 'magazzino') !== false ? 'active' : '' ?>">Magazzino</a>
            <a href="rubrica_volontari.php" class="<?= $current_page === 'rubrica_volontari.php' ? 'active' : '' ?>">Volontari</a>
            <a href="gestione_mezzi.php" class="<?= $current_page === 'gestione_mezzi.php' ? 'active' : '' ?>">Mezzi</a>
            <a href="gestione_radio.php" class="<?= $current_page === 'gestione_radio.php' ? 'active' : '' ?>">Radio</a>
            <a href="reportistica.php" class="<?= $current_page === 'reportistica.php' ? 'active' : '' ?>">Report</a>
            <?php if ($currentTenantId !== null): ?><a href="rendicontazione.php" class="<?= $current_page === 'rendicontazione.php' ? 'active' : '' ?>">Rendicontazione</a><?php endif; ?>
            <a href="cambia_password.php" class="<?= $current_page === 'cambia_password.php' ? 'active' : '' ?>">Password</a>
            <?php if ($isAdminNav): ?>
                <a href="admin_users.php" class="<?= $current_page === 'admin_users.php' ? 'active' : '' ?>">Utenti</a>
                <a href="gestione_logo.php" class="<?= $current_page === 'gestione_logo.php' ? 'active' : '' ?>" title="Loghi e intestazione fiscale Comitato">Identità Comitato</a>
                <a href="admin_log.php" class="<?= $current_page === 'admin_log.php' ? 'active' : '' ?>">Log</a>
            <?php endif; ?>
        </div>

        <div class="nav-actions">
            <?php if ($isGeneralAdminNav): ?>
                <div class="nav-tenant-switcher-box">
                    <form method="POST" action="switch_comitato.php" class="nav-tenant-switcher-form"><?= geem_csrf_field() ?><input type="search" id="geemtComitatoSearch" placeholder="Cerca Comitato" aria-label="Cerca Comitato scrivendo anche solo una parte del nome" class="nav-tenant-select" data-comitato-target="geemtTenantSelect"><select name="comitato_id" id="geemtTenantSelect" onchange="this.form.submit()" class="nav-tenant-select" title="Seleziona Comitato per operare come Admin Generale">
                        <option value="admin_generale" <?= ($currentTenantId === null) ? 'selected' : '' ?>>Tutti i Comitati (Admin Gen)</option>
                        <?php foreach (Tenant::getAll() as $tc): ?>
                            <option value="<?= (int)$tc['id'] ?>" <?= ($currentTenantId === (int)$tc['id']) ? 'selected' : '' ?>>
                                <?= htmlspecialchars($tc['nome']) ?>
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
</div>


<script>
function toggleMobileMenu(event) {
    if (event) event.stopPropagation();
    const navLinks = document.getElementById('navLinks');
    const btn = document.getElementById('mobileMenuBtn');
    if (!navLinks) return;
    const open = navLinks.classList.toggle('open');
    navLinks.classList.toggle('show', open);
    if (btn) {
        btn.setAttribute('aria-expanded', open ? 'true' : 'false');
        btn.setAttribute('aria-label', open ? 'Chiudi menu' : 'Apri menu');
    }
}
document.addEventListener('click', function (event) {
    const navLinks = document.getElementById('navLinks');
    const btn = document.getElementById('mobileMenuBtn');
    if (!navLinks || !navLinks.classList.contains('open')) return;
    if (!navLinks.contains(event.target) && !(btn && btn.contains(event.target))) {
        navLinks.classList.remove('open', 'show');
        if (btn) { btn.setAttribute('aria-expanded', 'false'); btn.setAttribute('aria-label', 'Apri menu'); }
    }
});
document.addEventListener('keydown', function (event) {
    if (event.key !== 'Escape') return;
    const navLinks = document.getElementById('navLinks');
    const btn = document.getElementById('mobileMenuBtn');
    if (navLinks) navLinks.classList.remove('open', 'show');
    if (btn) { btn.setAttribute('aria-expanded', 'false'); btn.setAttribute('aria-label', 'Apri menu'); }
});
</script>
<script src="assets/comitato-autocomplete.js?v=20261218switchermobile1" defer></script>
