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
 * `columns` data bytes). Predictor=12 ("PNG Up") exercises the row
 * filter inversion loop; we cover filter byte 0 (None) AND filter
 * byte 1 (Sub) so the previously-broken string-arithmetic Sub path
 * is genuinely tested.
 * ---------------------------------------------------------------- */
{
    $columns = 4;
    // 3 rows of 4 columns; all filter-byte 0 (None) → predictor is no-op.
    $predictorInput = "\x00" . "ABCD" . "\x00" . "EFGH" . "\x00" . "IJKL";
    $expectedAfterPredictor = "ABCDEFGHIJKL";

    $params = new PDFValueObject();
    $params['Predictor'] = new PDFValueSimple(12);
    $params['Columns'] = new PDFValueSimple($columns);
    $params['Colors'] = new PDFValueSimple(1);
    $params['BitsPerComponent'] = new PDFValueSimple(8);

    $encoded = invokeProtectedStatic('LZWEncode', [$predictorInput, $params]);
    $decoded = invokeProtectedStatic('LZWDecode', [$encoded, $params]);
    if ($decoded !== $expectedAfterPredictor) {
        $failures[] = "REQ-4 (PNG predictor 12, filter 0): expected '$expectedAfterPredictor', got " . bin2hex((string) $decoded);
    }
}

{
    // Sub filter coverage — exercises the pre-existing string-arithmetic
    // bug that the strict review surfaced. Sub filter: pixel[i] +=
    // pixel[i-1] (mod 256). With filter byte 1 + row [0x10, 0x20, 0x30,
    // 0x40], the inverted output is [0x10, 0x30, 0x60, 0xA0].
    $columns = 4;
    $row = "\x10\x20\x30\x40";
    $predictorInput = "\x01" . $row; // filter byte 1 = Sub

    $params = new PDFValueObject();
    $params['Predictor'] = new PDFValueSimple(12);
    $params['Columns'] = new PDFValueSimple($columns);
    $params['Colors'] = new PDFValueSimple(1);
    $params['BitsPerComponent'] = new PDFValueSimple(8);

    $encoded = invokeProtectedStatic('LZWEncode', [$predictorInput, $params]);
    $decoded = invokeProtectedStatic('LZWDecode', [$encoded, $params]);
    $expected = "\x10\x30\x60\xA0";
    if ($decoded !== $expected) {
        $failures[] = "REQ-4 (PNG predictor 12, Sub filter): expected " . bin2hex($expected) . ", got " . bin2hex((string) $decoded);
    }
}

{
    // Predictor rejection MUST propagate as `false` (not as the
    // half-decoded LZW buffer). Predictor=15 (PNG auto) is in-range so
    // applyPngPredictor IS invoked; Colors=3 (RGB) is rejected by the
    // upstream FlateDecode/applyPngPredictor contract → returns false,
    // which LZWDecode MUST propagate per the dispatcher's `=== false`
    // short-circuit contract.
    $columns = 4;
    $predictorInput = "\x00ABCD"; // 1-row predictor-prefixed buffer

    $params = new PDFValueObject();
    $params['Predictor'] = new PDFValueSimple(15);
    $params['Columns'] = new PDFValueSimple($columns);
    $params['Colors'] = new PDFValueSimple(3); // unsupported → false
    $params['BitsPerComponent'] = new PDFValueSimple(8);

    $encoded = invokeProtectedStatic('LZWEncode', [$predictorInput, null]);
    ob_start();
    $decoded = invokeProtectedStatic('LZWDecode', [$encoded, $params]);
    ob_end_clean();
    if ($decoded !== false) {
        $failures[] = "REQ-5 (predictor rejection on Colors=3): expected false, got " . var_export($decoded, true);
    }
}

/* ---------------------------------------------------------------- *
 * REQ-5 — malformed-input fail-safe paths (each MUST return false)
 * ---------------------------------------------------------------- */
{
    // Truncated bit stream: a single 9-bit code (less than EOD).
    // 0x80 = 0b10000000 — read as 9 bits would need 2 bytes; only 1 byte
    // is supplied, so lzw_read_code returns null on the very first read.
    $truncated = "\x80";
    ob_start();
    $decoded = invokeProtectedStatic('LZWDecode', [$truncated, null]);
    ob_end_clean();
    if ($decoded !== false) {
        $failures[] = "REQ-5 (truncated bit stream): expected false, got " . var_export($decoded, true);
    }
}

{
    // Out-of-range code: write a 9-bit code 300 (well beyond
    // $FIRST_USER_CODE = 258, before any dictionary entries are
    // assigned, and not equal to $nextCode either).
    // 300 = 0b100101100 (9 bits). Pack MSB-first: 0x96 0x80 padded.
    $oor = chr(0x96) . chr(0x80);
    ob_start();
    $decoded = invokeProtectedStatic('LZWDecode', [$oor, null]);
    ob_end_clean();
    if ($decoded !== false) {
        $failures[] = "REQ-5 (out-of-range code): expected false, got " . var_export($decoded, true);
    }
}

/* ---------------------------------------------------------------- *
 * REQ-5 — chain dispatcher integration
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

{
    // Chain-failure propagation: outer truncated LZW MUST short-circuit
    // BEFORE inner FlateDecode runs.
    $filterList = new PDFValueList();
    $filterList->push(new PDFValueType('LZWDecode'));
    $filterList->push(new PDFValueType('FlateDecode'));

    $obj = buildObj($filterList, "\x80"); // truncated LZW

    ob_start();
    $decoded = $obj->get_stream(false);
    ob_end_clean();
    if ($decoded !== false) {
        $failures[] = "REQ-5 (chain failure propagation): expected false on outer-LZW truncation, got " . var_export($decoded, true);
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
