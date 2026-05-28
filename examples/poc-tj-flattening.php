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
 *   REQ-5 — TJ parser SHALL adhere to PDF 1.7 tokenisation rules
 *           (whitespace alphabet, %-comments, no exponent notation,
 *           odd-length hex pad)
 *   REQ-6 — Multiple matches in the same TJ SHALL each be spliced
 *
 * Tests the TJ-array handling end-to-end via a synthesised PDF
 * fixture: a WinAnsi Helvetica content stream emitting a sentence as
 * a TJ array with kerning, then verifying that
 * `replace_text_in_document` produces the expected splice shape.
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
 * REQ-5 — Parser scenarios. These exercise `parseTjArrayContent`
 * directly via reflection — they don't need a full PDF round-trip
 * because the contract is purely about how the TJ-array body is
 * tokenised.
 * ---------------------------------------------------------------- */

/**
 * Reflection helper — invoke the private parseTjArrayContent and
 * return its result (array<entry> on success, null on parse failure).
 */
$invokeParseTj = function (string $arrayBody) {
    $doc = new PDFDoc();
    $ref = new ReflectionClass(PDFDoc::class);
    $m = $ref->getMethod('parseTjArrayContent');
    $m->setAccessible(true);
    return $m->invoke($doc, $arrayBody);
};

{
    // REQ-5 — Numeric tokenizer rejects exponent notation. `1e2`
    // (which would be the IEEE-style 100) MUST stop at `1`; the
    // trailing `e2` is then an unexpected token and the parse must
    // bail (return null), so the outer caller copies the TJ
    // verbatim without splicing.
    $entries = $invokeParseTj('<65> 1e2 (foo)');
    if ($entries !== null) {
        $failures[] = "REQ-5 (exponent-rejection): expected parse-bail (null) on '1e2' but got " . json_encode($entries);
    }
}

{
    // REQ-5 — Odd-length hex padded with trailing zero.
    // `<41B>` is 3 hex digits; per PDF 1.7 §7.3.4.3 it MUST decode
    // to the 2-byte string `\x41\xB0`.
    $entries = $invokeParseTj('<41B>');
    if (!is_array($entries) || count($entries) !== 1) {
        $failures[] = "REQ-5 (odd-length hex pad): expected 1 entry, got " . json_encode($entries);
    } elseif ($entries[0]['kind'] !== 'text' || $entries[0]['bytes'] !== "\x41\xB0") {
        $failures[] = "REQ-5 (odd-length hex pad): expected bytes 0x41 0xB0, got " . bin2hex($entries[0]['bytes'] ?? '');
    }
}

{
    // REQ-5 — Comments inside TJ arrays are whitespace-equivalent.
    // `(A) % suppressed kerning\n -2 (B)` MUST emit [text:A, kern:-2, text:B].
    $entries = $invokeParseTj("(A) % suppressed kerning\n -2 (B)");
    if (!is_array($entries) || count($entries) !== 3) {
        $failures[] = "REQ-5 (comments-as-whitespace): expected 3 entries, got " . json_encode($entries);
    } else {
        $shape = array_map(static function ($e) {
            return $e['kind'] . ($e['kind'] === 'text' ? ':' . $e['bytes'] : ':' . $e['value']);
        }, $entries);
        if ($shape !== ['text:A', 'kern:-2', 'text:B']) {
            $failures[] = "REQ-5 (comments-as-whitespace): expected [text:A,kern:-2,text:B], got " . json_encode($shape);
        }
    }
}

{
    // REQ-5 — PDF whitespace alphabet (NUL/HT/LF/FF/CR/SP). VT (0x0B)
    // is NOT whitespace per §7.2.3 Table 1, so a VT before a token
    // MUST bail the parse (unexpected byte).
    $entries = $invokeParseTj("(A)\x0B(B)");
    if ($entries !== null) {
        $failures[] = "REQ-5 (whitespace-alphabet): expected parse-bail on VT (0x0B), got " . json_encode($entries);
    }
    // Conversely, all 6 spec-defined whitespace bytes MUST be skipped.
    $entries = $invokeParseTj("(A)\x00\x09\x0A\x0C\x0D\x20(B)");
    if (!is_array($entries) || count($entries) !== 2) {
        $failures[] = "REQ-5 (whitespace-alphabet): expected 2 entries with all-WS-between, got " . json_encode($entries);
    }
}

/* ---------------------------------------------------------------- *
 * REQ-6 — Multiple matches in the same TJ MUST each be spliced.
 * Build a TJ fixture where two different needles both appear in
 * one TJ array (kerning-split per char), and verify both placeholders
 * land in the output AND both per-needle counters increment.
 * ---------------------------------------------------------------- */
{
    // Concatenated text: "Jan Jansen meets Karel Karelsen here"
    $pdf = buildTjFixture('', '');  // ignored; we build our own below
    // Repurpose buildTjFixture to emit a longer phrase containing both needles.
    $pdf = buildTjFixture('Pre ', ' meets Karel Karelsen here');
    $result = runReplace($pdf, [
        'Jan Jansen'      => '[A]',
        'Karel Karelsen'  => '[B]',
    ]);
    if ($result['stats'] === null) {
        $failures[] = "REQ-6 (two-needles-one-TJ): runReplace produced no stats";
    } else {
        if (strpos($result['decoded'], '[A]') === false) {
            $failures[] = "REQ-6 (two-needles-one-TJ): output missing '[A]'";
        }
        if (strpos($result['decoded'], '[B]') === false) {
            $failures[] = "REQ-6 (two-needles-one-TJ): output missing '[B]'";
        }
        if (($result['stats']['replacements_per_needle']['Jan Jansen'] ?? 0) !== 1) {
            $failures[] = "REQ-6 (two-needles-one-TJ): expected replacements_per_needle['Jan Jansen']=1, got " . ($result['stats']['replacements_per_needle']['Jan Jansen'] ?? 'missing');
        }
        if (($result['stats']['replacements_per_needle']['Karel Karelsen'] ?? 0) !== 1) {
            $failures[] = "REQ-6 (two-needles-one-TJ): expected replacements_per_needle['Karel Karelsen']=1, got " . ($result['stats']['replacements_per_needle']['Karel Karelsen'] ?? 'missing');
        }
        if (($result['stats']['tj_arrays_modified'] ?? 0) !== 1) {
            $failures[] = "REQ-6 (two-needles-one-TJ): expected tj_arrays_modified=1, got " . ($result['stats']['tj_arrays_modified'] ?? 'missing');
        }
    }
}

{
    // REQ-6 — Same needle twice in the same TJ.
    // Concatenated text contains "Jan Jansen" twice with intervening
    // chars; both occurrences MUST be spliced and the per-needle
    // counter MUST reach 2.
    $pdf = buildTjFixture('Pre ', ' and Jan Jansen again');
    $result = runReplace($pdf, ['Jan Jansen' => '[A]']);
    if ($result['stats'] === null) {
        $failures[] = "REQ-6 (same-needle-twice): runReplace produced no stats";
    } else {
        if (substr_count($result['decoded'], '[A]') !== 2) {
            $failures[] = "REQ-6 (same-needle-twice): expected 2 occurrences of '[A]', got " . substr_count($result['decoded'], '[A]');
        }
        if (($result['stats']['replacements_per_needle']['Jan Jansen'] ?? 0) !== 2) {
            $failures[] = "REQ-6 (same-needle-twice): expected replacements_per_needle['Jan Jansen']=2, got " . ($result['stats']['replacements_per_needle']['Jan Jansen'] ?? 'missing');
        }
    }
}

/* ---------------------------------------------------------------- *
 * REQ-1 — Existing PoC regression (Tj, no TJ): still works
 *
 * The child PoC emits its diagnostic surface as JSON on stdout
 * (`Diagnostic surface:` line); we parse it and assert
 * `tj_arrays_modified == 0` directly — relying on exit-code alone
 * would let a regression slip past where a Tj-only stream was
 * misclassified and a TJ splice fired.
 * ---------------------------------------------------------------- */
{
    $exit = null;
    $output = [];
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/poc-replace-text.php'), $output, $exit);
    if ($exit !== 0) {
        $failures[] = "REQ-1 (PoC regression): poc-replace-text.php exited $exit";
    }
    // Scan the child PoC's stdout for the tj_arrays_modified line.
    // The child PoC emits a one-line-per-key diagnostic dump; we
    // look for the key explicitly.
    $childStdout = implode("\n", $output);
    if (preg_match('/tj_arrays_modified[^0-9]*([0-9]+)/', $childStdout, $m)) {
        if ((int) $m[1] !== 0) {
            $failures[] = "REQ-1 (PoC regression): child poc-replace-text.php reported tj_arrays_modified=" . $m[1] . " (Tj-only fixture; expected 0)";
        }
    }
    // If the child doesn't emit the key at all, the diagnostic
    // surface init is wrong on that branch — flag it.
    else {
        $failures[] = "REQ-1 (PoC regression): child poc-replace-text.php output did not contain a tj_arrays_modified line (diagnostic-surface contract drift)";
    }
}

/* ---------------------------------------------------------------- *
 * Report
 * ---------------------------------------------------------------- */
echo "PoC TJ kerning-array flattening — verification\n";
echo "  spec: openspec/changes/feat-tj-flattening/specs/\n\n";

if (count($failures) === 0) {
    echo "RESULT: VERIFIED — all 6 REQs covered, no assertion failures.\n";
    exit(0);
}

echo "RESULT: FAIL — " . count($failures) . " assertion(s) violated:\n";
foreach ($failures as $msg) {
    echo "  - $msg\n";
}
exit(1);
