<?php
require_once __DIR__.'/classes/Security.php'; geem_session_start();
require_once __DIR__.'/classes/User.php';
require_once __DIR__.'/classes/PmaFase4.php';
function h4($v){return htmlspecialchars((string)($v??''),ENT_QUOTES,'UTF-8');}
$pdo=DB::pdo(); $error=''; $result=null;
$logged=!empty($_SESSION['user_id'])&&!empty($_SESSION['active_event_id']);
if($_SERVER['REQUEST_METHOD']==='POST'){
    if(!$logged){http_response_code(401);header('Content-Type: application/json');echo json_encode(['error'=>'Login richiesto. Accedi a GEEM e scansiona di nuovo.']);exit;}
    if(!geem_csrf_is_valid()){http_response_code(403);header('Content-Type: application/json');echo json_encode(['error'=>'Sessione non valida.']);exit;}
    try{
        $eventId=(int)$_SESSION['active_event_id'];
        if(($_POST['confirm']??'')==='1'){
            $r=PmaFase4::confirmBracelet($pdo,$eventId,$_POST,PmaFase0::validRequestId($_POST['client_request_id']??''));
            User::audit('pma4_bracciale_scan_confirm','pma_paziente',$r['paziente_id'],'codice='.$r['codice_pubblico']);
            header('Location: pma.php?id='.(int)$r['paziente_id']);exit;
        }
        $result=PmaFase4::resolveBracelet($pdo,$eventId,$_POST,PmaFase0::validRequestId($_POST['client_request_id']??''));
        User::audit('pma4_bracciale_scan_resolve','pma_paziente',$result['paziente_id'],'codice='.$result['codice_pubblico'].' stato='.$result['stato_braccialetto']);
        if(strpos((string)($_SERVER['HTTP_ACCEPT']??''),'application/json')!==false){
            header('Content-Type: application/json');header('Cache-Control: private,no-store');echo json_encode($result);exit;
        }
    }catch(Throwable $e){
        $error=$e->getMessage();
        if(strpos((string)($_SERVER['HTTP_ACCEPT']??''),'application/json')!==false){
            http_response_code(400);header('Content-Type: application/json');echo json_encode(['error'=>$error]);exit;
        }
    }
}elseif($logged&&!empty($_GET['codice_pubblico'])){
    try{
        $result=PmaFase4::resolveBracelet($pdo,(int)$_SESSION['active_event_id'],['codice_pubblico'=>$_GET['codice_pubblico'],'metodo'=>'MANUALE'],null);
        User::audit('pma4_bracciale_manual_resolve','pma_paziente',$result['paziente_id'],'codice='.$result['codice_pubblico']);
    }catch(Throwable $e){$error=$e->getMessage();}
}
$csrf=geem_csrf_token();
?><!doctype html><html lang="it"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Verifica braccialetto PMA</title><style>body{font-family:system-ui,sans-serif;margin:24px;line-height:1.45}.card{max-width:640px;border:1px solid #ddd;border-radius:16px;padding:20px}button,input{min-height:48px;font-size:16px}button{padding:0 18px}.err{color:#b00020}.code{font-family:monospace;font-weight:800}</style><link rel="stylesheet" href="assets/multiorg.css?v=20261220multiorg2">
<link rel="stylesheet" href="assets/design-system.css?v=20261222grafica3">
</head>
<body class="<?= htmlspecialchars(Tenant::themeClass()) ?>"><main class="card"><h1>Verifica braccialetto PMA</h1>
<?php if(!$logged): ?><p role="alert">Login e evento PMA attivo richiesti. Accedi a GEEM, entra nell'evento e scansiona di nuovo il braccialetto.</p><p><a href="login.php">Vai al login</a></p>
<?php else: ?>
<p id="status" aria-live="polite">Lettura token dal QR in corso, se presente.</p>
<?php if($error): ?><p class="err" role="alert"><?=h4($error)?></p><?php endif; ?>
<?php if($result): ?>
<p>Braccialetto <span class="code"><?=h4($result['codice_pubblico'])?></span> · stato <?=h4($result['stato_braccialetto'])?></p>
<p>Codice PMA <strong><?=h4($result['codice_pma'])?></strong> · Triage <strong><?=h4($result['triage'])?></strong> · Stato <?=h4($result['stato_paziente'])?>
<?php if($result['area']): ?> · Area <?=h4($result['area'])?><?php endif; ?><?php if($result['postazione']): ?> · Postazione <?=h4($result['postazione'])?><?php endif; ?></p>
<p><strong>Conferma visivamente codice, triage e area/postazione sul paziente prima di aprire.</strong></p>
<form method="post">
<input type="hidden" name="csrf_token" value="<?=h4($csrf)?>">
<input type="hidden" name="client_request_id" value="<?=h4(PmaFase0::requestId())?>">
<input type="hidden" name="codice_pubblico" value="<?=h4($result['codice_pubblico'])?>">
<input type="hidden" name="confirm" value="1">
<label>Triage letto sul paziente <input name="conferma_triage" value="<?=h4($result['triage'])?>" required></label>
<button type="submit">Conferma e apri scheda</button>
</form>
<?php endif; ?>
<form method="post" style="margin-top:18px"><input type="hidden" name="csrf_token" value="<?=h4($csrf)?>"><input type="hidden" name="client_request_id" value="<?=h4(PmaFase0::requestId())?>"><label>Codice manuale <input name="codice_pubblico" placeholder="PMA-B-XXXX-XXXX" required></label>
<button type="submit">Verifica</button></form>
<p><a href="pma.php">Torna al PMA</a></p>
<?php endif; ?></main>
<script>
(function(){
 var m=location.hash.match(/[#&]t=([A-Za-z0-9_-]+)/); if(!m)return;
 history.replaceState(null,'',location.pathname);
 var status=document.getElementById('status');
 fetch('pma_scan.php',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded','Accept':'application/json','X-CSRF-Token':<?=json_encode($csrf)?>},
 body:new URLSearchParams({csrf_token:<?=json_encode($csrf)?>,token:m[1],metodo:'QR',client_request_id:(crypto.randomUUID?crypto.randomUUID():'')})})
 .then(function(r){return r.json().then(function(j){if(!r.ok)throw new Error(j.error||'Errore');return j;});})
 .then(function(j){
   status.textContent='Braccialetto verificato. Conferma visivamente codice, triage e area/postazione.';
   var main=document.querySelector('main.card');
   var p=document.createElement('p');
   p.textContent='Braccialetto '+j.codice_pubblico+' · stato '+j.stato_braccialetto+' · Codice PMA '+j.codice_pma+' · Triage '+j.triage+' · Stato '+j.stato_paziente+(j.area?' · Area '+j.area:'')+(j.postazione?' · Postazione '+j.postazione:'');
   main.appendChild(p);
   var form=document.createElement('form'); form.method='post';
   function hidden(name,value){var i=document.createElement('input');i.type='hidden';i.name=name;i.value=value;form.appendChild(i);}
   hidden('csrf_token',<?=json_encode($csrf)?>);
   hidden('client_request_id',(crypto.randomUUID?crypto.randomUUID():''));
   hidden('codice_pubblico',j.codice_pubblico); hidden('confirm','1'); hidden('metodo','QR');
   if(j.area) hidden('conferma_area',j.area);
   var label=document.createElement('label'); label.textContent='Triage letto sul paziente ';
   var input=document.createElement('input'); input.name='conferma_triage'; input.value=j.triage; input.required=true;
   label.appendChild(input); form.appendChild(label);
   var button=document.createElement('button'); button.type='submit'; button.textContent='Conferma e apri scheda'; form.appendChild(button);
   main.appendChild(form);
 })
 .catch(function(e){status.textContent=e.message;status.className='err';});
})();
</script></body></html>
