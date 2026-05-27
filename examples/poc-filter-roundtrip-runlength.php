<?php
/**
 * RunLengthDecode round-trip verification gate.
 *
 * Anchors the OpenSpec contract for `feat-runlength-decode`:
 *
 *   REQ-1 — RunLengthDecode SHALL decode per PDF 1.7 §7.4.5
 *   REQ-2 — RunLengthEncode SHALL produce a valid round-trip-compatible stream
 *   REQ-3 — Round-trip MUST be lossless
 *   REQ-4 — Truncated input SHALL fail safely
 *   REQ-5 — Chain dispatcher MUST recognise /RunLengthDecode on decode + encode
 *
 * Exit code 0 on success; 1 on any assertion failure.
 *
 * SPDX-License-Identifier: LGPL-3.0-or-later
 */

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use ddn\sapp\PDFObject;
use ddn\sapp\pdfvalue\PDFValueObject;
use ddn\sapp\pdfvalue\PDFValueList;
use ddn\sapp\pdfvalue\PDFValueType;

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
 * REQ-1 — decode scenarios
 * ---------------------------------------------------------------- */
{
    // Literal run: \x04 = "copy 5 literals" + "Hello" + \x80 EOD
    $encoded = "\x04Hello\x80";
    $decoded = invokeProtectedStatic('RunLengthDecode', [$encoded, null]);
    if ($decoded !== 'Hello') {
        $failures[] = "REQ-1 (literal run): expected 'Hello', got " . bin2hex((string) $decoded);
    }

    // Repeat run: \xFA = "repeat next byte (257-250) = 7 times" + "X" + \x80 EOD
    $encoded = "\xFAX\x80";
    $decoded = invokeProtectedStatic('RunLengthDecode', [$encoded, null]);
    if ($decoded !== 'XXXXXXX') {
        $failures[] = "REQ-1 (repeat run): expected 'XXXXXXX', got " . bin2hex((string) $decoded);
    }

    // Mixed: \x02ABC (3 literals) + \xFEY (3 Y's) + EOD
    $encoded = "\x02ABC\xFEY\x80";
    $decoded = invokeProtectedStatic('RunLengthDecode', [$encoded, null]);
    if ($decoded !== 'ABCYYY') {
        $failures[] = "REQ-1 (mixed): expected 'ABCYYY', got " . bin2hex((string) $decoded);
    }

    // EOD halts decoding; trailing garbage ignored
    $encoded = "\x02ABC\x80garbage";
    $decoded = invokeProtectedStatic('RunLengthDecode', [$encoded, null]);
    if ($decoded !== 'ABC') {
        $failures[] = "REQ-1 (EOD halts): expected 'ABC', got " . bin2hex((string) $decoded);
    }
}

/* ---------------------------------------------------------------- *
 * REQ-2 — encode scenarios
 * ---------------------------------------------------------------- */
{
    // Literal-only input (no adjacent duplicates — "Hello" doesn't
    // qualify because of the "ll" run, so use a strictly-distinct
    // 5-byte string).
    $encoded = invokeProtectedStatic('RunLengthEncode', ['abcde', null]);
    // Expected: \x04abcde\x80 (5 literals, then EOD).
    if ($encoded !== "\x04abcde\x80") {
        $failures[] = "REQ-2 (literal): expected \\x04abcde\\x80, got " . bin2hex((string) $encoded);
    }

    // Repeat-only input.
    $encoded = invokeProtectedStatic('RunLengthEncode', ['XXXXXXX', null]);
    // Expected: \xFAX\x80 (repeat X 7 times, then EOD).
    if ($encoded !== "\xFAX\x80") {
        $failures[] = "REQ-2 (repeat): expected \\xFAX\\x80, got " . bin2hex((string) $encoded);
    }

    // Empty input → just EOD.
    $encoded = invokeProtectedStatic('RunLengthEncode', ['', null]);
    if ($encoded !== "\x80") {
        $failures[] = "REQ-2 (empty): expected single \\x80 byte, got " . bin2hex((string) $encoded);
    }
}

/* ---------------------------------------------------------------- *
 * REQ-3 — lossless round-trip on mixed-pattern 1024-byte input
 * ---------------------------------------------------------------- */
{
    // Pathological mix: 200 zero bytes, then 624 random bytes, then 200 \xFF bytes.
    $original = str_repeat("\x00", 200) . random_bytes(624) . str_repeat("\xFF", 200);
    if (strlen($original) !== 1024) {
        $failures[] = "REQ-3 setup: built input is not 1024 bytes (got " . strlen($original) . ")";
    }

    $encoded = invokeProtectedStatic('RunLengthEncode', [$original, null]);
    $decoded = invokeProtectedStatic('RunLengthDecode', [$encoded, null]);
    if ($decoded !== $original) {
        $failures[] = "REQ-3 (mixed round-trip): input did not survive encode→decode (got " . strlen((string) $decoded) . " bytes back)";
    }
}

/* ---------------------------------------------------------------- *
 * REQ-4 — truncation fail-safe
 * ---------------------------------------------------------------- */
{
    // Truncated literal: length byte says "copy 6 literals" but only 3 follow.
    $truncated = "\x05ABC";
    ob_start();
    $decoded = invokeProtectedStatic('RunLengthDecode', [$truncated, null]);
    ob_end_clean();
    if ($decoded !== $truncated) {
        $failures[] = "REQ-4 (truncated literal): expected raw input passthrough, got " . bin2hex((string) $decoded);
    }

    // Truncated repeat: length byte says "repeat 3 times" but no byte follows.
    $truncated = "\xFE";
    ob_start();
    $decoded = invokeProtectedStatic('RunLengthDecode', [$truncated, null]);
    ob_end_clean();
    if ($decoded !== $truncated) {
        $failures[] = "REQ-4 (truncated repeat): expected raw input passthrough, got " . bin2hex((string) $decoded);
    }

    // Missing EOD entirely.
    $missingEod = "\x02ABC";
    ob_start();
    $decoded = invokeProtectedStatic('RunLengthDecode', [$missingEod, null]);
    ob_end_clean();
    if ($decoded !== $missingEod) {
        $failures[] = "REQ-4 (missing EOD): expected raw input passthrough, got " . bin2hex((string) $decoded);
    }
}

/* ---------------------------------------------------------------- *
 * REQ-5 — chain dispatcher integration
 * ---------------------------------------------------------------- */
{
    // Single-filter chain.
    $filterList = new PDFValueList();
    $filterList->push(new PDFValueType('RunLengthDecode'));

    $obj = buildObj($filterList);
    $plaintext = 'plain-text payload — RunLength only';
    $obj->set_stream($plaintext, false);

    $encoded = $obj->get_stream(true);
    if (substr($encoded, -1) !== "\x80") {
        $failures[] = "REQ-5 (chain RunLength set_stream): encoded stream missing trailing 0x80 EOD";
    }

    $decoded = $obj->get_stream(false);
    if ($decoded !== $plaintext) {
        $failures[] = "REQ-5 (chain RunLength round-trip): expected plaintext, got " . bin2hex((string) $decoded);
    }
}

{
    // Two-filter chain: [/RunLengthDecode /FlateDecode]
    // Encode order is REVERSE: Flate first (innermost), then RunLength
    // (outermost). Decode order is FORWARD: RunLength first to strip
    // the RLE envelope, then Flate to decompress.
    $filterList = new PDFValueList();
    $filterList->push(new PDFValueType('RunLengthDecode'));
    $filterList->push(new PDFValueType('FlateDecode'));

    $obj = buildObj($filterList);
    $plaintext = "BT (Chained RunLength outer + Flate inner) Tj ET";
    $obj->set_stream($plaintext, false);

    $decoded = $obj->get_stream(false);
    if ($decoded !== $plaintext) {
        $failures[] = "REQ-5 (chain RunLength+Flate round-trip): expected plaintext, got " . bin2hex((string) $decoded);
    }
}

/* ---------------------------------------------------------------- *
 * Report
 * ---------------------------------------------------------------- */
echo "PoC RunLengthDecode — round-trip verification\n";
echo "  spec: openspec/changes/feat-runlength-decode/specs/runlength-decode-filter/spec.md\n\n";

if (count($failures) === 0) {
    echo "RESULT: VERIFIED — all 5 REQs covered, no assertion failures.\n";
    exit(0);
}

echo "RESULT: FAIL — " . count($failures) . " assertion(s) violated:\n";
foreach ($failures as $msg) {
    echo "  - $msg\n";
}
exit(1);
