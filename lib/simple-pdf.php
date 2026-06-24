<?php
declare(strict_types=1);

function pdf_text(string $value): string
{
    $value = preg_replace('/\s+/u', ' ', trim($value)) ?? '';
    if (function_exists('iconv')) {
        $converted = iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $value);
        if (is_string($converted)) {
            $value = $converted;
        }
    }
    return str_replace(array('\\', '(', ')'), array('\\\\', '\\(', '\\)'), $value);
}

function pdf_lines(string $text, int $maxChars): array
{
    $words = preg_split('/\s+/', trim($text)) ?: array();
    $lines = array();
    $line = '';

    foreach ($words as $word) {
        $candidate = $line === '' ? $word : $line . ' ' . $word;
        if ($line !== '' && strlen($candidate) > $maxChars) {
            $lines[] = $line;
            $line = $word;
        } else {
            $line = $candidate;
        }
    }
    if ($line !== '') {
        $lines[] = $line;
    }

    return $lines ?: array('');
}

function pdf_build_partner_convention(array $partner, string $logoPath): string
{
    $objects = array();
    $stream = "q\n0.055 0.055 0.055 rg\n0 0 595 842 re f\n";
    $stream .= "0.882 0.161 0.133 rg\n0 742 595 100 re f\nQ\n";

    $imageObject = 0;
    $logoData = is_file($logoPath) ? (string) file_get_contents($logoPath) : '';
    $logoInfo = $logoData !== '' ? @getimagesize($logoPath) : false;
    if (is_array($logoInfo) && ($logoInfo[2] ?? null) === IMAGETYPE_JPEG) {
        $imageObject = 6;
        $stream .= "q\n70 0 0 70 42 757 cm\n/Logo Do\nQ\n";
    } else {
        $stream .= "q\n0 0 0 rg\n42 757 70 70 re f\nQ\n";
        $stream .= "BT /F2 15 Tf 1 1 1 rg 52 788 Td (6CENTO) Tj ET\n";
        $stream .= "BT /F2 12 Tf 0.882 0.161 0.133 rg 60 770 Td (TEAM) Tj ET\n";
    }

    $stream .= "BT /F2 25 Tf 1 1 1 rg 132 793 Td (CONVENZIONE PARTNER) Tj ET\n";
    $stream .= "BT /F1 11 Tf 1 1 1 rg 133 772 Td (Documento riservato ai membri 6CENTO TEAM) Tj ET\n";

    $name = pdf_text((string) ($partner['name'] ?? 'Partner'));
    $code = pdf_text((string) ($partner['discount_code'] ?? ''));
    $description = trim((string) ($partner['discount_description'] ?? ''));
    $address = trim((string) ($partner['address'] ?? ''));
    if ($address === '') {
        $address = trim((string) ($partner['city'] ?? ''));
    }
    $phone = trim((string) ($partner['contact_phone'] ?? ''));
    if ($phone === '') {
        $phone = trim((string) ($partner['phone'] ?? ''));
    }

    $stream .= "BT /F2 12 Tf 0.882 0.161 0.133 rg 46 700 Td (PARTNER) Tj ET\n";
    $stream .= "BT /F2 28 Tf 1 1 1 rg 46 666 Td ({$name}) Tj ET\n";

    $y = 615;
    if ($code !== '') {
        $stream .= "q\n0.11 0.11 0.11 rg\n46 548 503 58 re f\n0.882 0.161 0.133 RG\n1.4 w\n46 548 503 58 re S\nQ\n";
        $stream .= "BT /F1 10 Tf 0.72 0.72 0.72 rg 62 584 Td (CODICE CONVENZIONE) Tj ET\n";
        $stream .= "BT /F2 23 Tf 1 1 1 rg 62 559 Td ({$code}) Tj ET\n";
        $y = 515;
    }

    $sections = array();
    if ($description !== '') {
        $sections[] = array('DESCRIZIONE', $description);
    }
    if ($address !== '') {
        $sections[] = array('SEDE / ZONA', $address);
    }
    if ($phone !== '') {
        $sections[] = array('TELEFONO', $phone);
    }

    foreach ($sections as $section) {
        $stream .= "BT /F2 10 Tf 0.882 0.161 0.133 rg 46 {$y} Td (" . pdf_text($section[0]) . ") Tj ET\n";
        $y -= 20;
        foreach (pdf_lines((string) $section[1], 78) as $line) {
            $stream .= "BT /F1 11 Tf 0.9 0.9 0.9 rg 46 {$y} Td (" . pdf_text($line) . ") Tj ET\n";
            $y -= 16;
        }
        $y -= 18;
    }

    $generated = pdf_text('Generato il ' . date('d/m/Y'));
    $note = 'Documento riservato ai membri della community 6CENTO TEAM. Mostrare al partner per accedere alla convenzione dedicata.';
    $stream .= "q\n0.12 0.12 0.12 rg\n46 92 503 105 re f\nQ\n";
    $stream .= "BT /F2 10 Tf 0.882 0.161 0.133 rg 62 174 Td (NOTA) Tj ET\n";
    $noteY = 153;
    foreach (pdf_lines($note, 76) as $line) {
        $stream .= "BT /F1 10 Tf 0.9 0.9 0.9 rg 62 {$noteY} Td (" . pdf_text($line) . ") Tj ET\n";
        $noteY -= 15;
    }
    $stream .= "BT /F1 9 Tf 0.62 0.62 0.62 rg 46 55 Td ({$generated}) Tj ET\n";
    $stream .= "BT /F2 10 Tf 1 1 1 rg 402 55 Td (6CENTOTEAM.IT) Tj ET\n";

    $resources = '<< /Font << /F1 5 0 R /F2 4 0 R >>';
    if ($imageObject > 0) {
        $resources .= ' /XObject << /Logo 6 0 R >>';
    }
    $resources .= ' >>';

    $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
    $objects[2] = '<< /Type /Pages /Kids [3 0 R] /Count 1 >>';
    $objects[3] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources ' . $resources . ' /Contents 7 0 R >>';
    $objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
    $objects[5] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
    if ($imageObject > 0) {
        $objects[6] = '<< /Type /XObject /Subtype /Image /Width ' . (int) $logoInfo[0]
            . ' /Height ' . (int) $logoInfo[1]
            . ' /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length '
            . strlen($logoData) . " >>\nstream\n" . $logoData . "\nendstream";
    } else {
        $objects[6] = '<< >>';
    }
    $objects[7] = '<< /Length ' . strlen($stream) . " >>\nstream\n" . $stream . "endstream";

    $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
    $offsets = array(0);
    for ($i = 1; $i <= 7; $i++) {
        $offsets[$i] = strlen($pdf);
        $pdf .= $i . " 0 obj\n" . $objects[$i] . "\nendobj\n";
    }
    $xref = strlen($pdf);
    $pdf .= "xref\n0 8\n0000000000 65535 f \n";
    for ($i = 1; $i <= 7; $i++) {
        $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
    }
    $pdf .= "trailer\n<< /Size 8 /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF";

    return $pdf;
}
