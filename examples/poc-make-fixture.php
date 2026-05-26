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
 * SPDX-License-Identifier: LGPL-3.0-or-later
 */

declare(strict_types=1);

namespace ddn\sapp\examples\poc;

/**
 * Build the page content stream that places the needle text on the page.
 *
 * Uses absolute PDF text-object operators (BT/ET, Tf, Td, Tj) per
 * PDF 1.7 §9.4.1. WinAnsi font means ASCII bytes pass through literally
 * — the body of the Tj string IS the searchable byte sequence.
 *
 * @return string The uncompressed content-stream bytes.
 */
function buildContentStream(): string
{
    $body = "Aanvraag van Jan Jansen voor het loket.";
    return "BT\n/F1 12 Tf\n72 720 Td\n("
        . $body
        . ") Tj\nET\n";
}//end buildContentStream()


/**
 * Wrap the given object body in the standard `oid 0 obj ... endobj`
 * syntax. Returns the bytes ready to be concatenated into the PDF.
 *
 * @param int    $oid  Object id.
 * @param string $body Object body (dictionary, stream, etc.) — already serialised.
 *
 * @return string
 */
function obj(int $oid, string $body): string
{
    return $oid . " 0 obj\n" . $body . "\nendobj\n";
}//end obj()


$contentStream    = buildContentStream();
$compressedStream = (string) gzcompress($contentStream);

// Object table — PDF 1.4 minimal viable shape:
//   1 /Catalog → 2 /Pages → 3 /Page → 4 /Contents stream
//   5 /Font (Helvetica, base font — no descriptor, no widths needed
//     for a standard base font in PDF readers).
$obj1 = obj(oid: 1, body: "<<\n  /Type /Catalog\n  /Pages 2 0 R\n>>");

$obj2 = obj(oid: 2, body: "<<\n  /Type /Pages\n  /Kids [ 3 0 R ]\n  /Count 1\n>>");

$obj3 = obj(
    oid: 3,
    body: "<<\n  /Type /Page\n  /Parent 2 0 R\n"
        . "  /MediaBox [ 0 0 612 792 ]\n"
        . "  /Resources <<\n    /Font << /F1 5 0 R >>\n    /ProcSet [ /PDF /Text ]\n  >>\n"
        . "  /Contents 4 0 R\n>>"
);

$obj4 = obj(
    oid: 4,
    body: "<<\n  /Length " . strlen($compressedStream) . "\n  /Filter /FlateDecode\n>>\n"
        . "stream\n" . $compressedStream . "\nendstream"
);

$obj5 = obj(
    oid: 5,
    body: "<<\n  /Type /Font\n  /Subtype /Type1\n  /BaseFont /Helvetica\n  /Encoding /WinAnsiEncoding\n>>"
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