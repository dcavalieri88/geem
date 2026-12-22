<?php
// Azioni Fase 4 incluse da pma.php dentro CSRF + evento scrivibile.
$pma4Actions=['pma4_bracciale_transition','pma4_allegato_upload','pma4_allegato_archive',
    'pma4_config_save','pma4_api_token_create','pma4_api_token_revoke','pma4_import_validate'];
if(!in_array($postAction,$pma4Actions,true)) throw new RuntimeException('Azione Fase 4 non valida.');
$pma4In=$_POST;
$auditEntity='pma_fase4';$auditId=$eventId;$auditDetails='azione='.$postAction;
if($postAction==='pma4_bracciale_transition'){
    $r=PmaFase4::transitionBracelet($pdo,$eventId,$pma4In,$requestId);
    $message='Braccialetto '.$r['codice_pubblico'].' '.$r['stato'].'.';
    $auditEntity='pma_paziente';$auditId=$r['paziente_id'];$auditDetails.=' codice='.$r['codice_pubblico'].' stato='.$r['stato'];
}elseif($postAction==='pma4_allegato_upload'){
    if(empty($_FILES['allegato'])) throw new RuntimeException('Seleziona un file allegato.');
    $r=PmaFase4::uploadAttachment($pdo,$eventId,$pma4In,$_FILES['allegato'],$requestId);
    $message=!empty($r['duplicato'])?'Allegato gia registrato.':'Allegato clinico caricato in storage privato.';
    $auditEntity='pma_paziente';$auditId=(int)$r['paziente_id'];
    $auditDetails.=' allegato='.$r['allegato_uuid'].' categoria='.$r['categoria'].' sha256='.substr((string)$r['sha256'],0,12);
}elseif($postAction==='pma4_allegato_archive'){
    $r=PmaFase4::archiveAttachment($pdo,$eventId,$pma4In,$requestId);
    $message='Allegato archiviato, file conservato.';
    $auditEntity='pma_paziente';$auditId=$r['paziente_id'];$auditDetails.=' allegato='.$r['allegato_uuid'];
}elseif($postAction==='pma4_config_save'){
    $r=PmaFase4::saveIntegrationConfig($pdo,$eventId,$pma4In,$requestId);
    $message='Configurazione integrazioni salvata. Webhook restano disattivati.';
    $auditDetails.=' api='.(int)$r['api_enabled'].' minimizzato='.(int)$r['export_minimizzato_default'].' webhook=0';
}elseif($postAction==='pma4_api_token_create'){
    $r=PmaFase4::createApiToken($pdo,$eventId,$pma4In);
    // Mostrato una sola volta nel messaggio di sessione; mai in audit/log.
    $_SESSION['pma4_api_token_once']=$r['token'];
    $_SESSION['pma4_api_token_label']=$r['etichetta'];
    $message='Token API creato. Copialo ora dalla sezione Integrazioni: non sara piu mostrato.';
    $auditDetails.=' token_uuid='.$r['token_uuid'].' scopes='.implode(',',$r['scopes']).' expires='.$r['expires_at'];
}elseif($postAction==='pma4_api_token_revoke'){
    $r=PmaFase4::revokeApiToken($pdo,$eventId,$pma4In);
    $message='Token API revocato.';
    $auditDetails.=' token_uuid='.$r['token_uuid'];
}elseif($postAction==='pma4_import_validate'){
    $format=strtoupper((string)($_POST['formato']??'FHIR'));
    $content='';$name='incollato';
    if(!empty($_FILES['import_file'])&&($_FILES['import_file']['error']??UPLOAD_ERR_NO_FILE)===UPLOAD_ERR_OK){
        if(empty($_FILES['import_file']['tmp_name'])||!is_uploaded_file($_FILES['import_file']['tmp_name'])) throw new RuntimeException('File import non valido.');
        if((int)$_FILES['import_file']['size']>5242880||filesize($_FILES['import_file']['tmp_name'])>5242880) throw new RuntimeException('Import oltre 5 MB.');
        $content=(string)file_get_contents($_FILES['import_file']['tmp_name']);
        $name=basename((string)$_FILES['import_file']['name']);
    }else{
        $content=(string)($_POST['contenuto']??'');
    }
    if(trim($content)==='') throw new RuntimeException('Contenuto import vuoto.');
    $r=PmaFase4::validateImport($pdo,$eventId,$format,$content,$name,$requestId);
    $message=$r['valid']?'Import valido ma NON applicato: serve accordo/mapping formale.':'Import respinto: '.implode('; ',$r['errors']);
    $auditDetails.=' import_uuid='.$r['import_uuid'].' formato='.$format.' valid='.($r['valid']?'1':'0').' applicato=0';
}
User::audit($postAction,$auditEntity,$auditId,$auditDetails);
