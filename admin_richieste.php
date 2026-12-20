<?php
// SPDX-License-Identifier: AGPL-3.0-only
// GEEM Hub - Copyright (C) 2026 GEEM Hub contributors
require_once __DIR__ . '/classes/Security.php'; geem_session_start();
require_once __DIR__ . '/classes/User.php';
require_once __DIR__ . '/classes/Tenant.php';
require_once __DIR__ . '/classes/OrganizationType.php';
require_once __DIR__ . '/classes/ActivationRequests.php';
if(empty($_SESSION['user_id'])){header('Location: login.php');exit;}
User::requireGeneralAdmin();
function e($s){return htmlspecialchars((string)$s,ENT_QUOTES,'UTF-8');}
$msg='';$err='';$generated=null;$selectedId=(int)($_GET['id']??$_POST['id']??0);
if($_SERVER['REQUEST_METHOD']==='POST'){
    $action=(string)($_POST['action']??''); $id=(int)($_POST['id']??0); $selectedId=$id;
    $req=ActivationRequests::get($id);
    if(!$req){$err='Richiesta non trovata.';}
    elseif($action==='save'){
        [$data,$errors]=ActivationRequests::validate($_POST,false);
        $state=(string)($_POST['stato']??'nuova'); if(!isset(ActivationRequests::STATES[$state])) $errors[]='Stato non valido.';
        if($errors) $err=implode(' ',$errors);
        else {
            ActivationRequests::update($id,$data,$state,(string)($_POST['note_admin']??''),(int)$_SESSION['user_id']);
            if(in_array($state,['sospesa','rifiutata','approvata'],true) && !empty($req['tenant_id'])) ActivationRequests::setState($id,$state,(int)$_SESSION['user_id']);
            User::audit('richiesta_attivazione_aggiornata','richiesta_attivazione',$id,'stato='.$state.' tipo='.$data['tipo_organizzazione']);
            $msg='Richiesta aggiornata.';
        }
    } elseif($action==='approve'){
        $result=ActivationRequests::approve($id,(int)$_SESSION['user_id']);
        if($result['ok']){
            $req=ActivationRequests::get($id);
            $generated=['link'=>$result['link']??null,'username'=>$result['username']??null,'text'=>ActivationRequests::communicationText($req,$result['link']??null,$result['username']??null)];
            User::audit('richiesta_attivazione_approvata','richiesta_attivazione',$id,'tenant_id='.($result['tenant_id']??'').' tipo='.$req['tipo_organizzazione']);
            $msg=$result['message'].' Link monouso valido 7 giorni: copialo ora, non verrà mostrato di nuovo.';
        } else $err=$result['message'];
    } elseif(in_array($action,['in_verifica','rifiutata','sospesa'],true)){
        if(ActivationRequests::setState($id,$action,(int)$_SESSION['user_id'])){
            User::audit('richiesta_attivazione_stato','richiesta_attivazione',$id,'stato='.$action);
            $msg='Stato aggiornato: '.ActivationRequests::STATES[$action].'.';
            if($action==='sospesa' && !empty($req['tenant_id'])) $msg.=' Profilo organizzazione disattivato.';
        } else $err='Aggiornamento non riuscito.';
    }
}
$filter=(string)($_GET['stato']??'');
$requests=ActivationRequests::all(isset(ActivationRequests::STATES[$filter])?$filter:null);
$selected=$selectedId?ActivationRequests::get($selectedId):($requests[0]??null);
if($selected) $selectedId=(int)$selected['id'];
$duplicates=$selected?ActivationRequests::duplicates($selected,(int)$selected['id']):[];
?>
<!doctype html><html lang="it"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Richieste attivazione • GEEM Hub</title><link rel="stylesheet" href="assets/geem.css?v=20261220multiorg1"><link rel="stylesheet" href="assets/multiorg.css?v=20261220multiorg1">
<style>body{margin:0;background:#f5f5f7}.wrap{max-width:1280px;margin:auto;padding:20px}.layout{display:grid;grid-template-columns:minmax(300px,420px) 1fr;gap:18px}.card{background:#fff;border-radius:16px;padding:20px;box-shadow:0 8px 30px rgba(0,0,0,.07)}.req{display:block;padding:13px;border:1px solid #e2e8f0;border-radius:12px;margin:10px 0;color:inherit;text-decoration:none}.req.active{border-color:var(--org-primary);box-shadow:0 0 0 3px rgba(0,0,0,.06)}.badge{display:inline-block;padding:3px 8px;border-radius:999px;background:#e2e8f0;font-size:.78rem;font-weight:800}.grid{display:grid;grid-template-columns:1fr 1fr;gap:12px}label{font-weight:700;display:block}input,select,textarea{width:100%;box-sizing:border-box;margin-top:5px;padding:10px;border:1px solid #cbd5e1;border-radius:9px;font:inherit}textarea{min-height:110px}.actions{display:flex;gap:9px;flex-wrap:wrap;margin-top:16px}.btn{border:0;border-radius:9px;padding:11px 15px;font:inherit;font-weight:800;cursor:pointer;background:var(--org-primary);color:#fff}.btn.secondary{background:#475569}.btn.danger{background:#b91c1c}.btn.warn{background:#b45309}.msg{padding:13px;border-radius:10px;margin:14px 0}.ok{background:#ecfdf5;color:#065f46}.err{background:#fef2f2;color:#991b1b}.warnbox{background:#fffbeb;color:#92400e;padding:12px;border-radius:10px}@media(max-width:900px){.layout,.grid{grid-template-columns:1fr}.wrap{padding:12px}}</style></head>
<body class="<?=e(Tenant::themeClass())?>">
<?php include __DIR__.'/nav.php'; ?>
<main class="wrap"><h1>Richieste attivazione</h1><p>Solo super admin. Nessuna email automatica: approva, copia link e testo, poi invia tu la comunicazione.</p>
<?php if($msg): ?><div class="msg ok"><?=e($msg)?></div><?php endif; ?><?php if($err): ?><div class="msg err"><?=e($err)?></div><?php endif; ?>
<?php if($generated): ?><section class="card"><h2>Comunicazione da copiare</h2>
<?php if($generated['link']): ?><label>Link attivazione monouso, valido 7 giorni<input id="activationLink" readonly value="<?=e($generated['link'])?>"></label><div class="actions"><button class="btn" type="button" onclick="navigator.clipboard.writeText(document.getElementById('activationLink').value)">Copia link</button></div><?php endif; ?>
<label>Testo comunicazione<textarea id="communicationText" readonly style="min-height:260px"><?=e($generated['text'])?></textarea></label>
<div class="actions"><button class="btn" type="button" onclick="navigator.clipboard.writeText(document.getElementById('communicationText').value)">Copia testo</button></div></section><?php endif; ?>
<div class="layout"><section class="card"><h2>Elenco</h2>
<form method="get"><label>Filtra stato<select name="stato" onchange="this.form.submit()"><option value="">Tutti</option><?php foreach(ActivationRequests::STATES as $k=>$v): ?><option value="<?=e($k)?>" <?=$filter===$k?'selected':''?>><?=e($v)?></option><?php endforeach; ?></select></label></form>
<?php if(!$requests): ?><p>Nessuna richiesta.</p><?php endif; ?>
<?php foreach($requests as $r): ?><a class="req <?=(int)$r['id']===$selectedId?'active':''?>" href="admin_richieste.php?id=<?=(int)$r['id']?><?= $filter?'&stato='.e($filter):'' ?>"><strong><?=e($r['denominazione'])?></strong><br><span class="badge"><?=e(OrganizationType::label($r['tipo_organizzazione']))?></span> <span class="badge"><?=e(ActivationRequests::STATES[$r['stato']]??$r['stato'])?></span><br><small><?=e($r['comune'])?> (<?=e($r['provincia'])?>) · <?=e($r['created_at'])?></small></a><?php endforeach; ?>
</section>
<section class="card"><?php if(!$selected): ?><p>Seleziona una richiesta.</p><?php else: ?>
<h2><?=e($selected['denominazione'])?></h2><p><span class="badge"><?=e(OrganizationType::label($selected['tipo_organizzazione']))?></span> <span class="badge"><?=e(ActivationRequests::STATES[$selected['stato']]??$selected['stato'])?></span> <?php if($selected['tenant_id']): ?><span class="badge">Tenant #<?=(int)$selected['tenant_id']?></span><?php endif; ?></p>
<?php if($duplicates): ?><div class="warnbox"><strong>Possibili duplicati:</strong><ul><?php foreach($duplicates as $d): ?><li><?=e($d)?></li><?php endforeach; ?></ul></div><?php endif; ?>
<form method="post"><?=geem_csrf_field()?><input type="hidden" name="id" value="<?=$selectedId?>">
<div class="grid">
<label>Tipo<select name="tipo_organizzazione"><?php foreach(OrganizationType::all() as $k=>$m): ?><option value="<?=e($k)?>" <?=$selected['tipo_organizzazione']===$k?'selected':''?>><?=e($m['label'])?></option><?php endforeach; ?></select></label>
<label>Stato<select name="stato"><?php foreach(ActivationRequests::STATES as $k=>$v): ?><option value="<?=e($k)?>" <?=$selected['stato']===$k?'selected':''?>><?=e($v)?></option><?php endforeach; ?></select></label>
<?php foreach(['denominazione'=>'Denominazione','codice_fiscale'=>'Codice fiscale','partita_iva'=>'Partita IVA','indirizzo'=>'Sede','cap'=>'CAP','comune'=>'Comune','provincia'=>'Provincia','regione'=>'Regione','elenco_ufficiale'=>'Elenco ufficiale','riferimento_elenco'=>'Riferimento elenco','presidente'=>'Presidente / legale','referente'=>'Referente','email'=>'Email','telefono'=>'Telefono','sito_web'=>'Sito web','volontari'=>'Volontari','mezzi'=>'Mezzi','radio'=>'Radio'] as $f=>$label): ?>
<label><?=e($label)?><input name="<?=e($f)?>" value="<?=e($selected[$f]??'')?>"></label><?php endforeach; ?>
</div><label>Note admin<textarea name="note_admin"><?=e($selected['note_admin']??'')?></textarea></label>
<div class="actions"><button class="btn secondary" name="action" value="save">Salva modifiche</button></div></form>
<div class="actions">
<form method="post"><?=geem_csrf_field()?><input type="hidden" name="id" value="<?=$selectedId?>"><button class="btn" name="action" value="approve" onclick="return confirm('Creare o riattivare il profilo e generare un nuovo link monouso?')">Approva e genera link</button></form>
<form method="post"><?=geem_csrf_field()?><input type="hidden" name="id" value="<?=$selectedId?>"><button class="btn secondary" name="action" value="in_verifica">In verifica</button></form>
<form method="post"><?=geem_csrf_field()?><input type="hidden" name="id" value="<?=$selectedId?>"><button class="btn warn" name="action" value="sospesa" onclick="return confirm('Sospendere richiesta e profilo collegato?')">Sospendi</button></form>
<form method="post"><?=geem_csrf_field()?><input type="hidden" name="id" value="<?=$selectedId?>"><button class="btn danger" name="action" value="rifiutata" onclick="return confirm('Rifiutare richiesta e disattivare eventuale profilo?')">Rifiuta</button></form>
</div>
<h3>Testo comunicazione base</h3><label><textarea id="baseText" readonly><?=e(ActivationRequests::communicationText($selected))?></textarea></label><div class="actions"><button class="btn secondary" type="button" onclick="navigator.clipboard.writeText(document.getElementById('baseText').value)">Copia testo base</button></div>
<?php endif; ?></section></div></main></body></html>
