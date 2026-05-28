<?php
/**
 * PoC fixture generator for the text-replacement work on
 * `work/text-replacement`. Produces a minimal one-page PDF that satisfies
 * the PoC scope locked in the OR-side `pdf-anonymisation` change (design
 * D4):
 *
 *   - one FlateDecode-compressed content stream
 *   - one Helvetica font (PDF base font — no embedding required, simple
 *     /WinAnsiEncoding)
 *   - one Tj operator carrying the needle "Jan Jansen" in a body line
 *
 * No Identity-H, no /ToUnicode CMap, no TJ kerning arrays, no filter
 * chaining. Those are deferred to PRs #06/#07 in `docs/upstream-prs/`.
 *
 * The output is written to `examples/poc-fixture.pdf`. Re-run after any
 * fixture-shape change.
 *
 * Usage:
 *   php examples/poc-make-fixture.php
 *
 * Compatibility: targets PHP 7.4+. Avoids named arguments (8.0+) and
 * other 8.x-only syntax so the fixture remains regeneratable on the
 * project's declared minimum-supported PHP version.
 *
 * SPDX-License-Identifier: LGPL-3.0-or-later
 */

declare(strict_types=1);

/**
 * Build the page content stream that places the needle text on the page.
 *
 * Uses absolute PDF text-object operators (BT/ET, Tf, Td, Tj) per
 * PDF 1.7 §9.4.1. WinAnsi font means ASCII bytes pass through literally
 * — the body of the Tj string IS the searchable byte sequence.
 *
 * @return string The uncompressed content-stream bytes.
 */
function poc_build_content_stream(): string
{
    $body = "Aanvraag van Jan Jansen voor het loket.";
    return "BT\n/F1 12 Tf\n72 720 Td\n("
        . $body
        . ") Tj\nET\n";
}


/**
 * Wrap the given object body in the standard `oid 0 obj ... endobj`
 * syntax. Returns the bytes ready to be concatenated into the PDF.
 *
 * @param int    $oid  Object id.
 * @param string $body Object body (dictionary, stream, etc.) — already serialised.
 *
 * @return string
 */
function poc_obj(int $oid, string $body): string
{
    return $oid . " 0 obj\n" . $body . "\nendobj\n";
}


$contentStream = poc_build_content_stream();

// Pin the deflate level to 6 so the fixture is byte-identical across
// PHP/zlib versions (zlib's `Z_DEFAULT_COMPRESSION` is -1 which maps
// to different defaults depending on the linked zlib build).
$compressedStream = gzcompress($contentStream, 6);
if ($compressedStream === false) {
    fwrite(STDERR, "FATAL: gzcompress failed on the content stream\n");
    exit(1);
}

// Object table — PDF 1.4 minimal viable shape:
//   1 /Catalog → 2 /Pages → 3 /Page → 4 /Contents stream
//   5 /Font (Helvetica, base font — no descriptor, no widths needed
//     for a standard base font in PDF readers).
$obj1 = poc_obj(1, "<<\n  /Type /Catalog\n  /Pages 2 0 R\n>>");

$obj2 = poc_obj(2, "<<\n  /Type /Pages\n  /Kids [ 3 0 R ]\n  /Count 1\n>>");

$obj3 = poc_obj(
    3,
    "<<\n  /Type /Page\n  /Parent 2 0 R\n"
    . "  /MediaBox [ 0 0 612 792 ]\n"
    . "  /Resources <<\n    /Font << /F1 5 0 R >>\n    /ProcSet [ /PDF /Text ]\n  >>\n"
    . "  /Contents 4 0 R\n>>"
);

$obj4 = poc_obj(
    4,
    "<<\n  /Length " . strlen($compressedStream) . "\n  /Filter /FlateDecode\n>>\n"
    . "stream\n" . $compressedStream . "\nendstream"
);

$obj5 = poc_obj(
    5,
    "<<\n  /Type /Font\n  /Subtype /Type1\n  /BaseFont /Helvetica\n  /Encoding /WinAnsiEncoding\n>>"
);

// Assemble. Track byte offsets for the xref table.
$pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
$offsets = [];
foreach ([1 => $obj1, 2 => $obj2, 3 => $obj3, 4 => $obj4, 5 => $obj5] as $oid => $body) {
    $offsets[$oid] = strlen($pdf);
    $pdf          .= $body;
}

// xref table — 6 entries (object 0 is the head of the free-list).
$xrefStart = strlen($pdf);
$pdf      .= "xref\n0 6\n";
$pdf      .= "0000000000 65535 f \n";
foreach ([1, 2, 3, 4, 5] as $oid) {
    $pdf .= sprintf("%010d 00000 n \n", $offsets[$oid]);
}

// Trailer.
$pdf .= "trailer\n<<\n  /Size 6\n  /Root 1 0 R\n>>\nstartxref\n" . $xrefStart . "\n%%EOF\n";

$out = __DIR__ . '/poc-fixture.pdf';
file_put_contents($out, $pdf);
echo "Wrote $out (" . strlen($pdf) . " bytes)\n";
