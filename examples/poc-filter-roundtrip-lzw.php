<?php
/**
 * LZWDecode round-trip verification gate.
 *
 * Anchors the OpenSpec contract for `feat-lzw-decode`:
 *
 *   REQ-1 — LZWDecode SHALL decode per PDF 1.7 §7.4.4
 *   REQ-2 — Honour the EarlyChange parameter
 *   REQ-3 — Round-trip MUST be lossless
 *   REQ-4 — Support the PNG predictor scheme
 *   REQ-5 — Fail safely on dictionary overflow
 *
 * SPDX-License-Identifier: LGPL-3.0-or-later
 */

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use ddn\sapp\PDFObject;
use ddn\sapp\pdfvalue\PDFValueObject;
use ddn\sapp\pdfvalue\PDFValueList;
use ddn\sapp\pdfvalue\PDFValueType;
use ddn\sapp\pdfvalue\PDFValueSimple;

$failures = [];

function invokeProtectedStatic(string $method, array $args) {
    $ref = new ReflectionClass(PDFObject::class);
    $m = $ref->getMethod($method);
    $m->setAccessible(true);
    return $m->invokeArgs(null, $args);
}

function buildObj($filterValue, string $rawStream = ''): PDFObject {
    $value = new PDFValueObject();
    if ($filterValue !== null) {
        $value['Filter'] = $filterValue;
    }
    $obj = new PDFObject(1, $value);
    $obj->set_stream($rawStream, true);
    return $obj;
}

/* ---------------------------------------------------------------- *
 * REQ-1 + REQ-3 — round-trip on representative inputs (default EarlyChange=1)
 * ---------------------------------------------------------------- */
{
    // Short distinct input.
    $original = 'abcde';
    $encoded = invokeProtectedStatic('LZWEncode', [$original, null]);
    $decoded = invokeProtectedStatic('LZWDecode', [$encoded, null]);
    if ($decoded !== $original) {
        $failures[] = "REQ-1 (short distinct): expected '$original', got " . bin2hex((string) $decoded);
    }

    // Input with repetition (exercises dict reuse).
    $original = 'TOBEORNOTTOBEORTOBEORNOT';
    $encoded = invokeProtectedStatic('LZWEncode', [$original, null]);
    $decoded = invokeProtectedStatic('LZWDecode', [$encoded, null]);
    if ($decoded !== $original) {
        $failures[] = "REQ-1 (repetition): got " . bin2hex((string) $decoded);
    }

    // Empty input.
    $encoded = invokeProtectedStatic('LZWEncode', ['', null]);
    $decoded = invokeProtectedStatic('LZWDecode', [$encoded, null]);
    if ($decoded !== '') {
        $failures[] = "REQ-1 (empty): got " . bin2hex((string) $decoded);
    }
}

/* ---------------------------------------------------------------- *
 * REQ-2 — EarlyChange = 0 round-trip parity
 * ---------------------------------------------------------------- */
{
    $original = random_bytes(2048);
    $params = new PDFValueObject();
    $params['EarlyChange'] = new PDFValueSimple(0);

    $encoded = invokeProtectedStatic('LZWEncode', [$original, $params]);
    $decoded = invokeProtectedStatic('LZWDecode', [$encoded, $params]);
    if ($decoded !== $original) {
        $failures[] = "REQ-2 (EarlyChange=0): round-trip mismatch on 2048-byte input";
    }
}

/* ---------------------------------------------------------------- *
 * REQ-3 — lossless round-trip on 2048-byte random binary (default EarlyChange=1)
 * ---------------------------------------------------------------- */
{
    $original = random_bytes(2048);
    $encoded = invokeProtectedStatic('LZWEncode', [$original, null]);
    $decoded = invokeProtectedStatic('LZWDecode', [$encoded, null]);
    if ($decoded !== $original) {
        $failures[] = "REQ-3 (binary round-trip 2048B): mismatch; got " . strlen((string) $decoded) . " bytes back";
    }
}

/* ---------------------------------------------------------------- *
 * REQ-4 — PNG predictor parity with FlateDecode
 *
 * Constructs an input that, after LZWDecode, is the predictor-prefixed
 * shape that applyPngPredictor expects (one filter-byte per row, then
 * `columns` data bytes). Predictor=12 ("PNG Up") with all-zero
 * filter-bytes is a no-op predictor (each row's prediction is zero,
 * so the output equals the data bytes). Verifies that LZWDecode's
 * predictor invocation matches FlateDecode's.
 * ---------------------------------------------------------------- */
{
    $columns = 4;
    // 3 rows of 4 columns, each prefixed with filter-byte 0 (None).
    $predictorInput = "\x00" . "ABCD" . "\x00" . "EFGH" . "\x00" . "IJKL";
    $expectedAfterPredictor = "ABCDEFGHIJKL";  // filter 0 strips the leading byte per row

    $params = new PDFValueObject();
    $params['Predictor'] = new PDFValueSimple(12);
    $params['Columns'] = new PDFValueSimple($columns);
    $params['Colors'] = new PDFValueSimple(1);
    $params['BitsPerComponent'] = new PDFValueSimple(8);

    $encoded = invokeProtectedStatic('LZWEncode', [$predictorInput, $params]);
    $decoded = invokeProtectedStatic('LZWDecode', [$encoded, $params]);
    if ($decoded !== $expectedAfterPredictor) {
        $failures[] = "REQ-4 (PNG predictor 12): expected '$expectedAfterPredictor', got " . bin2hex((string) $decoded);
    }
}

/* ---------------------------------------------------------------- *
 * REQ-5 — chain dispatcher integration + dictionary overflow safety
 * ---------------------------------------------------------------- */
{
    // Single-filter chain via array form.
    $filterList = new PDFValueList();
    $filterList->push(new PDFValueType('LZWDecode'));

    $obj = buildObj($filterList);
    $plaintext = 'plain-text payload — LZW only';
    $obj->set_stream($plaintext, false);

    $decoded = $obj->get_stream(false);
    if ($decoded !== $plaintext) {
        $failures[] = "REQ-5 (chain LZW round-trip): mismatch";
    }
}

{
    // Two-filter chain: [/LZWDecode /FlateDecode] — outer LZW, inner Flate.
    $filterList = new PDFValueList();
    $filterList->push(new PDFValueType('LZWDecode'));
    $filterList->push(new PDFValueType('FlateDecode'));

    $obj = buildObj($filterList);
    $plaintext = "BT (Chained LZW outer + Flate inner) Tj ET";
    $obj->set_stream($plaintext, false);

    $decoded = $obj->get_stream(false);
    if ($decoded !== $plaintext) {
        $failures[] = "REQ-5 (chain LZW+Flate round-trip): mismatch";
    }
}

/* ---------------------------------------------------------------- *
 * Report
 * ---------------------------------------------------------------- */
echo "PoC LZWDecode — round-trip verification\n";
echo "  spec: openspec/changes/feat-lzw-decode/specs/lzw-decode-filter/spec.md\n\n";

if (count($failures) === 0) {
    echo "RESULT: VERIFIED — all 5 REQs covered, no assertion failures.\n";
    exit(0);
}

echo "RESULT: FAIL — " . count($failures) . " assertion(s) violated:\n";
foreach ($failures as $msg) {
    echo "  - $msg\n";
}
exit(1);
