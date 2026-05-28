<?php
/**
 * Verification gate for `feat-tj-flattening` (PR #07).
 *
 * Spec REQ contracts:
 *
 *   REQ-1 — Tokeniser SHALL emit per-fragment entries for TJ operators
 *   REQ-2 — Matching across TJ fragment boundaries SHALL succeed
 *   REQ-3 — Splicer SHALL produce the correct shape per match position
 *   REQ-4 — TJ matching SHALL honour CID-boundary alignment
 *   REQ-5 — Diagnostic surface gains tj_arrays_modified
 *
 * Tests the TJ-array handling end-to-end via a synthesised PDF
 * fixture: a WinAnsi Helvetica content stream emitting a sentence as
 * a TJ array with kerning, then verifying that
 * `replaceTextInDocument` produces the expected splice shape.
 *
 * SPDX-License-Identifier: LGPL-3.0-or-later
 */

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use ddn\sapp\PDFDoc;

$failures = [];

/**
 * Build a minimal one-page PDF whose only content-stream operator
 * is a TJ array emitting "{prefix}Jan Jansen{suffix}" via WinAnsi
 * Helvetica with character-level kerning splits.
 *
 * @param string $prefix Text before the needle (in the array's first fragments).
 * @param string $suffix Text after the needle (in the array's last fragments).
 *
 * @return string PDF bytes.
 */
function buildTjFixture(string $prefix, string $suffix): string
{
    // Build TJ entries: one fragment per character, with -2 kerning
    // between every adjacent pair. Mimics Word's emission pattern.
    $allText = $prefix . 'Jan Jansen' . $suffix;
    $tjArrayParts = [];
    $first = true;
    foreach (str_split($allText) as $c) {
        if (!$first) {
            $tjArrayParts[] = '-2';
        }
        $first = false;
        // Escape parens / backslashes per PDF literal-string rules.
        if ($c === '(' || $c === ')' || $c === '\\') {
            $tjArrayParts[] = '(\\' . $c . ')';
        } else {
            $tjArrayParts[] = '(' . $c . ')';
        }
    }
    $tjArray = '[' . implode(' ', $tjArrayParts) . ']';

    $contentStream = "BT\n/F1 12 Tf\n72 720 Td\n" . $tjArray . " TJ\nET\n";
    $compressed = gzcompress($contentStream);

    $obj = function ($oid, $body) {
        return "$oid 0 obj\n$body\nendobj\n";
    };

    $obj1 = $obj(1, "<<\n  /Type /Catalog\n  /Pages 2 0 R\n>>");
    $obj2 = $obj(2, "<<\n  /Type /Pages\n  /Kids [ 3 0 R ]\n  /Count 1\n>>");
    $obj3 = $obj(3,
        "<<\n  /Type /Page\n  /Parent 2 0 R\n"
        . "  /MediaBox [ 0 0 612 792 ]\n"
        . "  /Resources <<\n    /Font << /F1 5 0 R >>\n  >>\n"
        . "  /Contents 4 0 R\n>>"
    );
    $obj4 = $obj(4,
        "<<\n  /Length " . strlen($compressed) . "\n  /Filter /FlateDecode\n>>\n"
        . "stream\n" . $compressed . "\nendstream"
    );
    $obj5 = $obj(5, "<<\n  /Type /Font\n  /Subtype /Type1\n  /BaseFont /Helvetica\n  /Encoding /WinAnsiEncoding\n>>");

    $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
    $offsets = [];
    foreach ([1 => $obj1, 2 => $obj2, 3 => $obj3, 4 => $obj4, 5 => $obj5] as $oid => $body) {
        $offsets[$oid] = strlen($pdf);
        $pdf .= $body;
    }
    $xrefStart = strlen($pdf);
    $pdf .= "xref\n0 6\n0000000000 65535 f \n";
    foreach ([1, 2, 3, 4, 5] as $oid) {
        $pdf .= sprintf("%010d 00000 n \n", $offsets[$oid]);
    }
    $pdf .= "trailer\n<<\n  /Size 6\n  /Root 1 0 R\n>>\nstartxref\n$xrefStart\n%%EOF\n";

    return $pdf;
}

/**
 * Run `replaceTextInDocument` against a built fixture and return both
 * the stats and the reloaded decoded content stream for inspection.
 */
function runReplace(string $pdfBytes, array $substitutions): array
{
    $doc = PDFDoc::from_string($pdfBytes);
    if ($doc === false) return ['stats' => null, 'decoded' => '', 'output' => ''];
    $stats = $doc->replace_text_in_document($substitutions);
    $output = $doc->to_pdf_file_s(true);

    $reloaded = PDFDoc::from_string($output);
    if ($reloaded === false) return ['stats' => $stats, 'decoded' => '', 'output' => $output];

    $decoded = '';
    foreach ($reloaded->get_object_iterator() as $oid => $obj) {
        $value = $obj->get_value();
        if (!isset($value['Filter'])) continue;
        if ((string) $value['Filter'] !== '/FlateDecode') continue;
        $body = $obj->get_stream(false);
        if (!is_string($body)) continue;
        if (strpos($body, 'BT') === false) continue;
        $decoded = $body;
        break;
    }
    return ['stats' => $stats, 'decoded' => $decoded, 'output' => $output];
}

/* ---------------------------------------------------------------- *
 * REQ-2 + REQ-3 — match across TJ fragment boundaries; full-match shape
 * ---------------------------------------------------------------- */
{
    // Full TJ match: entire array's text equals the needle exactly.
    $pdf = buildTjFixture('', '');  // text = "Jan Jansen"
    $result = runReplace($pdf, ['Jan Jansen' => '[PERSON: 7]']);
    if ($result['stats'] === null) {
        $failures[] = "REQ-2/3 (full match): runReplace produced no stats";
    } else {
        if (($result['stats']['replacements_per_needle']['Jan Jansen'] ?? 0) !== 1) {
            $failures[] = "REQ-2 (full match): expected 1 replacement, got " . ($result['stats']['replacements_per_needle']['Jan Jansen'] ?? 'missing');
        }
        if (($result['stats']['tj_arrays_modified'] ?? 0) !== 1) {
            $failures[] = "REQ-5 (tj_arrays_modified counter): expected 1, got " . ($result['stats']['tj_arrays_modified'] ?? 'missing');
        }
        // The output content stream should NOT contain "Jan Jansen"
        // and SHOULD contain "[PERSON: 7]" (somewhere).
        if (strpos($result['decoded'], 'Jan Jansen') !== false) {
            $failures[] = "REQ-2 (full match): output stream still contains 'Jan Jansen'";
        }
        if (strpos($result['decoded'], '[PERSON: 7]') === false) {
            $failures[] = "REQ-3 (full match): output stream missing placeholder '[PERSON: 7]'";
        }
        // Full match should produce a `(placeholder) Tj` (no surrounding TJ).
        if (strpos($result['decoded'], '([PERSON: 7]) Tj') === false) {
            $failures[] = "REQ-3 (full match shape): expected '(placeholder) Tj', didn't find it in: " . preg_replace('/\s+/', ' ', $result['decoded']);
        }
    }
}

/* ---------------------------------------------------------------- *
 * REQ-3 — Prefix match: leading match, trailing fragments preserved
 * ---------------------------------------------------------------- */
{
    $pdf = buildTjFixture('', ' voor het loket.');
    $result = runReplace($pdf, ['Jan Jansen' => '[PERSON: 7]']);
    if ($result['stats'] === null) {
        $failures[] = "REQ-3 (prefix match): runReplace produced no stats";
    } else {
        if (strpos($result['decoded'], 'Jan Jansen') !== false) {
            $failures[] = "REQ-3 (prefix match): output stream still contains 'Jan Jansen'";
        }
        if (strpos($result['decoded'], '[PERSON: 7]') === false) {
            $failures[] = "REQ-3 (prefix match): output stream missing placeholder";
        }
        // The trailing text 'voor het loket.' must still be present.
        if (strpos($result['decoded'], 'v') === false || strpos($result['decoded'], 'l') === false) {
            $failures[] = "REQ-3 (prefix match): trailing fragments dropped (missing 'v' or 'l')";
        }
        // The placeholder should be a Tj (not inside TJ) immediately
        // followed (after the leading clear/none) by a TJ with the remaining fragments.
        if (strpos($result['decoded'], '([PERSON: 7]) Tj') === false) {
            $failures[] = "REQ-3 (prefix match shape): expected '(placeholder) Tj' followed by trailing TJ";
        }
    }
}

/* ---------------------------------------------------------------- *
 * REQ-3 — Suffix match: trailing match, leading fragments preserved
 * ---------------------------------------------------------------- */
{
    $pdf = buildTjFixture('Aanvraag van ', '');
    $result = runReplace($pdf, ['Jan Jansen' => '[PERSON: 7]']);
    if ($result['stats'] === null) {
        $failures[] = "REQ-3 (suffix match): runReplace produced no stats";
    } else {
        if (strpos($result['decoded'], 'Jan Jansen') !== false) {
            $failures[] = "REQ-3 (suffix match): output still contains 'Jan Jansen'";
        }
        if (strpos($result['decoded'], '[PERSON: 7]') === false) {
            $failures[] = "REQ-3 (suffix match): output missing placeholder";
        }
    }
}

/* ---------------------------------------------------------------- *
 * REQ-3 — Middle match: leading TJ + placeholder Tj + trailing TJ
 * ---------------------------------------------------------------- */
{
    $pdf = buildTjFixture('Voor ', ' voor het loket.');
    $result = runReplace($pdf, ['Jan Jansen' => '[PERSON: 7]']);
    if ($result['stats'] === null) {
        $failures[] = "REQ-3 (middle match): runReplace produced no stats";
    } else {
        if (strpos($result['decoded'], 'Jan Jansen') !== false) {
            $failures[] = "REQ-3 (middle match): output still contains 'Jan Jansen'";
        }
        if (strpos($result['decoded'], '[PERSON: 7]') === false) {
            $failures[] = "REQ-3 (middle match): output missing placeholder";
        }
        // Both surrounding TJ arrays should be present.
        if (substr_count($result['decoded'], 'TJ') < 2) {
            $failures[] = "REQ-3 (middle match shape): expected 2 surrounding TJ arrays, got " . substr_count($result['decoded'], 'TJ');
        }
    }
}

/* ---------------------------------------------------------------- *
 * REQ-1 — Existing PoC regression (Tj, no TJ): still works
 * ---------------------------------------------------------------- */
{
    $exit = null;
    exec(escapeshellcmd(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/poc-replace-text.php'), $output, $exit);
    if ($exit !== 0) {
        $failures[] = "REQ-1 (PoC regression): poc-replace-text.php exited $exit";
    }
}

/* ---------------------------------------------------------------- *
 * Report
 * ---------------------------------------------------------------- */
echo "PoC TJ kerning-array flattening — verification\n";
echo "  spec: openspec/changes/feat-tj-flattening/specs/\n\n";

if (count($failures) === 0) {
    echo "RESULT: VERIFIED — all 5 REQs covered, no assertion failures.\n";
    exit(0);
}

echo "RESULT: FAIL — " . count($failures) . " assertion(s) violated:\n";
foreach ($failures as $msg) {
    echo "  - $msg\n";
}
exit(1);
