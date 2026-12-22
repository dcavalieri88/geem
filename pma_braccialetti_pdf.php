<?php
require_once __DIR__.'/classes/Security.php'; geem_session_start();
require_once __DIR__.'/classes/User.php';
require_once __DIR__.'/classes/PmaFase4.php';
require_once __DIR__.'/classes/GeemPdf.php';
require_once __DIR__.'/pma_fase3_paper_pdf.php';
if($_SERVER['REQUEST_METHOD']!=='POST'){http_response_code(405);exit('Metodo non consentito.');}
if(empty($_SESSION['user_id'])||empty($_SESSION['active_event_id'])){http_response_code(401);exit('Accesso richiesto.');}
if(!geem_csrf_is_valid()){http_response_code(403);exit('Sessione non valida.');}
$pdo=DB::pdo();$eventId=(int)$_SESSION['active_event_id'];
$ids=array_values(array_unique(array_filter(array_map('intval',(array)($_POST['patient_ids']??[])))));
if(!$ids||count($ids)>100){http_response_code(400);exit('Seleziona da 1 a 100 pazienti.');}
$ownTx=!$pdo->inTransaction();
try{
    PmaFase4::assertEvent($pdo,$eventId,true);
    if($ownTx) $pdo->beginTransaction();
    $issued=[];
    foreach($ids as $patientId){
        $issued[]=PmaFase4::issueBracelet($pdo,$eventId,$patientId,[
            'motivo'=>$_POST['motivo']??null,'stampa_formato'=>'A4_STRISCE_8'],null);
    }
    $scheme=geem_is_https()?'https':'http';
    $host=preg_replace('/[^A-Za-z0-9.\-:]/','',(string)($_SERVER['HTTP_HOST']??'geem.lake.co.it'));
    $dir=rtrim(str_replace('\\','/',dirname((string)($_SERVER['SCRIPT_NAME']??'/geem/pma_braccialetti_pdf.php'))),'/');
    $pdf=new GeemPdf('P','Braccialetti PMA',['titolo_intestazione'=>'']);
    $pdf->setPrintHeader(false);$pdf->setPrintFooter(false);
    $pdf->SetMargins(5,5,5);$pdf->SetAutoPageBreak(false);
    $colors=['P1'=>[200,0,0],'P2'=>[184,134,0],'P3'=>[0,128,0],'P0'=>[0,0,0]];
    foreach($issued as $i=>$b){
        if($i%8===0)$pdf->AddPage('P','A4');
        $y=8+($i%8)*35;
        $pdf->SetDrawColor(120,120,120);$pdf->SetLineStyle(['dash'=>'2,2','width'=>0.2]);
        $pdf->Rect(5,$y,200,30);
        $payload=$scheme.'://'.$host.$dir.'/pma_scan.php#t='.$b['token'];
        $qr=pma3_paper_pdf_qr($pdf,$payload,8,$y+3,24);
        $pdf->SetTextColor(0,0,0);$pdf->SetFont('helvetica','B',13);
        $pdf->SetXY(36,$y+3);$pdf->Cell(95,6,'PMA '.$b['codice_pma'],0,0,'L');
        $pdf->SetFont('helvetica','B',11);$pdf->SetXY(36,$y+11);
        $pdf->Cell(95,6,$b['codice_pubblico'],0,0,'L');
        $pdf->SetFont('helvetica','',8);$pdf->SetXY(36,$y+19);
        $pdf->Cell(120,5,'Scansiona QR o inserisci codice in GEEM. Nessun dato clinico nel QR.',0,0,'L');
        if(!$qr){$pdf->SetXY(36,$y+24);$pdf->Cell(120,5,'QR non disponibile: usare codice manuale.',0,0,'L');}
        $c=$colors[$b['triage']]??[80,80,80];
        $pdf->SetFillColor($c[0],$c[1],$c[2]);$pdf->SetTextColor(255,255,255);
        $pdf->SetFont('helvetica','B',18);$pdf->SetXY(160,$y+4);
        $pdf->Cell(38,16,$b['triage'],0,0,'C',true);
        $pdf->SetTextColor(0,0,0);$pdf->SetFont('helvetica','',7);$pdf->SetXY(160,$y+22);
        $pdf->Cell(38,5,date('d/m/Y H:i'),0,0,'C');
    }
    $pdfContent=$pdf->Output('Braccialetti_PMA_'.$eventId.'.pdf','S');
    if(!is_string($pdfContent)||strpos($pdfContent,'%PDF-')!==0) throw new RuntimeException('Generazione PDF braccialetti non riuscita.');
    if($ownTx&&$pdo->inTransaction()) $pdo->commit();
    // Audit after commit: audit bootstrap may run DDL (implicit commit).
    try{User::audit('pma4_braccialetti_print','pma',$eventId,'quantita='.count($issued).' codici='.implode(',',array_column($issued,'codice_pubblico')));}catch(Throwable $auditError){error_log('PMA4 bracelet print audit: '.$auditError->getMessage());}
    header('Content-Type: application/pdf');
    header('Content-Length: '.strlen($pdfContent));
    header('Content-Disposition: '.((($_POST['download']??'')==='1')?'attachment':'inline').'; filename="Braccialetti_PMA_'.$eventId.'.pdf"');
    header('Cache-Control: private,no-store');header('X-Content-Type-Options: nosniff');
    echo $pdfContent;
}catch(Throwable $e){if($ownTx&&$pdo->inTransaction())$pdo->rollBack();http_response_code(400);header('Content-Type: text/plain; charset=utf-8');echo $e->getMessage();}
