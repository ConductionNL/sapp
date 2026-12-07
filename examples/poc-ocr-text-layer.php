<?php
/**
 * Verification gate for OCR text layers (Tesseract's GlyphLessFont).
 *
 * An OCR engine writes the recognised text of a scanned page as an
 * invisible text layer (render mode 3) in a Type0 Identity-H font whose
 * ToUnicode CMap is ONE identity range, `<0000> <FFFF> <0000>`, and every
 * word as its own hex TJ operand with a trailing space or punctuation.
 *
 *   REQ-1 — a bfrange wider than 256 codes resolves on lookup (both ways)
 *           without being expanded; an array-form wide range is still skipped
 *   REQ-2 — replaceTextInDocument matches in such a text layer
 *   REQ-3 — a match that ends inside a multi-byte CID operand ("Jansen" in
 *           "Jansen, ") is split at the CID boundary, not skipped
 *   REQ-4 — no replaced value is left in the re-read output
 *
 * SPDX-License-Identifier: LGPL-3.0-or-later
 */

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use ddn\sapp\CMap;
use ddn\sapp\PDFDoc;

$failures = [];

$identityCmap = "/CIDInit /ProcSet findresource begin\n12 dict begin\nbegincmap\n"
    . "1 begincodespacerange\n<0000> <FFFF>\nendcodespacerange\n"
    . "1 beginbfrange\n<0000> <FFFF> <0000>\nendbfrange\nendcmap\nend\nend\n";

/* REQ-1 */
{
    $cmap = CMap::fromStream($identityCmap);
    if ($cmap->isEmpty()) $failures[] = 'REQ-1: identity range left the map empty';
    if ($cmap->cidWidth() !== 2) $failures[] = 'REQ-1: expected cid width 2, got ' . $cmap->cidWidth();
    if ($cmap->cidToUnicode("\x00\x4a") !== 'J') $failures[] = 'REQ-1: <004a> did not resolve to J';
    if ($cmap->cidToUnicode("\x00\xe9") !== 'é') $failures[] = 'REQ-1: <00e9> did not resolve to é';
    if ($cmap->unicodeToCid('[') !== "\x00\x5b") $failures[] = 'REQ-1: [ did not encode to <005b>';
    if ($cmap->cidToUnicode("\x4a") !== '') $failures[] = 'REQ-1: a one-byte code resolved in a two-byte range';

    $arrayWide = CMap::fromStream("1 beginbfrange\n<0000> <0200> [<0041> <0042>]\nendbfrange\n");
    if (!$arrayWide->isEmpty()) $failures[] = 'REQ-1: an array-form wide range was not skipped';

    $offset = CMap::fromStream("1 beginbfrange\n<1000> <1FFF> <0041>\nendbfrange\n");
    if ($offset->cidToUnicode("\x10\x01") !== 'B') $failures[] = 'REQ-1: offset range <1001> did not resolve to B';
    if ($offset->unicodeToCid('A') !== "\x10\x00") $failures[] = 'REQ-1: A did not encode to <1000>';
    if ($offset->unicodeToCid('0') !== null) $failures[] = 'REQ-1: 0 (below the range) encoded';
}

/* Fixture: one page, a word-per-TJ invisible OCR line. */
function ocr_hex(string $text): string {
    return strtoupper(bin2hex(mb_convert_encoding($text, 'UTF-16BE', 'UTF-8')));
}
function ocr_fixture(string $cmap): string {
    $content = "BT\n3 Tr 1 0 0 1 37 180 Tm /f-0-0 17 Tf 92 Tz [ <" . ocr_hex('Jansen, ') . "> ] TJ 41 0 Td [ <"
        . ocr_hex('BSN ') . "> ] TJ 40 0 Td [ <" . ocr_hex('123456782 ') . "> ] TJ 60 0 Td [ <"
        . ocr_hex('j.jansen@example.nl') . "> ] TJ\nET\n";
    $stream = gzcompress($content);
    $objects = [
        1 => "<< /Type /Catalog /Pages 2 0 R >>",
        2 => "<< /Type /Pages /Kids [3 0 R] /Count 1 >>",
        3 => "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 252] /Contents 4 0 R /Resources << /Font << /f-0-0 5 0 R >> >> >>",
        4 => "<< /Length " . strlen($stream) . " /Filter /FlateDecode >>\nstream\n" . $stream . "\nendstream",
        5 => "<< /Type /Font /Subtype /Type0 /BaseFont /GlyphLessFont /Encoding /Identity-H /DescendantFonts [6 0 R] /ToUnicode 7 0 R >>",
        6 => "<< /Type /Font /Subtype /CIDFontType2 /BaseFont /GlyphLessFont /CIDSystemInfo << /Registry (Adobe) /Ordering (Identity) /Supplement 0 >> /DW 500 >>",
        7 => "<< /Length " . strlen($cmap) . " >>\nstream\n" . $cmap . "\nendstream",
    ];
    $pdf = "%PDF-1.5\n";
    $offsets = [];
    foreach ($objects as $oid => $body) {
        $offsets[$oid] = strlen($pdf);
        $pdf .= "$oid 0 obj\n$body\nendobj\n";
    }
    $xref = strlen($pdf);
    $pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
    foreach ($offsets as $off) $pdf .= sprintf("%010d 00000 n \n", $off);
    $pdf .= "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";
    return $pdf;
}

/* REQ-2 .. REQ-4 */
{
    $doc = PDFDoc::from_string(ocr_fixture($identityCmap));
    $stats = $doc->replace_text_in_document([
        'j.jansen@example.nl' => '[EMAIL: 2]',
        '123456782'           => '[BSN: 1]',
        'Jansen'              => '[PERSON: 3]',
    ]);
    foreach (['j.jansen@example.nl', '123456782', 'Jansen'] as $needle) {
        if (($stats['replacements_per_needle'][$needle] ?? 0) !== 1) {
            $failures[] = "REQ-2/3: '$needle' replaced " . ($stats['replacements_per_needle'][$needle] ?? 0) . ' times, expected 1';
        }
    }
    if ($stats['cid_split_mismatch'] !== []) $failures[] = 'REQ-3: cid_split_mismatch reported';

    $out = (string) $doc->to_pdf_file_s(true);
    $reread = PDFDoc::from_string($out);
    $decoded = '';
    foreach ($reread->get_object_iterator() as $obj) {
        $stream = $obj->get_stream(false);
        if (is_string($stream) && strpos($stream, 'BT') !== false) $decoded .= $stream;
    }
    foreach (['Jansen', '123456782', 'j.jansen@example.nl'] as $value) {
        if (stripos($decoded, ocr_hex($value)) !== false) $failures[] = "REQ-4: '$value' is still in the text layer";
    }
    if (stripos($decoded, ocr_hex(', ')) === false) $failures[] = 'REQ-3: the unmatched tail ", " was lost';
}

if ($failures === []) {
    echo "RESULT: VERIFIED — all 4 REQs covered, no assertion failures.\n";
    exit(0);
}
echo 'RESULT: FAIL — ' . count($failures) . " assertion(s) violated:\n";
foreach ($failures as $failure) echo "  - $failure\n";
exit(1);
