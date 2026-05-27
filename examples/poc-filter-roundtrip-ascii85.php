<?php
/**
 * ASCII85Decode round-trip verification gate.
 *
 * Anchors the OpenSpec contract for `feat-ascii85-decode`:
 *
 *   REQ-1 — ASCII85Decode SHALL decode per PDF 1.7 §7.4.3
 *   REQ-2 — ASCII85Encode SHALL produce round-trip-compatible output
 *   REQ-3 — Round-trip MUST be lossless
 *   REQ-4 — Illegal characters SHALL fail safely
 *   REQ-5 — Chain dispatcher MUST recognise /ASCII85Decode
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
    // `z` shortcut: decodes to 4 zero bytes.
    $decoded = invokeProtectedStatic('ASCII85Decode', ['z~>', null]);
    if ($decoded !== "\x00\x00\x00\x00") {
        $failures[] = "REQ-1 (z shortcut): expected 4 zero bytes, got " . bin2hex((string) $decoded);
    }

    // Standard 5-char group → 4 bytes. The base-85 encoding of bytes
    // 0x48 0x65 0x6c 0x6c → "87cURD" exactly (verified manually).
    // Decode "87cURD~>" → "Hell" (4 bytes).
    $decoded = invokeProtectedStatic('ASCII85Decode', ['87cURD~>', null]);
    if ($decoded !== 'Hell') {
        $failures[] = "REQ-1 (standard group): expected 'Hell', got '" . bin2hex((string) $decoded) . "'";
    }

    // Adobe-tolerant: leading `<~` stripped.
    $decoded = invokeProtectedStatic('ASCII85Decode', ['<~87cURD~>', null]);
    if ($decoded !== 'Hell') {
        $failures[] = "REQ-1 (Adobe leading <~): expected 'Hell', got " . bin2hex((string) $decoded);
    }

    // Whitespace anywhere ignored.
    $decoded = invokeProtectedStatic('ASCII85Decode', ["87cU\n RD~>", null]);
    if ($decoded !== 'Hell') {
        $failures[] = "REQ-1 (whitespace): expected 'Hell', got " . bin2hex((string) $decoded);
    }
}

/* ---------------------------------------------------------------- *
 * REQ-2 — encode scenarios + round-trip
 * ---------------------------------------------------------------- */
{
    // Aligned 4-zero-byte group → `z` shortcut.
    $encoded = invokeProtectedStatic('ASCII85Encode', ["\x00\x00\x00\x00", null]);
    if ($encoded !== 'z~>') {
        $failures[] = "REQ-2 (z shortcut on encode): expected 'z~>', got '$encoded'";
    }

    // Empty input → just EOD.
    $encoded = invokeProtectedStatic('ASCII85Encode', ['', null]);
    if ($encoded !== '~>') {
        $failures[] = "REQ-2 (empty): expected '~>', got '$encoded'";
    }

    // 4-byte aligned non-zero input.
    $encoded = invokeProtectedStatic('ASCII85Encode', ['Hell', null]);
    if (substr($encoded, -2) !== '~>') {
        $failures[] = "REQ-2 (4-byte encode): missing EOD marker, got '$encoded'";
    }
    // Round-trip: encode → decode → original.
    $decoded = invokeProtectedStatic('ASCII85Decode', [$encoded, null]);
    if ($decoded !== 'Hell') {
        $failures[] = "REQ-2 (4-byte round-trip): expected 'Hell', got " . bin2hex((string) $decoded);
    }
}

/* ---------------------------------------------------------------- *
 * REQ-3 — lossless round-trip on 1024-byte random binary
 * ---------------------------------------------------------------- */
{
    $original = random_bytes(1024);
    $encoded = invokeProtectedStatic('ASCII85Encode', [$original, null]);
    $decoded = invokeProtectedStatic('ASCII85Decode', [$encoded, null]);
    if ($decoded !== $original) {
        $failures[] = "REQ-3 (binary round-trip 1024B): mismatch; got " . strlen((string) $decoded) . " bytes back";
    }

    // Also test the partial-group case explicitly: lengths 1, 2, 3 bytes.
    foreach ([1, 2, 3, 5, 6, 7, 9] as $n) {
        $payload = random_bytes($n);
        $enc = invokeProtectedStatic('ASCII85Encode', [$payload, null]);
        $dec = invokeProtectedStatic('ASCII85Decode', [$enc, null]);
        if ($dec !== $payload) {
            $failures[] = "REQ-3 (partial-group n=$n): round-trip mismatch";
        }
    }

    // Zero-padded round-trip (exercises `z` shortcut both directions).
    $payload = "BEFORE\x00\x00\x00\x00AFTER";
    $enc = invokeProtectedStatic('ASCII85Encode', [$payload, null]);
    $dec = invokeProtectedStatic('ASCII85Decode', [$enc, null]);
    if ($dec !== $payload) {
        $failures[] = "REQ-3 (mixed with z-shortcut): round-trip mismatch";
    }
}

/* ---------------------------------------------------------------- *
 * REQ-4 — illegal character fail-safe
 * ---------------------------------------------------------------- */
{
    // `{` is codepoint 123, outside the !..u range (33..117).
    $original = '87c{RD~>';
    ob_start();
    $decoded = invokeProtectedStatic('ASCII85Decode', [$original, null]);
    ob_end_clean();
    if ($decoded !== $original) {
        $failures[] = "REQ-4 (illegal char): expected raw passthrough, got " . bin2hex((string) $decoded);
    }
}

/* ---------------------------------------------------------------- *
 * REQ-5 — chain dispatcher integration
 * ---------------------------------------------------------------- */
{
    // Single-filter chain.
    $filterList = new PDFValueList();
    $filterList->push(new PDFValueType('ASCII85Decode'));

    $obj = buildObj($filterList);
    $plaintext = 'plain-text payload — ASCII85 only';
    $obj->set_stream($plaintext, false);

    $encoded = $obj->get_stream(true);
    if (substr($encoded, -2) !== '~>') {
        $failures[] = "REQ-5 (chain ASCII85 set_stream): missing trailing '~>' EOD";
    }

    $decoded = $obj->get_stream(false);
    if ($decoded !== $plaintext) {
        $failures[] = "REQ-5 (chain ASCII85 round-trip): mismatch";
    }
}

{
    // Two-filter chain: [/ASCII85Decode /FlateDecode] — outer ASCII85,
    // inner Flate. Encode order is REVERSE (Flate first innermost).
    $filterList = new PDFValueList();
    $filterList->push(new PDFValueType('ASCII85Decode'));
    $filterList->push(new PDFValueType('FlateDecode'));

    $obj = buildObj($filterList);
    $plaintext = "BT (Chained ASCII85 outer + Flate inner) Tj ET";
    $obj->set_stream($plaintext, false);

    $decoded = $obj->get_stream(false);
    if ($decoded !== $plaintext) {
        $failures[] = "REQ-5 (chain ASCII85+Flate round-trip): mismatch";
    }
}

/* ---------------------------------------------------------------- *
 * Report
 * ---------------------------------------------------------------- */
echo "PoC ASCII85Decode — round-trip verification\n";
echo "  spec: openspec/changes/feat-ascii85-decode/specs/ascii85-decode-filter/spec.md\n\n";

if (count($failures) === 0) {
    echo "RESULT: VERIFIED — all 5 REQs covered, no assertion failures.\n";
    exit(0);
}

echo "RESULT: FAIL — " . count($failures) . " assertion(s) violated:\n";
foreach ($failures as $msg) {
    echo "  - $msg\n";
}
exit(1);
