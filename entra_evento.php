<?php
require_once __DIR__ . '/classes/Security.php';
geem_session_start();
require_once __DIR__ . '/classes/User.php';
require_once __DIR__ . '/classes/Tenant.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

$event_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($event_id > 0) {
    $pdo = DB::pdo();
    $activeTenantId = Tenant::getCurrentId();
    if ($activeTenantId !== null) {
        $stmt = $pdo->prepare("SELECT * FROM events WHERE id = ? AND archived_at IS NULL AND stato != 'Terminato' AND comitato_id = ?");
        $stmt->execute([$event_id, $activeTenantId]);
        $evento = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($evento) {
            $_SESSION['active_event_id'] = $evento['id'];
            $_SESSION['active_event_name'] = $evento['nome'];
            $_SESSION['is_pma_active'] = Tenant::pmaAllowedForCurrent() ? ($evento['is_pma_active'] ?? 0) : 0;
            $_SESSION['is_censimento_active'] = $evento['is_censimento_active'] ?? 0;
            header('Location: evento_dashboard.php');
            exit;
        }
    } else {
        User::audit('event_enter_denied','events',$event_id,'Organizzazione non selezionata');
    }
}

header('Location: gestione_eventi.php');
exit;
