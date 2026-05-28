<?php
/**
 * PoC verify script for the `work/text-replacement` integration branch.
 *
 * Exercises the full pipeline end-to-end on the synthesised fixture:
 *
 *   poc-fixture.pdf  →  PDFDoc::from_string
 *                    →  replace_text_in_document(['Jan Jansen' => '[PERSON: 7]',
 *                                                  'NotInDoc' => '[X]'])
 *                    →  to_pdf_file_s(true)
 *                    →  PDFDoc::from_string  (reload)
 *                    →  exhaustive object-stream sweep
 *                    →  assert: no residual "Jan Jansen", presence of
 *                              "[PERSON: 7]", `unmatched_needles == ['NotInDoc']`,
 *                              `replacements_per_needle['NotInDoc'] == 0`
 *
 * The Phase-2 sweep is intentionally MORE PARANOID than the feature
 * under test: it walks every object in the reloaded document and
 * opportunistically gzuncompresses any binary-looking stream, then
 * counts byte occurrences of both needle and placeholder. This is the
 * test-of-tests safeguard — it does NOT replicate the production
 * method's filter / BT skip heuristic, because a regression that
 * tightens those skips would otherwise pass vacuously.
 *
 * Locks the consumer-side OpenRegister `pdf-anonymisation` design D5
 * (validation gate): output MUST NOT contain the needle in ANY
 * decoded content stream after the round-trip.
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
$unmatchedNeedle = 'NotInDoc';
$unmatchedReplacement = '[X]';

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

// Pass both a matching needle and an intentionally-unmatched one so
// the diagnostic surface's `unmatched_needles` accumulator is
// exercised — without this a regression that always zeroes the
// unmatched list would pass.
$stats = $doc->replace_text_in_document([
    $needle => $replacement,
    $unmatchedNeedle => $unmatchedReplacement,
]);

echo "Phase 1 — replace_text_in_document() returned:\n";
echo "  streams_scanned:           {$stats['streams_scanned']}\n";
echo "  content_streams_scanned:   {$stats['content_streams_scanned']}\n";
echo "  streams_modified:          {$stats['streams_modified']}\n";
echo "  replacements_per_needle:   " . json_encode($stats['replacements_per_needle']) . "\n";
echo "  unmatched_needles:         " . json_encode($stats['unmatched_needles']) . "\n";
// Emit the TJ-arrays counter so downstream verification gates can
// assert "Tj-only fixture leaves tj_arrays_modified == 0" without
// reaching into the doc surface twice.
echo "  tj_arrays_modified:        " . ($stats['tj_arrays_modified'] ?? 0) . "\n\n";

// Per the method's docblock, `rebuild = true` is the supported
// serialisation path after `replace_text_in_document` populates
// `_pdf_objects`. The incremental path produces a broken PDF.
$serialised = $doc->to_pdf_file_s(true);
if ($serialised === false) {
    fwrite(STDERR, "FATAL: to_pdf_file_s returned false.\n");
    exit(1);
}
file_put_contents($outputPath, $serialised);
echo "Wrote " . strlen($serialised) . " bytes to $outputPath\n\n";

// ----- Phase 2: reload + EXHAUSTIVE object-stream sweep -----
//
// Walks every object's raw stream (gzuncompressing opportunistically)
// and counts needle / placeholder occurrences. Does NOT replicate the
// production method's filter / BT-token skip heuristics — a feature
// regression that incorrectly skips a stream class would otherwise
// pass vacuously here. The sweep is permissive: any object whose raw
// stream is gzuncompressable contributes; non-decompressable streams
// are scanned for the needle as raw bytes as a defence in depth.
$reloaded = PDFDoc::from_string($serialised);
if ($reloaded === false) {
    fwrite(STDERR, "FATAL: PDFDoc::from_string failed on the output PDF (round-trip broke).\n");
    exit(1);
}

$residualHits    = 0;
$placeholderHits = 0;
$streamsScanned  = 0;
foreach ($reloaded->get_object_iterator() as $oid => $obj) {
    $raw = $obj->get_stream(true);
    if (!is_string($raw) || $raw === '') {
        continue;
    }
    $streamsScanned++;

    // Try gzuncompress (suppress warning on non-compressed streams).
    $candidate = @gzuncompress($raw);
    if ($candidate === false) {
        $candidate = $raw;
    }

    $residualHits    += substr_count($candidate, $needle);
    $placeholderHits += substr_count($candidate, $replacement);
}

echo "Phase 2 — exhaustive re-extract sweep over reloaded output:\n";
echo "  streams_scanned:   $streamsScanned (all object streams, not just /FlateDecode + BT)\n";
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
if (($stats['replacements_per_needle'][$unmatchedNeedle] ?? null) !== 0) {
    $failures[] = "expected replacements_per_needle['$unmatchedNeedle'] == 0, got "
        . var_export($stats['replacements_per_needle'][$unmatchedNeedle] ?? 'missing', true);
}
if (!in_array($unmatchedNeedle, $stats['unmatched_needles'], true)) {
    $failures[] = "expected '$unmatchedNeedle' in unmatched_needles, got "
        . json_encode($stats['unmatched_needles']);
}
if (in_array($needle, $stats['unmatched_needles'], true)) {
    $failures[] = "did NOT expect '$needle' in unmatched_needles";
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
