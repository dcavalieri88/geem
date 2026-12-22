<?php
require_once __DIR__ . '/classes/Security.php'; geem_session_start();
require_once __DIR__ . '/classes/OrganizationType.php';
require_once __DIR__ . '/classes/ActivationRequests.php';
require_once __DIR__ . '/classes/User.php';
function e($s){return htmlspecialchars((string)$s,ENT_QUOTES,'UTF-8');}
$types=OrganizationType::all();
$values=['tipo_organizzazione'=>OrganizationType::normalize($_GET['tipo']??null)];
$errors=[];$success=false;
if(empty($_SESSION['activation_form_started'])) $_SESSION['activation_form_started']=time();
if($_SERVER['REQUEST_METHOD']==='POST'){
    $values=$_POST;
    if(!empty($_POST['website_url_confirm'])) { $errors[]='Richiesta non accettata.'; }
    elseif(time()-(int)$_SESSION['activation_form_started']<3) { $errors[]='Compila il modulo con calma e riprova.'; }
    else {
        [$data,$errors]=ActivationRequests::validate($_POST,true,true);
        $values=array_merge($values,$data); unset($values['admin_password'],$values['admin_password_confirm'],$values['admin_password_hash']);
        if(!$errors && ActivationRequests::rateLimited($data['email'])) $errors[]='Troppe richieste recenti. Riprova più tardi o scrivi a support@example.org.';
        if(!$errors){
            ActivationRequests::recordAttempt($data['email']);
            $dups=ActivationRequests::duplicates($data);
            if($dups) $errors[]='Esiste già una richiesta o un profilo con questi dati. Se ritieni sia un errore scrivi a support@example.org.';
            else {
                try{ $id=ActivationRequests::create($data); User::audit('richiesta_attivazione_creata','richiesta_attivazione',$id,'tipo='.$data['tipo_organizzazione']); $success=true; $_SESSION['activation_form_started']=time(); }
                catch(Throwable $ex){ error_log('Richiesta attivazione GEEM Hub fallita: '.$ex->getMessage()); $errors[]='Invio non riuscito. Riprova più tardi.'; }
            }
        }
    }
}
$selectedType=OrganizationType::normalize($values['tipo_organizzazione']??null);
function field($values,$name,$label,$required=false,$type='text',$attrs=''){ echo '<label>'.e($label).($required?' *':'').'<input type="'.e($type).'" name="'.e($name).'" value="'.e($values[$name]??'').'" '.($required?'required':'').' '.$attrs.'></label>'; }
?>
<!doctype html><html lang="it"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
  <link rel="manifest" href="manifest.webmanifest">
  <meta name="theme-color" content="#b2040f">
  <meta name="mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-title" content="GEEM Hub">
  <link rel="apple-touch-icon" href="assets/pwa/apple-touch-icon.png">
  <link rel="stylesheet" href="assets/pwa/pwa.css?v=20261222pwa3">
  <script defer src="assets/pwa/pwa.js?v=20261222pwa3" data-app-name="GEEM Hub"></script>

<title>Richiedi attivazione • GEEM Hub</title><link rel="stylesheet" href="assets/geem.css?v=20261220multiorg1"><link rel="stylesheet" href="assets/multiorg.css?v=20261220multiorg2">
<style>body{margin:0;background:#f5f5f7}.wrap{max-width:980px;margin:auto;padding:24px}.card{background:#fff;border-radius:16px;padding:28px;box-shadow:0 8px 30px rgba(0,0,0,.08)}h1{color:var(--org-primary);margin-top:0}.grid{display:grid;grid-template-columns:1fr 1fr;gap:14px}label{font-weight:700;display:block}input,select{width:100%;box-sizing:border-box;margin-top:6px;padding:11px;border:1px solid #cbd5e1;border-radius:9px;font:inherit}.full{grid-column:1/-1}.paths{display:grid;grid-template-columns:repeat(4,1fr);gap:9px}.path{border:2px solid #d2d2d7;border-radius:12px;padding:12px;cursor:pointer}.path input{width:auto}.path:has(input:checked){border-color:var(--path-color);box-shadow:inset 0 -5px var(--path-accent),0 0 0 3px rgba(0,0,0,.08)}.msg{padding:14px;border-radius:10px;margin:16px 0}.err{background:#fef2f2;color:#991b1b}.ok{background:#ecfdf5;color:#065f46}.hp{position:absolute;left:-10000px}.check{display:flex;gap:10px;align-items:flex-start;font-weight:600}.check input{width:auto;margin-top:4px}button{background:var(--org-primary);color:#fff;border:0;border-radius:10px;padding:14px 20px;font:inherit;font-weight:800;cursor:pointer;min-height:50px}@media(max-width:760px){.wrap{padding:12px}.card{padding:20px}.grid,.paths{grid-template-columns:1fr}.full{grid-column:auto}}</style><link rel="stylesheet" href="assets/design-system.css?v=20261222grafica4">
</head>
<body class="<?=e(OrganizationType::cssClass($selectedType))?>"><main class="wrap"><article class="card">
<p><a href="login.php?tipo=<?=e($selectedType)?>">← Torna all'accesso</a></p>
<h1>Richiedi attivazione GEEM Hub</h1>
<p>Attivazione gratuita riservata a organizzazioni iscritte a elenchi ufficiali. La richiesta viene verificata manualmente: nessun profilo viene creato automaticamente e nessuna email automatica viene inviata.</p>
<p><strong>Supporto:</strong> gratuito, senza assistenza dedicata o tempi garantiti. Puoi scrivere a <a href="mailto:support@example.org">support@example.org</a>; le richieste vengono lette quando possibile.</p>
<aside aria-labelledby="pc-profile-title" style="margin:22px 0;padding:22px;border:2px solid #0057A8;border-left:10px solid #FFCC00;border-radius:18px;background:#eff6ff;color:#172554;box-sizing:border-box;max-width:100%"><h3 id="pc-profile-title" style="margin:0 0 10px;color:#0057A8">Profilo Protezione Civile: blu e giallo, senza PMA</h3><p style="margin:0 0 10px;line-height:1.65">Il profilo Protezione Civile è pensato per la gestione operativa e logistica: <strong>non comprende PMA, pazienti, schede sanitarie o prescrizioni</strong>.</p><p style="margin:0;line-height:1.65"><strong>Funzioni incluse:</strong> Sala Operativa, eventi, squadre, volontari, mezzi, radio, GPS, magazzino, DDT, censimento, accoglienza, rendicontazione e report.</p></aside>
<?php if($success): ?><div class="msg ok"><strong>Richiesta registrata.</strong> Verrà verificata manualmente. Se approvata, riceverai comunicazione di attivazione e potrai accedere con username e password scelti in questo modulo.</div>
<?php else: ?>
<?php if($errors): ?><div class="msg err"><ul><?php foreach($errors as $err): ?><li><?=e($err)?></li><?php endforeach; ?></ul></div><?php endif; ?>
<form method="post" novalidate><?=geem_csrf_field()?>
<label class="hp">Non compilare<input name="website_url_confirm" tabindex="-1" autocomplete="off"></label>
<h2>1. Percorso</h2><div class="paths">
<?php foreach($types as $type=>$meta): ?><label class="path" style="--path-color:<?=e($meta['primary'])?>;--path-accent:<?=e($meta['secondary'])?>"><input type="radio" name="tipo_organizzazione" value="<?=e($type)?>" <?=$selectedType===$type?'checked':''?> onchange="document.body.className='org-'+this.value.toLowerCase().replaceAll('_','-')"> <strong><?=e($meta['label'])?></strong><br><small><?=$meta['pma']?'Con modulo PMA':'Senza modulo PMA'?></small></label><?php endforeach; ?>
</div>
<h2>2. Organizzazione</h2><div class="grid">
<?php field($values,'denominazione','Denominazione ufficiale',true,'text','maxlength="255"'); field($values,'codice_fiscale','Codice fiscale',false,'text','maxlength="32"'); field($values,'partita_iva','Partita IVA',false,'text','inputmode="numeric" maxlength="11"'); field($values,'indirizzo','Sede legale / operativa',true,'text','maxlength="255"'); field($values,'cap','CAP',false,'text','inputmode="numeric" maxlength="5"'); field($values,'comune','Comune',true,'text','maxlength="120"'); field($values,'provincia','Provincia (sigla)',true,'text','maxlength="2" style="text-transform:uppercase"'); field($values,'regione','Regione',true,'text','maxlength="80"'); field($values,'elenco_ufficiale','Elenco ufficiale di iscrizione',true,'text','maxlength="255" placeholder="Es. elenco territoriale, RUNTS, albo..."'); field($values,'riferimento_elenco','Numero / riferimento iscrizione',true,'text','maxlength="255"'); ?>
</div>
<h2>3. Referenti e contatti</h2><div class="grid">
<?php field($values,'presidente','Presidente / legale rappresentante',true,'text','maxlength="190"'); field($values,'referente','Referente operativo / amministratore richiesto',true,'text','maxlength="190"'); field($values,'email','Email istituzionale / referente',true,'email','maxlength="190"'); field($values,'telefono','Telefono',true,'tel','maxlength="60"'); field($values,'sito_web','Sito web',false,'url','maxlength="255"'); field($values,'volontari','Volontari indicativi',false,'number','min="0" max="100000"'); field($values,'mezzi','Mezzi indicativi',false,'number','min="0" max="100000"'); field($values,'radio','Radio indicative',false,'number','min="0" max="100000"'); ?>
</div>
<h2>4. Credenziali amministratore</h2><div class="grid">
<?php field($values,'admin_username','Username amministratore',true,'text','maxlength="64" minlength="3" pattern="[a-z0-9][a-z0-9._-]{2,63}" autocomplete="username" autocapitalize="none" spellcheck="false"'); ?>
<label>Password amministratore *<input type="password" name="admin_password" required minlength="12" autocomplete="new-password"></label>
<label>Conferma password *<input type="password" name="admin_password_confirm" required minlength="12" autocomplete="new-password"></label>
<p class="full"><small>Username: 3-64 caratteri, lettere minuscole, numeri, punto, trattino o underscore. Password: almeno 12 caratteri, lunga, unica e non prevedibile; non deve contenere username, email o denominazione. Viene salvata solo come hash sicuro, non è visibile agli amministratori GEEM Hub e non può essere recuperata. Se approvata, userai direttamente queste credenziali; attiva poi la 2FA.</small></p>
</div>
<h2>5. Dichiarazioni</h2>
<p><label class="check"><input type="checkbox" name="dichiarazione_autorizzazione" value="1" <?=!empty($values['dichiarazione_autorizzazione'])?'checked':''?> required><span>Dichiaro di essere autorizzato a richiedere il profilo, che l'organizzazione è iscritta all'elenco ufficiale indicato e che i dati forniti sono veri.</span></label></p>
<p><label class="check"><input type="checkbox" name="accettazione_termini" value="1" <?=!empty($values['accettazione_termini'])?'checked':''?> required><span>Accetto <a href="termini.php?tipo=<?=e($selectedType)?>" target="_blank" rel="noopener">termini, privacy, responsabilità sui dati e condizioni gratuite senza assistenza dedicata</a>. So che GEEM Hub non è un sistema ufficiale e che, in alternativa, posso scaricare il sorgente AGPL e installarlo autonomamente.</span></label></p>
<button type="submit">Invia richiesta di attivazione</button>
</form><?php endif; ?>
</article></main></body></html>
