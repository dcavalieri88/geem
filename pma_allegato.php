<?php
require_once __DIR__.'/classes/Security.php'; geem_session_start();
require_once __DIR__.'/classes/User.php';
require_once __DIR__.'/classes/PmaFase4.php';
if(empty($_SESSION['user_id'])||empty($_SESSION['active_event_id'])){http_response_code(401);exit('Accesso richiesto.');}
try{
    $pdo=DB::pdo();$eventId=(int)$_SESSION['active_event_id'];
    $a=PmaFase4::attachmentForDownload($pdo,$eventId,(string)($_GET['uuid']??''));
    User::audit('pma4_allegato_'.((($_GET['download']??'')==='1')?'download':'preview'),'pma_paziente',(int)$a['paziente_id'],
        'allegato='.$a['allegato_uuid'].' categoria='.$a['categoria']);
    $safe=preg_replace('/[^A-Za-z0-9._-]/','_',basename((string)$a['nome_originale']));
    header('Content-Type: '.$a['mime']);
    header('Content-Length: '.filesize($a['path']));
    header('Content-Disposition: '.((($_GET['download']??'')==='1')?'attachment':'inline').'; filename="'.$safe.'"');
    header('Cache-Control: private,no-store');header('X-Content-Type-Options: nosniff');
    readfile($a['path']);
}catch(Throwable $e){http_response_code(403);header('Content-Type: text/plain; charset=utf-8');echo $e->getMessage();}
