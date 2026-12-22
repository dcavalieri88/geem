<?php
require_once __DIR__ . '/classes/Security.php';
geem_session_start();
require_once __DIR__ . '/classes/User.php';
require_once __DIR__ . '/classes/Tenant.php';

if (!User::isGeneralAdmin()) {
    User::audit('tenant_switch_denied', 'comitato', $_POST['comitato_id'] ?? null, 'Cambio Comitato negato: riservato ad Amministrazione Generale');
    http_response_code(403);
    exit('Solo l\'Amministratore Generale può cambiare comitato al volo.');
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Location: dashboard.php');
    exit;
}
$target = $_POST['comitato_id'] ?? '';
if ($target === '' || $target === 'all' || $target === 'admin_generale') {
    Tenant::setCurrent(null);
    User::audit('tenant_switch', 'comitato', null, 'Amministrazione Generale');
} else {
    $targetId = (int)$target;
    $comitato = $targetId > 0 ? Tenant::getById($targetId) : null;
    if (!$comitato || empty($comitato['attivo'])) {
        User::audit('tenant_switch_denied', 'comitato', $target, 'Comitato di destinazione non valido o non attivo');
        http_response_code(400);
        exit('Comitato non valido.');
    }
    Tenant::setCurrent($targetId);
    User::audit('tenant_switch', 'comitato', $targetId, Tenant::getCurrentName());
}
unset($_SESSION['active_event_id'], $_SESSION['active_event_name'], $_SESSION['is_pma_active'], $_SESSION['is_censimento_active']);
$returnPath = parse_url($_SERVER['HTTP_REFERER'] ?? '', PHP_URL_PATH);
$returnFile = basename((string)$returnPath);
if (!preg_match('/^[a-z0-9_]+\.php$/i', $returnFile) || in_array($returnFile, ['login.php','logout.php','switch_comitato.php','evento_dashboard.php','pma.php','pma_monitor.php','pma_report_pdf.php','brogliaccio.php','censimento.php','gestione_forze.php','strutture.php','tracciamento.php'], true)) {
    $returnFile = 'dashboard.php';
}
header('Location: ' . $returnFile);
exit;
