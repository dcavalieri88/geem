<?php
/**
 * PMA Fase 3 - pacchetto cartaceo offline (PDF standalone).
 *
 * Includibile da un endpoint futuro (es. pma_paper_pdf.php o ramo
 * type=cartaceo di pma_report_pdf.php) che si occupa di: sessione,
 * permessi (mai viewer per l'emissione), audit, anteprima/download
 * (Output 'I'/'D' con data-no-loading lato UI). Questo file non stampa
 * nulla da solo e non legge $_GET/$_SESSION: riceve un contesto esplicito.
 *
 * Contenuto generato:
 * - istruzioni blackout (prima pagina, se richieste);
 * - schede vuote numerate, una per pagina, con codice modulo grande e
 *   QR non sensibile se TCPDF lo supporta (write2DBarcode/TCPDF2DBarcode);
 * - registro moduli (emissione/rientro/firma) da compilare a penna.
 *
 * Il payload QR contiene SOLO: prefisso GEEM-PMA3, codice evento,
 * codice modulo, tipo modulo. Mai nomi, codici paziente o dati clinici:
 * il collegamento modulo-paziente avviene in GEEM al rientro/trascrizione.
 * Se il QR non e' disponibile resta il codice modulo grande da digitare.
 *
 * Contesto $ctx (tutti opzionali, chiavi parziali tollerate):
 *   event_name, event_code, generated_at (stringa gia' formattata),
 *   forms: lista di [codice, tipo, payload?] gia' emessi dal backend,
 *   blank_count, blank_type, blank_prefix: schede vuote numerate da
 *     generare quando forms e' vuota (codici PREFIX-001...),
 *   register: righe registro [codice, tipo, stato, assegnato_a, note]
 *     (default: le stesse forms),
 *   include_instructions (default true), include_register (default true),
 *   title.
 * Ritorna l'oggetto PDF (GeemPdf se disponibile, altrimenti TCPDF);
 * il chiamante decide nome file e Output.
 */

if (!function_exists('pma3_paper_h')) {
    function pma3_paper_h($v) { return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8'); }
}

if (!function_exists('pma3_paper_payload')) {
    /** Payload QR non sensibile: nessun dato paziente/clinico. */
    function pma3_paper_payload($eventCode, $formCode, $formType)
    {
        $clean = static function ($v) {
            return preg_replace('/[^A-Za-z0-9._-]/', '-', trim((string)($v ?? '')));
        };
        return 'GEEM-PMA-MODULO:' . $clean($formCode);
    }
}

if (!function_exists('pma3_paper_blackout_instructions')) {
    /** Istruzioni blackout: stessa sequenza mostrata in UI Fase 3. */
    function pma3_paper_blackout_instructions()
    {
        return [
            '1. Dichiarare il blackout al responsabile PMA e annotare ora di inizio sul registro moduli.',
            '2. Usare solo moduli numerati di questo pacchetto: un modulo per paziente, codice modulo sempre leggibile.',
            '3. Scrivere codice paziente PMA (o codice provvisorio di triage), triage e ora su ogni foglio; mai fogli anonimi.',
            '4. Registrare ABCDE, procedure, farmaci e ossigeno con ora e firma; evacuazioni e comunicazioni radio sui moduli dedicati.',
            '5. A ogni passaggio di consegne usare SBAR e farsi ripetere (readback) destinazione, mezzo e criticita.',
            '6. Al rientro di ogni modulo, firmare il registro con ora di rientro; i moduli smarriti vanno dichiarati subito.',
            '7. Al ripristino, trascrivere in GEEM modulo per modulo; un secondo operatore verifica e segna le discrepanze.',
            '8. Non buttare i cartacei dopo la trascrizione: archiviarli secondo le indicazioni del responsabile.',
        ];
    }
}

if (!function_exists('pma3_paper_pdf_new')) {
    /** Istanzia GeemPdf (template unico) o, in fallback, TCPDF nudo. */
    function pma3_paper_pdf_new($title)
    {
        if (!class_exists('GeemPdf')) {
            foreach ([__DIR__ . '/classes/GeemPdf.php', dirname(__DIR__) . '/classes/GeemPdf.php'] as $path) {
                if (is_file($path)) { require_once $path; break; }
            }
        }
        if (class_exists('GeemPdf')) {
            return new GeemPdf('P', $title, ['titolo_intestazione' => 'Posto Medico Avanzato - Pacchetto cartaceo offline']);
        }
        if (class_exists('TCPDF')) {
            $pdf = new TCPDF('P', 'mm', 'A4', true, 'UTF-8', false);
            $pdf->SetCreator('GEEM');
            $pdf->SetTitle($title);
            $pdf->SetMargins(12, 14, 12);
            $pdf->SetAutoPageBreak(true, 14);
            return $pdf;
        }
        throw new RuntimeException('GeemPdf/TCPDF non disponibili: includere classes/GeemPdf.php prima di pma_fase3_paper_pdf.php.');
    }
}

if (!function_exists('pma3_paper_pdf_qr')) {
    /**
     * Disegna il QR se la libreria lo supporta; altrimenti non fa nulla
     * (resta il codice modulo grande stampato nella scheda).
     * Ritorna true se il QR e' stato disegnato.
     */
    function pma3_paper_pdf_qr($pdf, $payload, $x, $y, $size = 30)
    {
        if (!method_exists($pdf, 'write2DBarcode')) return false;
        if (!class_exists('TCPDF2DBarcode')) {
            // TCPDF carica la classe barcode on demand in alcune build:
            // se manca, write2DBarcode solleverebbe errore, quindi si salta.
            $candidates = [
                dirname(__DIR__) . '/libs/tcpdf/tcpdf_barcodes_2d.php',
                __DIR__ . '/libs/tcpdf/tcpdf_barcodes_2d.php',
            ];
            foreach ($candidates as $path) {
                if (is_file($path)) { require_once $path; break; }
            }
            if (!class_exists('TCPDF2DBarcode')) return false;
        }
        try {
            $style = [
                'border' => true, 'padding' => 2,
                'fgcolor' => [0, 0, 0], 'bgcolor' => [255, 255, 255],
                'module_width' => 1, 'module_height' => 1,
            ];
            $pdf->write2DBarcode($payload, 'QRCODE,M', $x, $y, $size, $size, $style, 'N');
            return true;
        } catch (Throwable $e) {
            return false;
        }
    }
}

if (!function_exists('pma3_paper_pdf_render')) {
    function pma3_paper_pdf_render(array $ctx)
    {
        $h = 'pma3_paper_h';
        $eventName = trim((string)($ctx['event_name'] ?? ''));
        $eventCode = trim((string)($ctx['event_code'] ?? ''));
        $generatedAt = trim((string)($ctx['generated_at'] ?? date('d/m/Y H:i')));
        $title = trim((string)($ctx['title'] ?? 'Pacchetto emergenza cartaceo PMA'));

        $forms = (isset($ctx['forms']) && is_array($ctx['forms'])) ? array_values(array_filter($ctx['forms'], 'is_array')) : [];
        if (!$forms) {
            $count = max(0, min(200, (int)($ctx['blank_count'] ?? 0)));
            $type = trim((string)($ctx['blank_type'] ?? 'SCHEDA_PAZIENTE')) ?: 'SCHEDA_PAZIENTE';
            $prefix = trim((string)($ctx['blank_prefix'] ?? 'PMA3')) ?: 'PMA3';
            for ($i = 1; $i <= $count; $i++) {
                $forms[] = ['codice' => $prefix . '-' . str_pad((string)$i, 3, '0', STR_PAD_LEFT), 'tipo' => $type];
            }
        }
        $register = (isset($ctx['register']) && is_array($ctx['register']) && $ctx['register'])
            ? array_values(array_filter($ctx['register'], 'is_array')) : $forms;

        $pdf = pma3_paper_pdf_new($title);
        $pdf->SetFont('helvetica', '', 9);

        /* --- istruzioni blackout --- */
        if (!isset($ctx['include_instructions']) || !empty($ctx['include_instructions'])) {
            $pdf->AddPage('P', 'A4');
            $html = '<h2 style="font-size:14pt;">Blackout / offline: istruzioni operative</h2>'
                . '<p>Evento: <strong>' . $h($eventName ?: '-') . '</strong>'
                . ($eventCode !== '' ? ' (' . $h($eventCode) . ')' : '')
                . ' | Pacchetto generato ' . $h($generatedAt)
                . ' | Moduli in questo pacchetto: ' . count($forms) . '</p>'
                . '<p><strong>Il cartaceo sostituisce GEEM finche\' sistemi o rete non tornano.</strong> '
                . 'Ogni foglio ha un codice modulo numerato: e\' la chiave per trascrivere senza doppioni.</p>';
            foreach (pma3_paper_blackout_instructions() as $line) {
                $html .= '<p style="font-size:10pt;">' . $h($line) . '</p>';
            }
            $html .= '<p style="font-size:9pt;">Il QR su ogni scheda contiene solo codice evento, codice modulo e tipo: '
                . 'nessun dato paziente. Se il QR non e\' leggibile, digitare il codice modulo grande in GEEM.</p>'
                . '<table border="1" cellpadding="6" cellspacing="0" style="width:100%; font-size:9pt;">'
                . '<tr><td>Ora inizio blackout: ____:____</td><td>Dichiarato da (nome/firma): ____________________</td></tr>'
                . '<tr><td>Ora fine blackout: ____:____</td><td>Trascrizione completata da: ____________________</td></tr>'
                . '<tr><td>Moduli emessi: ______</td><td>Moduli rientrati: ______ &nbsp; Smarriti: ______</td></tr></table>';
            $pdf->writeHTML($html, true, false, true, false, '');
        }

        /* --- schede vuote numerate --- */
        foreach ($forms as $form) {
            $code = trim((string)($form['codice'] ?? $form['code'] ?? $form['numero'] ?? ''));
            if ($code === '') continue;
            $type = trim((string)($form['tipo'] ?? $form['type'] ?? 'SCHEDA_PAZIENTE')) ?: 'SCHEDA_PAZIENTE';
            $payload = trim((string)($form['payload'] ?? $form['qr_payload'] ?? ''))
                ?: pma3_paper_payload($eventCode, $code, $type);
            $pdf->AddPage('P', 'A4');
            $topY = $pdf->GetY();
            $pageW = method_exists($pdf, 'getPageWidth') ? $pdf->getPageWidth() : 210;
            $qrDrawn = pma3_paper_pdf_qr($pdf, $payload, $pageW - 12 - 30, $topY, 30);
            $pdf->SetY($topY);
            $blank = '<br><br>';
            $html = '<p style="font-size:9pt; margin:0;">MODULO CARTACEO PMA - ' . $h($type)
                . ($eventName !== '' ? ' | ' . $h($eventName) : '') . '</p>'
                . '<h1 style="font-size:26pt; margin:2px 0;">' . $h($code) . '</h1>'
                . '<p style="font-size:8pt;">' . $h($payload) . ($qrDrawn ? '' : ' (QR non disponibile: usare questo codice)') . '</p>'
                . '<table border="1" cellpadding="5" cellspacing="0" style="width:100%; font-size:9pt;">'
                . '<tr><td style="width:34%;">Data/ora apertura: ____/____ ______:______</td>'
                . '<td style="width:33%;">Codice paziente PMA: ________________</td>'
                . '<td style="width:33%;">Triage: [ ] P1 &nbsp; [ ] P2 &nbsp; [ ] P3 &nbsp; [ ] P0</td></tr>'
                . '<tr><td colspan="2">Cognome e nome (se noti): ________________________________________</td>'
                . '<td>Eta/sesso: ____________</td></tr>'
                . '<tr><td colspan="3">Allergie: ________________________________________________________________________</td></tr>'
                . '</table>'
                . '<h3 style="font-size:11pt;">ABCDE e parametri (ora: ______)</h3>'
                . '<table border="1" cellpadding="5" cellspacing="0" style="width:100%; font-size:9pt;">'
                . '<tr><td style="width:50%;">A vie aeree:' . $blank . '</td><td style="width:50%;">B respiro - FR ____ SpO2 ____% O2 ____</td></tr>'
                . '<tr><td>C circolo - FC ____ PA ____/____ refill ____s</td><td>D coscienza - AVPU ____ GCS ____ glicemia ____</td></tr>'
                . '<tr><td>E esposizione/temp ____ dolore ____/10</td><td>NEWS2/qSOFA: ________________</td></tr>'
                . '</table>'
                . '<h3 style="font-size:11pt;">Procedure, farmaci, ossigeno (ora, dose/via, firma)</h3>'
                . '<table border="1" cellpadding="5" cellspacing="0" style="width:100%; font-size:9pt;">'
                . '<tr><td>' . $blank . $blank . '</td></tr></table>'
                . '<h3 style="font-size:11pt;">Evacuazione e handover SBAR</h3>'
                . '<table border="1" cellpadding="5" cellspacing="0" style="width:100%; font-size:9pt;">'
                . '<tr><td style="width:50%;">Destinazione: ________________________</td>'
                . '<td style="width:50%;">Mezzo/equipaggio: ________________________</td></tr>'
                . '<tr><td colspan="2">S Situazione:' . $blank . '</td></tr>'
                . '<tr><td colspan="2">B Background:' . $blank . '</td></tr>'
                . '<tr><td colspan="2">A Valutazione:' . $blank . '</td></tr>'
                . '<tr><td colspan="2">R Raccomandazione / readback ricevuto da: ________________________________</td></tr>'
                . '</table>'
                . '<p style="font-size:9pt;">Operatore (nome/firma): ________________________ &nbsp; '
                . 'Ora chiusura modulo: ______:______ &nbsp; Rientrato al registro: [ ] si</p>';
            $pdf->writeHTML($html, true, false, true, false, '');
        }

        /* --- registro moduli --- */
        if (!isset($ctx['include_register']) || !empty($ctx['include_register'])) {
            $pdf->AddPage('L', 'A4');
            $html = '<h2 style="font-size:13pt;">Registro moduli cartacei</h2>'
                . '<p>Evento: <strong>' . $h($eventName ?: '-') . '</strong> | Generato ' . $h($generatedAt)
                . ' | Ogni modulo emesso deve rientrare o essere dichiarato smarrito.</p>'
                . '<table border="1" cellpadding="4" cellspacing="0" style="width:100%; font-size:8.5pt;">'
                . '<tr style="background-color:#f5f5f7;"><th>Codice modulo</th><th>Tipo</th><th>Codice paziente</th>'
                . '<th>Assegnato a</th><th>Ora emissione</th><th>Ora rientro</th><th>Stato</th><th>Firma</th></tr>';
            if (!$register) {
                $html .= '<tr><td colspan="8">Nessun modulo in questo pacchetto.</td></tr>';
            }
            foreach ($register as $row) {
                $html .= '<tr><td><strong>' . $h($row['codice'] ?? $row['code'] ?? $row['numero'] ?? '-') . '</strong></td>'
                    . '<td>' . $h($row['tipo'] ?? $row['type'] ?? '-') . '</td>'
                    . '<td>' . $h($row['codice_pma'] ?? '') . '</td>'
                    . '<td>' . $h($row['assegnato_a_nome'] ?? $row['assegnato_a'] ?? '') . '</td>'
                    . '<td>' . $h($row['emesso_at'] ?? '') . '</td>'
                    . '<td>' . $h($row['rientrato_at'] ?? '') . '</td>'
                    . '<td>' . $h($row['stato'] ?? $row['status'] ?? '') . '</td>'
                    . '<td></td></tr>';
            }
            $html .= '</table><p style="font-size:8.5pt;">Al ripristino: trascrivere in GEEM, verifica di un secondo operatore, '
                . 'discrepanze annotate sulla trascrizione. Archiviare i cartacei, non distruggerli.</p>';
            $pdf->writeHTML($html, true, false, true, false, '');
        }

        return $pdf;
    }
}
