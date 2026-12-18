<?php
// SPDX-License-Identifier: AGPL-3.0-only
// GEEM Hub - Copyright (C) 2026 GEEM Hub contributors
require_once __DIR__ . '/classes/Security.php'; geem_session_start();
require_once __DIR__ . '/classes/User.php'; require_once __DIR__ . '/classes/AuditExport.php';
if (empty($_SESSION['user_id'])) { header('Location: login.php'); exit; }
if (!User::isAdmin()) { http_response_code(403); exit('Accesso negato'); }
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') { http_response_code(405); exit('Metodo non consentito'); }
$pdo=DB::pdo(); User::audit('audit_export_requested','audit_log');
$search=trim((string)($_POST['q']??'')); $actionFilter=trim((string)($_POST['azione']??'')); $dateFrom=trim((string)($_POST['da']??'')); $dateTo=trim((string)($_POST['a']??''));
$where=[];$params=[]; 
$logTenantId = Tenant::getCurrentId();
if (!User::isGeneralAdmin() || $logTenantId !== null) { $where[] = "(a.comitato_id = ? OR (a.comitato_id IS NULL AND u.comitato_id = ?))"; array_push($params,$logTenantId??0,$logTenantId??0); $scope='comitato:'.($logTenantId??0); } else $scope='amministrazione-generale';

if($search!==''){$where[]="(a.action LIKE ? OR a.entity LIKE ? OR a.entity_id LIKE ? OR a.details LIKE ? OR u.username LIKE ? OR CONCAT(u.nome,' ',u.cognome) LIKE ?)";$like='%'.$search.'%';array_push($params,$like,$like,$like,$like,$like,$like);}
if($actionFilter!==''){$where[]="a.action LIKE ?";$params[]='%'.$actionFilter.'%';}
if(preg_match('/^\d{4}-\d{2}-\d{2}$/',$dateFrom)){$where[]="a.created_at >= ?";$params[]=$dateFrom.' 00:00:00';}
if(preg_match('/^\d{4}-\d{2}-\d{2}$/',$dateTo)){$where[]="a.created_at < DATE_ADD(?, INTERVAL 1 DAY)";$params[]=$dateTo;}
$whereSql=$where?'WHERE '.implode(' AND ',$where):'';
$stmt=$pdo->prepare("SELECT a.*,u.username,u.nome,u.cognome FROM audit_log a LEFT JOIN users u ON u.id=a.user_id $whereSql ORDER BY a.created_at ASC,a.id ASC LIMIT 50000");
$stmt->execute($params); $records=$stmt->fetchAll(PDO::FETCH_ASSOC);
$payload=AuditExport::build('GEEM Hub',$scope,['q'=>$search,'azione'=>$actionFilter,'da'=>$dateFrom,'a'=>$dateTo],$records,(string)($_SESSION['username']??$_SESSION['user_id']));
User::audit('audit_export_signed','audit_log',null,'Record esportati: '.count($records).'; hash finale: '.$payload['final_chain_hash']);
header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: private, no-store'); header('X-Content-Type-Options: nosniff');
header('Content-Disposition: attachment; filename="audit-geem-hub-'.date('Ymd-His').'.json"');
echo json_encode($payload,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
