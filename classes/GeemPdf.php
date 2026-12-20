<?php
/**
 * Template PDF unico GEEM.
 *
 * Tutte le pagine che generano PDF devono usare questa classe per
 * intestazione, loghi, titolo, margini, piè di pagina e metadati.
 * La pagina fornisce solo orientamento, titolo e contenuto.
 */

$geemTcpdfPath = dirname(__DIR__) . '/libs/tcpdf/tcpdf.php';
if (!is_file($geemTcpdfPath)) {
    throw new RuntimeException('Libreria TCPDF non trovata in libs/tcpdf/tcpdf.php.');
}
require_once $geemTcpdfPath;
unset($geemTcpdfPath);

class GeemPdf extends TCPDF
{
    private const AREA = 'Area Emergenze e Soccorsi';

    private string $titoloIntestazione;
    private string $etichettaFooter;
    private array $intestazioniTabella = [];
    private array $larghezzeTabella = [];
    private float $dimensioneFontTabella = 8.5;
    private string $comitato;
    private string $denominazione;
    private string $indirizzo;
    private string $datiFiscali;
    private string $contatti;
    private string $logoTenant;
    private string $logoSecondario;
    private array $orgPrimaryRgb = [215,25,32];
    private array $orgSecondaryRgb = [255,255,255];
    private string $orgLabel = 'Croce Rossa';

    /**
     * @param string $orientamento P verticale, L orizzontale
     * @param string $titoloDocumento titolo metadati e intestazione, se non separato
     * @param array $opzioni titolo_intestazione, footer, margine_superiore, margine_inferiore, oggetto
     */
    public function __construct(string $orientamento, string $titoloDocumento, array $opzioni = [])
    {
        parent::__construct($orientamento, 'mm', 'A4', true, 'UTF-8', false);

        $tenant = $this->datiTenant($opzioni);
        $this->comitato = $tenant['comitato'];
        $this->denominazione = $tenant['denominazione'];
        $this->indirizzo = $tenant['indirizzo'];
        $this->datiFiscali = $tenant['fiscali'];
        $this->contatti = $tenant['contatti'];
        $this->logoTenant = $tenant['logo'];
        $this->logoSecondario = $tenant['logo_secondario'];
        $this->orgPrimaryRgb = $tenant['org_primary_rgb'] ?? $this->orgPrimaryRgb;
        $this->orgSecondaryRgb = $tenant['org_secondary_rgb'] ?? $this->orgSecondaryRgb;
        $this->orgLabel = $tenant['org_label'] ?? $this->orgLabel;
        $this->titoloIntestazione = trim((string)($opzioni['titolo_intestazione'] ?? $titoloDocumento));
        $this->etichettaFooter = trim((string)($opzioni['footer'] ?? ''));

        $this->SetCreator('GEEM');
        $this->SetAuthor($this->denominazione);
        $this->SetTitle($titoloDocumento);
        if (!empty($opzioni['oggetto'])) {
            $this->SetSubject((string)$opzioni['oggetto']);
        }
        $this->setPrintHeader(true);
        $this->setPrintFooter(true);
        $this->SetMargins(10, (float)($opzioni['margine_superiore'] ?? 46), 10);
        $this->SetAutoPageBreak(true, (float)($opzioni['margine_inferiore'] ?? 15));
    }

    /**
     * Intestazione tabella ripetuta su ogni pagina, sotto il titolo.
     * Usata da mezzi, radio e rubrica volontari.
     */
    public function setIntestazioneTabella(array $intestazioni, array $larghezze, float $dimensioneFont = 8.5): void
    {
        $this->intestazioniTabella = array_values($intestazioni);
        $this->larghezzeTabella = array_values($larghezze);
        $this->dimensioneFontTabella = $dimensioneFont;
    }

    private function datiTenant(array $opzioni): array
    {
        $fallback = [
            'comitato' => 'Amministrazione Generale',
            'denominazione' => 'GEEM - Piattaforma Operativa Locale',
            'indirizzo' => '', 'fiscali' => '', 'contatti' => '',
            'logo' => dirname(__DIR__) . '/assets/image/logo-geem-default.png',
            'logo_secondario' => '',
        ];
        if (!empty($opzioni['tenant']) && is_array($opzioni['tenant'])) {
            return array_merge($fallback, array_filter($opzioni['tenant'], static fn($v) => is_string($v)));
        }
        try {
            if (!class_exists('Tenant')) require_once __DIR__ . '/Tenant.php';
            $tenantId = isset($opzioni['tenant_id']) ? (int)$opzioni['tenant_id'] : Tenant::getCurrentId();
            if (!$tenantId) return $fallback;
            $comitato = Tenant::getById($tenantId);
            if (!$comitato) return $fallback;
            $nome = trim((string)($comitato['nome'] ?? ''));
            $dati = $fallback;
            if (!class_exists('OrganizationType')) require_once __DIR__ . '/OrganizationType.php';
            $orgType = OrganizationType::normalize($comitato['tipo_organizzazione'] ?? null);
            $meta = OrganizationType::meta($orgType);
            $hexRgb = static function(string $hex): array { $hex=ltrim($hex,'#'); return [hexdec(substr($hex,0,2)),hexdec(substr($hex,2,2)),hexdec(substr($hex,4,2))]; };
            $dati['org_primary_rgb'] = $hexRgb($meta['primary']);
            $dati['org_secondary_rgb'] = $hexRgb($meta['secondary']);
            $dati['org_label'] = $meta['label'];
            if ($orgType === OrganizationType::CROCE_ROSSA) {
                $dati['comitato'] = stripos($nome, 'Comitato') === 0 ? $nome : 'Comitato di ' . $nome;
                $dati['denominazione'] = 'Croce Rossa Italiana - ' . $dati['comitato'];
            } else {
                $dati['comitato'] = $nome;
                $dati['denominazione'] = $nome;
            }
            $logoPath = dirname(__DIR__) . '/' . ltrim(Tenant::getLogoFor($tenantId), '/\\');
            if (is_file($logoPath)) $dati['logo'] = $logoPath;
            $secondary = Tenant::getSecondaryLogoFor($tenantId);
            if ($secondary) {
                $secondaryPath = dirname(__DIR__) . '/' . ltrim($secondary, '/\\');
                if (is_file($secondaryPath)) $dati['logo_secondario'] = $secondaryPath;
            } elseif ($tenantId === 1) {
                $opem = dirname(__DIR__) . '/assets/image/pdf/Opem.png';
                if (is_file($opem)) $dati['logo_secondario'] = $opem;
            }
            $info = Tenant::getInfo($tenantId);
            if (!empty($info['nome_esteso'])) $dati['denominazione'] = trim((string)$info['nome_esteso']);
            $indirizzo = trim((string)($info['indirizzo'] ?? ''));
            $localita = trim(implode(' ', array_filter([
                trim((string)($info['cap'] ?? '')),
                trim((string)($info['citta'] ?? '')),
                !empty($info['provincia']) ? '(' . trim((string)$info['provincia']) . ')' : '',
            ])));
            $dati['indirizzo'] = trim($indirizzo . ($indirizzo !== '' && $localita !== '' ? ', ' : '') . $localita);
            $fiscali = [];
            if (!empty($info['codice_fiscale'])) $fiscali[] = 'C.F. ' . $info['codice_fiscale'];
            if (!empty($info['partita_iva'])) $fiscali[] = 'P.IVA ' . $info['partita_iva'];
            if (empty($fiscali) && !empty($info['piva_cf'])) $fiscali[] = 'P.IVA / C.F. ' . $info['piva_cf'];
            if (!empty($info['sdi'])) $fiscali[] = 'SDI ' . $info['sdi'];
            $dati['fiscali'] = implode(' - ', $fiscali);
            $contatti = [];
            if (!empty($info['telefono'])) $contatti[] = 'Tel. ' . $info['telefono'];
            if (!empty($info['email'])) $contatti[] = $info['email'];
            if (!empty($info['pec'])) $contatti[] = 'PEC ' . $info['pec'];
            if (!empty($info['sito_web'])) $contatti[] = $info['sito_web'];
            $dati['contatti'] = implode(' - ', $contatti);
            return $dati;
        } catch (Throwable $e) {
            return $fallback;
        }
    }

    public function Header(): void
    {
        $startY = 10;
        if (is_file($this->logoTenant)) $this->Image($this->logoTenant, 10, $startY, 22);
        if ($this->logoSecondario !== '' && is_file($this->logoSecondario)) {
            $this->Image($this->logoSecondario, $this->getPageWidth() - 10 - 22, $startY, 22);
        }
        $centerX = 38;
        $centerW = $this->getPageWidth() - 76;
        $this->SetTextColor(29, 29, 31);
        $this->SetFont('helvetica', 'B', 11);
        $this->SetXY($centerX, $startY);
        $this->MultiCell($centerW, 5, $this->denominazione, 0, 'C', false, 1);
        $this->SetX($centerX);
        $this->SetTextColor(...$this->orgPrimaryRgb);
        $this->SetFont('helvetica', 'B', 9);
        $this->Cell($centerW, 4.5, ($this->orgLabel === 'Croce Rossa' ? self::AREA : $this->orgLabel . ' • Area Operazioni, Emergenza e Soccorsi'), 0, 1, 'C');
        $this->SetTextColor(85, 85, 85);
        $this->SetFont('helvetica', '', 7.5);
        if ($this->indirizzo !== '') { $this->SetX($centerX); $this->Cell($centerW, 3.5, $this->indirizzo, 0, 1, 'C'); }
        if ($this->datiFiscali !== '') { $this->SetX($centerX); $this->Cell($centerW, 3.5, $this->datiFiscali, 0, 1, 'C'); }
        $this->SetLineWidth(0.4);
        $this->SetDrawColor(...$this->orgPrimaryRgb);
        $this->Line(10, 33, $this->getPageWidth() - 10, 33);
        $this->SetDrawColor(...$this->orgSecondaryRgb);
        $this->Line(10, 33.7, $this->getPageWidth() - 10, 33.7);

        if ($this->titoloIntestazione !== '') {
            $this->SetY(35);
            $this->SetTextColor(...$this->orgPrimaryRgb);
            $this->SetFont('helvetica', 'B', 11);
            $this->Cell(0, 6, mb_strtoupper($this->titoloIntestazione), 0, 1, 'L');
        }

        if (!empty($this->intestazioniTabella)) {
            $this->SetY(46);
            $this->SetTextColor(29, 29, 31);
            $this->SetFillColor(245, 245, 245);
            $this->SetDrawColor(150, 150, 150);
            $this->SetLineWidth(0.3);
            $this->SetFont('helvetica', 'B', $this->dimensioneFontTabella);
            $this->SetX(10);
            foreach ($this->intestazioniTabella as $i => $intestazione) {
                $this->Cell((float)($this->larghezzeTabella[$i] ?? 0), 7, (string)$intestazione, 1, 0, 'C', true, '', 0, false, 'M', 'M');
            }
            $this->Ln();
        }
    }

    public function Footer(): void
    {
        if ($this->contatti !== '') {
            $this->SetY(-15);
            $this->SetFont('helvetica', '', 7);
            $this->SetTextColor(85, 85, 85);
            $this->Cell(0, 4, $this->contatti, 0, 0, 'C');
        }
        $this->SetY(-11);
        $this->SetFont('helvetica', 'I', 8);
        $this->SetTextColor(85, 85, 85);
        $testo = 'Pagina ' . $this->getAliasNumPage() . ' di ' . $this->getAliasNbPages();
        if ($this->etichettaFooter !== '') {
            $testo = $this->etichettaFooter . ' - ' . $testo;
        }
        $this->Cell(0, 10, $testo, 0, 0, 'C');
    }
}
