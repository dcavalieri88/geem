<?php
// API PMA read-only predisposta. Token scoped evento/tenant, scadenza,
// revoca, rate limit e audit. Nessun webhook e nessuna scrittura.
require_once __DIR__.'/classes/Security.php'; geem_security_headers();
require_once __DIR__.'/classes/User.php';
require_once __DIR__.'/classes/PmaFase4.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private,no-store');header('X-Content-Type-Options: nosniff');
if($_SERVER['REQUEST_METHOD']!=='GET'){http_response_code(405);echo json_encode(['error'=>'Solo GET read-only.']);exit;}
$resource=(string)($_GET['resource']??'summary');
try{
    $auth=(string)($_SERVER['HTTP_AUTHORIZATION']??($_SERVER['REDIRECT_HTTP_AUTHORIZATION']??''));
    if($auth===''&&function_exists('getallheaders')){foreach((array)getallheaders() as $k=>$v){if(strcasecmp((string)$k,'Authorization')===0){$auth=(string)$v;break;}}}
    if(!preg_match('/^Bearer\s+(.+)$/i',$auth,$m)){
        $alt=trim((string)($_SERVER['HTTP_X_GEEM_PMA_TOKEN']??''));
        if($alt!=='') $m=[null,$alt]; else throw new RuntimeException('Bearer <redacted> richiesto.');
    }
    $scopes=['summary'=>'pma:read:aggregate','patients'=>'pma:read:patients','patient'=>'pma:read:patients','fhir'=>'pma:read:fhir'];
    if(!isset($scopes[$resource])){http_response_code(404);echo json_encode(['error'=>'Risorsa API non disponibile.']);exit;}
    $pdo=DB::pdo();
    $token=PmaFase4::authenticateApi($pdo,trim($m[1]),$resource,$scopes[$resource]);
    $eventId=(int)$token['event_id'];
    if($resource==='summary'){
        PmaFase4::requireScope($token,'pma:read:aggregate');
        echo json_encode(PmaFase4::aggregate($pdo,$eventId),JSON_UNESCAPED_UNICODE);
    }elseif($resource==='patients'){
        PmaFase4::requireScope($token,'pma:read:patients');
        $clinical=in_array('pma:read:clinical',$token['scopes'],true);
        echo json_encode(['patients'=>PmaFase4::patientExportRows($pdo,$eventId,null,$clinical,!$clinical)],JSON_UNESCAPED_UNICODE);
    }elseif($resource==='patient'){
        PmaFase4::requireScope($token,'pma:read:patients');
        $code=(string)($_GET['codice_pma']??'');
        $rows=PmaFase4::patientExportRows($pdo,$eventId,null,in_array('pma:read:clinical',$token['scopes'],true),!in_array('pma:read:clinical',$token['scopes'],true));
        $found=array_values(array_filter($rows,static fn($r)=>$r['codice_pma']===$code));
        if(!$found){http_response_code(404);echo json_encode(['error'=>'Paziente non trovato in questo evento.']);exit;}
        echo json_encode(['patient'=>$found[0]],JSON_UNESCAPED_UNICODE);
    }elseif($resource==='fhir'){
        PmaFase4::requireScope($token,'pma:read:fhir');
        $clinical=in_array('pma:read:clinical',$token['scopes'],true);
        header('Content-Type: application/fhir+json; charset=utf-8');
        echo json_encode(PmaFase4::fhirBundle($pdo,$eventId,null,!$clinical,$clinical),JSON_UNESCAPED_UNICODE);
    }else{
        http_response_code(404);echo json_encode(['error'=>'Risorsa API non disponibile.']);
    }
}catch(Throwable $e){
    $msg=$e->getMessage();
    http_response_code(strpos($msg,'Rate limit')!==false?429:401);
    echo json_encode(['error'=>$msg],JSON_UNESCAPED_UNICODE);
}
