<?php
/**
 * PoC verify script for the `work/text-replacement` integration branch.
 *
 * Exercises the full pipeline end-to-end on the synthesised fixture:
 *
 *   poc-fixture.pdf  →  PDFDoc::from_string
 *                    →  replaceTextInDocument(['Jan Jansen' => '[PERSON: 7]'])
 *                    →  to_pdf_file_s(true)
 *                    →  PDFDoc::from_string  (reload)
 *                    →  decode each content stream
 *                    →  assert: no residual "Jan Jansen", presence of "[PERSON: 7]"
 *
 * The output PDF is written to `examples/poc-output.pdf` so a human can
 * also open it in a reader and confirm the placeholder renders. Exit
 * code is 0 on success, 1 on any assertion failure (so this script is
 * usable as a CI gate later).
 *
 * Locks the consumer-side OpenRegister `pdf-anonymisation` design D5
 * (validation gate): output MUST NOT contain the needle in ANY decoded
 * content stream after the round-trip.
 *
 * Usage:
 *   php examples/poc-replace-text.php
 *
 * SPDX-License-Identifier: LGPL-3.0-or-later
 */

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use ddn\sapp\PDFDoc;

$inputPath  = __DIR__ . '/poc-fixture.pdf';
$outputPath = __DIR__ . '/poc-output.pdf';
$needle     = 'Jan Jansen';
$replacement = '[PERSON: 7]';

if (file_exists($inputPath) === false) {
    fwrite(STDERR, "FATAL: fixture not found at $inputPath — run examples/poc-make-fixture.php first.\n");
    exit(1);
}

echo "PoC: text-replacement pipeline verification\n";
echo "  fixture:    $inputPath\n";
echo "  output:     $outputPath\n";
echo "  needle:     '$needle'\n";
echo "  placeholder:'$replacement'\n\n";

// ----- Phase 1: decode → replace → re-encode -----
$inputBytes = file_get_contents($inputPath);
$doc        = PDFDoc::from_string($inputBytes);
if ($doc === false) {
    fwrite(STDERR, "FATAL: PDFDoc::from_string failed on the fixture.\n");
    exit(1);
}

$stats = $doc->replaceTextInDocument([$needle => $replacement]);

echo "Phase 1 — replaceTextInDocument() returned:\n";
echo "  streams_scanned:         {$stats['streams_scanned']}\n";
echo "  streams_modified:        {$stats['streams_modified']}\n";
echo "  replacements_per_needle: " . json_encode($stats['replacements_per_needle']) . "\n";
echo "  unmatched_needles:       " . json_encode($stats['unmatched_needles']) . "\n\n";

$serialised = $doc->to_pdf_file_s(true);
if ($serialised === false) {
    fwrite(STDERR, "FATAL: to_pdf_file_s returned false.\n");
    exit(1);
}
file_put_contents($outputPath, $serialised);
echo "Wrote " . strlen($serialised) . " bytes to $outputPath\n\n";

// ----- Phase 2: reload + content-stream sweep -----
$reloaded = PDFDoc::from_string($serialised);
if ($reloaded === false) {
    fwrite(STDERR, "FATAL: PDFDoc::from_string failed on the output PDF (round-trip broke).\n");
    exit(1);
}

$residualHits    = 0;
$placeholderHits = 0;
$streamsScanned  = 0;
foreach ($reloaded->get_object_iterator() as $oid => $obj) {
    $value = $obj->get_value();
    if (isset($value['Filter']) === false) {
        continue;
    }
    if ((string) $value['Filter'] !== '/FlateDecode') {
        continue;
    }

    $decoded = $obj->get_stream(false);
    if ($decoded === false) {
        continue;
    }
    if (strpos($decoded, 'BT') === false) {
        continue;
    }

    $streamsScanned++;
    $residualHits    += substr_count($decoded, $needle);
    $placeholderHits += substr_count($decoded, $replacement);
}

echo "Phase 2 — re-extract sweep over reloaded output:\n";
echo "  streams_scanned:   $streamsScanned\n";
echo "  residual_needles:  $residualHits  ('$needle')\n";
echo "  placeholder_hits:  $placeholderHits  ('$replacement')\n\n";

// ----- Phase 3: assertions -----
$failures = [];
if ($stats['streams_modified'] < 1) {
    $failures[] = 'expected at least 1 stream_modified, got ' . $stats['streams_modified'];
}
if (($stats['replacements_per_needle'][$needle] ?? 0) !== 1) {
    $failures[] = "expected replacements_per_needle['$needle'] == 1, got "
        . ($stats['replacements_per_needle'][$needle] ?? 'missing');
}
if (count($stats['unmatched_needles']) !== 0) {
    $failures[] = 'expected no unmatched_needles, got ' . json_encode($stats['unmatched_needles']);
}
if ($residualHits !== 0) {
    $failures[] = "expected 0 residual '$needle' after round-trip, got $residualHits";
}
if ($placeholderHits < 1) {
    $failures[] = "expected at least 1 '$replacement' after round-trip, got $placeholderHits";
}

if (count($failures) === 0) {
    echo "RESULT: VERIFIED — text-replacement pipeline produces a clean redacted output.\n";
    exit(0);
}

echo "RESULT: FAIL — " . count($failures) . " assertion(s) violated:\n";
foreach ($failures as $msg) {
    echo "  - $msg\n";
}
exit(1);