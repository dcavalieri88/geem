<?php
// SPDX-License-Identifier: AGPL-3.0-only
// GEEM Hub - Copyright (C) 2026 GEEM Hub contributors
/** Hardening upload senza antivirus: quarantena, magic bytes, validazione e sanitizzazione. */
class UploadSecurity {
    public static function defaultQuarantineDir(): string {
        $private = trim((string)(getenv('GEEM_PRIVATE_DIR') ?: ''));
        if ($private !== '') return rtrim($private, '/\\') . '/upload-quarantine';
        return dirname(__DIR__, 3) . '/geem-hub-upload-quarantine';
    }
    private static function reject(string $message): RuntimeException { return new RuntimeException($message); }
    public static function ensurePrivateDir(string $dir): void {
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) throw self::reject('Cartella di quarantena non disponibile.');
        @chmod($dir, 0700);
    }
    public static function quarantine(array $file, string $dir, int $maxBytes, array $allowedExtensions): array {
        if (!isset($file['error']) || is_array($file['error'])) throw self::reject('File non valido.');
        if ((int)$file['error'] !== UPLOAD_ERR_OK) throw self::reject('Caricamento file non riuscito.');
        $tmp = (string)($file['tmp_name'] ?? '');
        if ($tmp === '' || !is_uploaded_file($tmp)) throw self::reject('File caricato non valido.');
        $size = filesize($tmp);
        if ($size === false || $size <= 0 || $size > $maxBytes) throw self::reject('File vuoto o troppo grande.');
        if ((int)($file['size'] ?? 0) !== $size) throw self::reject('Dimensione file incoerente.');
        $original = basename((string)($file['name'] ?? ''));
        $ext = strtolower(pathinfo($original, PATHINFO_EXTENSION));
        if ($ext === 'jpeg') $ext = 'jpg';
        $allowed = array_map(static fn($e) => strtolower((string)$e) === 'jpeg' ? 'jpg' : strtolower((string)$e), $allowedExtensions);
        if ($ext === '' || !in_array($ext, $allowed, true)) throw self::reject('Estensione file non ammessa o incoerente.');
        self::ensurePrivateDir($dir);
        $path = rtrim($dir, '/') . '/' . bin2hex(random_bytes(24)) . '.quarantine';
        if (!move_uploaded_file($tmp, $path)) throw self::reject('Salvataggio in quarantena non riuscito.');
        @chmod($path, 0600);
        return ['path'=>$path,'original'=>mb_substr($original,0,255),'extension'=>$ext,'size'=>$size,'sha256'=>hash_file('sha256',$path)];
    }
    public static function cleanup(array $items): void {
        foreach ($items as $item) {
            $path = is_array($item) ? (string)($item['path'] ?? '') : (string)$item;
            if ($path !== '' && is_file($path)) @unlink($path);
        }
    }
    private static function head(string $path, int $n): string {
        $h = fopen($path, 'rb'); if (!$h) return '';
        $d = fread($h, $n); fclose($h); return $d === false ? '' : $d;
    }
    private static function tail(string $path, int $n): string {
        $size = filesize($path); if ($size === false) return '';
        $h = fopen($path, 'rb'); if (!$h) return '';
        fseek($h, max(0, $size - $n)); $d = stream_get_contents($h); fclose($h);
        return $d === false ? '' : $d;
    }
    private static function detectedType(array $q): string {
        $path = $q['path']; $head = self::head($path, 16); $tail = self::tail($path, 64);
        if (str_starts_with($head, "%PDF-")) return 'pdf';
        if (str_starts_with($head, "\xFF\xD8\xFF") && str_contains($tail, "\xFF\xD9")) return 'jpg';
        if (str_starts_with($head, "\x89PNG\r\n\x1A\n") && str_contains($tail, "IEND")) return 'png';
        if (substr($head,0,4) === 'RIFF' && substr($head,8,4) === 'WEBP') return 'webp';
        // Testo: rifiuta firme binarie note e byte di controllo.
        if (preg_match('/^(?:MZ|PK\x03\x04|\x7FELF|<\?php|<html|<!doctype html)/i', $head)) return 'binary';
        $sample = self::head($path, 8192);
        if (str_contains($sample, "\0") || preg_match('/[\x01-\x08\x0B\x0C\x0E-\x1F\x7F]/', $sample)) return 'binary';
        return 'text';
    }
    public static function validate(array $q, array $allowedTypes, array $options = []): array {
        $detected = self::detectedType($q);
        $expected = $q['extension'];
        if (in_array($expected, ['csv','json'], true)) {
            if ($detected !== 'text') throw self::reject('Contenuto file incoerente con estensione ' . strtoupper($expected) . '.');
        } elseif ($detected !== $expected) {
            throw self::reject('Contenuto reale incoerente con estensione file.');
        }
        if (!in_array($expected, $allowedTypes, true)) throw self::reject('Tipo file non ammesso.');
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($q['path']) ?: '';
        $mimeMap = ['pdf'=>['application/pdf'],'jpg'=>['image/jpeg'],'png'=>['image/png'],'webp'=>['image/webp'],'csv'=>['text/plain','text/csv','application/csv'],'json'=>['text/plain','application/json']];
        if (!in_array($mime, $mimeMap[$expected] ?? [], true)) throw self::reject('MIME reale non ammesso per questo file.');
        if (in_array($expected, ['jpg','png','webp'], true)) return self::sanitizeImage($q, $mime, $options);
        if ($expected === 'pdf') self::validatePdf($q['path']);
        if ($expected === 'json') self::validateJson($q['path']);
        if ($expected === 'csv') self::validateCsv($q['path'], $options);
        return $q + ['mime'=>$mime,'ext'=>$expected];
    }
    private static function sanitizeImage(array $q, string $mime, array $options): array {
        $info = @getimagesize($q['path']);
        $types = ['jpg'=>IMAGETYPE_JPEG,'png'=>IMAGETYPE_PNG,'webp'=>defined('IMAGETYPE_WEBP') ? IMAGETYPE_WEBP : -1];
        if (!$info || ($info[2] ?? null) !== $types[$q['extension']]) throw self::reject('Immagine non decodificabile o incoerente.');
        $w=(int)$info[0]; $h=(int)$info[1];
        $minW=(int)($options['min_width'] ?? 1); $minH=(int)($options['min_height'] ?? 1);
        $maxW=(int)($options['max_width'] ?? 12000); $maxH=(int)($options['max_height'] ?? 12000);
        $maxPixels=(int)($options['max_pixels'] ?? 50000000);
        if ($w<$minW || $h<$minH || $w>$maxW || $h>$maxH || $w*$h>$maxPixels) throw self::reject('Dimensioni immagine non ammesse.');
        if (!function_exists('imagecreatefromstring')) throw self::reject('Sanitizzazione immagine non disponibile sul server.');
        $data = file_get_contents($q['path']);
        $img = $data === false ? false : @imagecreatefromstring($data);
        if (!$img) throw self::reject('Immagine danneggiata o non decodificabile.');
        if ($q['extension']==='jpg' && function_exists('exif_read_data')) {
            $exif=@exif_read_data($q['path']); $orientation=(int)($exif['Orientation'] ?? 1);
            if ($orientation===3) $img=imagerotate($img,180,0);
            elseif ($orientation===6) $img=imagerotate($img,-90,0);
            elseif ($orientation===8) $img=imagerotate($img,90,0);
        }
        if (in_array($q['extension'],['png','webp'],true)) { imagealphablending($img,false); imagesavealpha($img,true); }
        $out = $q['path'] . '.sanitized';
        $ok = false;
        if ($q['extension']==='jpg') $ok=imagejpeg($img,$out,88);
        elseif ($q['extension']==='png') $ok=imagepng($img,$out,6);
        elseif ($q['extension']==='webp' && function_exists('imagewebp')) $ok=imagewebp($img,$out,85);
        imagedestroy($img);
        if (!$ok || !is_file($out) || filesize($out)<=0) { @unlink($out); throw self::reject('Ricodifica immagine non riuscita.'); }
        @chmod($out,0600);
        $check=@getimagesize($out);
        if (!$check || ($check[2] ?? null)!==$types[$q['extension']]) { @unlink($out); throw self::reject('Immagine ricodificata non valida.'); }
        return array_merge($q,['path'=>$out,'quarantine_path'=>$q['path'],'mime'=>$mime,'ext'=>$q['extension'],'size'=>filesize($out),'sha256'=>hash_file('sha256',$out),'width'=>(int)$check[0],'height'=>(int)$check[1]]);
    }
    private static function validatePdf(string $path): void {
        $size=filesize($path); $head=self::head($path,1024); $tail=self::tail($path,4096);
        if (!preg_match('/^%PDF-(?:1\.[0-7]|2\.0)\b/', $head)) throw self::reject('Intestazione PDF non valida.');
        if (!str_contains($tail,'%%EOF') || !str_contains($tail,'startxref')) throw self::reject('Struttura PDF incompleta.');
        $data=file_get_contents($path); if ($data===false) throw self::reject('PDF non leggibile.');
        if (!preg_match('/\bxref\b|\/XRef\b/', $data)) throw self::reject('Tabella xref PDF mancante.');
        $scan=self::normalizePdfNames($data);
        // Scansiona anche stream FlateDecode, con limite anti decompression bomb.
        if (preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $data, $m)) {
            $total=0;
            foreach ($m[1] as $stream) {
                $decoded=@gzuncompress($stream);
                if ($decoded===false) $decoded=@gzinflate($stream);
                if ($decoded!==false) { $total+=strlen($decoded); if ($total>52428800) throw self::reject('PDF troppo complesso.'); $scan .= "\n" . self::normalizePdfNames($decoded); }
            }
        }
        if (preg_match('#/(?:JavaScript|JS|OpenAction|AA|Launch|EmbeddedFiles?|EF|RichMedia|XFA|SubmitForm|ImportData|GoToR|GoToE|Sound|Movie|Encrypt)\b#', $scan)) {
            throw self::reject('PDF con JavaScript, azioni o file incorporati non ammesso.');
        }
    }
    private static function normalizePdfNames(string $data): string {
        return preg_replace_callback('/#([0-9A-Fa-f]{2})/', static fn($m)=>chr(hexdec($m[1])), $data) ?? $data;
    }
    private static function validateJson(string $path): void {
        $data=file_get_contents($path); if ($data===false || !mb_check_encoding($data,'UTF-8')) throw self::reject('JSON non UTF-8.');
        json_decode($data,true,64,JSON_THROW_ON_ERROR);
    }
    private static function validateCsv(string $path, array $options): void {
        $maxRows=(int)($options['max_rows'] ?? 10000); $maxCols=(int)($options['max_columns'] ?? 50); $maxCell=(int)($options['max_cell'] ?? 2000);
        $h=fopen($path,'rb'); if (!$h) throw self::reject('CSV non leggibile.');
        $rows=0;
        while (($row=fgetcsv($h,0,','))!==false) {
            $rows++; if ($rows>$maxRows) { fclose($h); throw self::reject('CSV con troppe righe.'); }
            if (count($row)>$maxCols) { fclose($h); throw self::reject('CSV con troppe colonne.'); }
            foreach ($row as $cell) if (strlen((string)$cell)>$maxCell) { fclose($h); throw self::reject('CSV con cella troppo lunga.'); }
        }
        fclose($h);
        if ($rows===0) throw self::reject('CSV vuoto.');
    }
}
