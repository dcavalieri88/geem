<?php
require_once __DIR__.'/classes/Security.php'; geem_session_start();
require_once __DIR__.'/classes/User.php';
require_once __DIR__.'/classes/PmaFase4.php';
require_once __DIR__.'/classes/GeemPdf.php';
if(empty($_SESSION['user_id'])||empty($_SESSION['active_event_id'])){http_response_code(401);exit('Accesso richiesto.');}
if($_SERVER['REQUEST_METHOD']!=='POST'){http_response_code(405);exit('Metodo non consentito.');}
if(!geem_csrf_is_valid()){http_response_code(403);exit('Sessione non valida.');}
try{
    if(!PmaFase0::canExport()) throw new RuntimeException('Export PMA negato per il tuo profilo.');
    $pdo=DB::pdo();$eventId=(int)$_SESSION['active_event_id'];
    PmaFase4::assertEvent($pdo,$eventId,false);
    $format=strtoupper((string)($_POST['format']??'FHIR'));
    if(!in_array($format,PmaFase4::FORMATI_EXPORT,true)) throw new RuntimeException('Formato export non valido.');
    $patientId=!empty($_POST['patient_id'])?(int)$_POST['patient_id']:null;
    if($patientId) PmaFase0::patient($pdo,$patientId,$eventId,false) ?: throw new RuntimeException('Paziente non trovato in questo evento.');
    $minimized=!empty($_POST['minimizzato']);
    $download=(($_POST['download']??'')==='1');
    if($format==='PDF'){
        $rows=PmaFase4::patientExportRows($pdo,$eventId,$patientId,true,$minimized);
        $exportUuid=PmaFase0::requestId();
        $log=['export_uuid'=>$exportUuid];
        $pdf=new GeemPdf('L','Export PMA Fase 4',['titolo_intestazione'=>'Posto Medico Avanzato - Export controllato']);
        $pdf->AddPage('L','A4');$pdf->SetFont('helvetica','',9);
        $pdf->SetTextColor(200,200,200);$pdf->SetFont('helvetica','B',34);
        $pdf->StartTransform();$pdf->Rotate(35,105,150);$pdf->Text(35,160,'GEEM PMA - EXPORT '.$log['export_uuid']);$pdf->StopTransform();
        $pdf->SetTextColor(0,0,0);$pdf->SetFont('helvetica','',9);$pdf->SetY(48);
        $html='<p>Export '.htmlspecialchars($log['export_uuid']).' · '.date('d/m/Y H:i').' · Minimizzato: '.($minimized?'si':'no').' · Nessuna trasmissione esterna automatica.</p>';
        $html.='<table border="1" cellpadding="4" cellspacing="0" style="width:100%"><tr><th>Codice</th><th>Triage</th><th>Stato</th><th>Area</th><th>Allergie</th><th>Diagnosi/problemi</th></tr>';
        foreach($rows as $r){
            $html.='<tr><td>'.htmlspecialchars((string)$r['codice_pma']).'</td><td>'.htmlspecialchars((string)$r['triage_attuale']).'</td><td>'
                .htmlspecialchars((string)$r['stato']).'</td><td>'.htmlspecialchars((string)($r['area']??'')).'</td><td>'
                .htmlspecialchars((string)($r['allergie']??'NON REGISTRATE - verificare')).'</td><td>'
                .htmlspecialchars((string)($r['diagnosi']??'')).'</td></tr>';
        }
        $html.='</table>';
        $pdf->writeHTML($html,true,false,true,false,'');
        $pdfContent=$pdf->Output('Export_PMA_'.$eventId.'.pdf','S');
        if(!is_string($pdfContent)||strpos($pdfContent,'%PDF-')!==0) throw new RuntimeException('Generazione PDF export non riuscita.');
        $log=PmaFase4::logExport($pdo,$eventId,$patientId,$format,$minimized,array_merge($_POST,['_export_uuid'=>$exportUuid]),$pdfContent,['patients'=>count($rows)]);
        User::audit('pma4_export','pma',$patientId?:$eventId,'formato=PDF export='.$log['export_uuid'].' minimizzato='.($minimized?'1':'0'));
        header('Content-Type: application/pdf');
        header('Content-Length: '.strlen($pdfContent));
        header('Content-Disposition: '.($download?'attachment':'inline').'; filename="Export_PMA_'.$eventId.'.pdf"');
        header('Cache-Control: private,no-store');header('X-Content-Type-Options: nosniff');
        echo $pdfContent;exit;
    }
    $content=PmaFase4::exportData($pdo,$eventId,$patientId,$format,$minimized);
    $counts=['bytes'=>strlen($content)];
    if($format==='FHIR'){
        $bundle=json_decode($content,true);$v=PmaFase4::validateFhirBundle($bundle);
        if(!$v['valid']) throw new RuntimeException('Bundle FHIR generato non valido: '.implode('; ',$v['errors']));
        $counts=$v['counts'];
    }
    $log=PmaFase4::logExport($pdo,$eventId,$patientId,$format,$minimized,$_POST,$content,$counts);
    User::audit('pma4_export','pma',$patientId?:$eventId,'formato='.$format.' export='.$log['export_uuid'].' minimizzato='.($minimized?'1':'0'));
    $types=['FHIR'=>'application/fhir+json','CSV'=>'text/csv; charset=utf-8','XML'=>'application/xml; charset=utf-8'];
    $ext=['FHIR'=>'json','CSV'=>'csv','XML'=>'xml'][$format];
    header('Content-Type: '.$types[$format]);
    header('Content-Disposition: '.($download?'attachment':'inline').'; filename="export-pma-'.$eventId.'.'.$ext.'"');
    header('Cache-Control: private,no-store');header('X-Content-Type-Options: nosniff');
    header('X-GEEM-Export-UUID: '.$log['export_uuid']);
    echo $content;
}catch(Throwable $e){http_response_code(400);header('Content-Type: text/plain; charset=utf-8');echo $e->getMessage();}
