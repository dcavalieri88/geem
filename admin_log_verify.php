<?php
// SPDX-License-Identifier: AGPL-3.0-only
// GEEM Hub - Copyright (C) 2026 GEEM Hub contributors
require_once __DIR__ . '/classes/Security.php'; geem_session_start();
require_once __DIR__ . '/classes/User.php'; require_once __DIR__ . '/classes/AuditExport.php';
if (empty($_SESSION['user_id'])) { header('Location: login.php'); exit; }
if (!User::isAdmin()) { http_response_code(403); exit('Accesso negato'); }
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') { http_response_code(405); exit('Metodo non consentito'); }
$result=['valid'=>false,'errors'=>['File non valido']];
if(!empty($_FILES['audit_file']['tmp_name']) && is_uploaded_file($_FILES['audit_file']['tmp_name']) && (int)$_FILES['audit_file']['size']<=20*1024*1024){
 $data=json_decode((string)file_get_contents($_FILES['audit_file']['tmp_name']),true);
 if(is_array($data)) $result=AuditExport::verify($data);
}
User::audit($result['valid']?'audit_export_verify_ok':'audit_export_verify_failed','audit_log',null,implode('; ',$result['errors']??[]));
$_SESSION['audit_verify_result']=$result; header('Location: admin_log.php'); exit;
