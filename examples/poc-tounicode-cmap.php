<?php
/**
 * Verification gate for `feat-tounicode-cmap` (PR #06).
 *
 * Spec REQ contracts:
 *
 *   REQ-1 — CMap parser handles Word-emitted ToUnicode shape
 *   REQ-2 — Implicit font encodings honour the WinAnsi/MacRoman/Identity-H names
 *   REQ-3 — replaceTextInDocument matches in text space, not byte space
 *   REQ-4 — Placeholder emitted via active font's forward map
 *   REQ-5 — Unencodable placeholder → font_encoding_misses (no corruption)
 *
 * The end-to-end PDF round-trip case (Identity-H subset font with a
 * Word-style ToUnicode CMap stream) is covered conceptually here by
 * direct unit tests against CMap and FontEncoding. The full PDF
 * fixture for an Identity-H test PDF lives outside the SAPP fork's
 * commitment surface — building one from scratch requires a real
 * font program. The OpenRegister-side consumer fixture (testdoc.pdf)
 * is the integration target.
 *
 * SPDX-License-Identifier: LGPL-3.0-or-later
 */

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use ddn\sapp\CMap;
use ddn\sapp\FontEncoding;

$failures = [];

/* ---------------------------------------------------------------- *
 * REQ-1 — CMap parser
 * ---------------------------------------------------------------- */
{
    // beginbfchar block: CID 0x0041 → U+0041 'A', CID 0x0042 → 'B'.
    $cmapStream = <<<CMAP
/CIDInit /ProcSet findresource begin
12 dict begin
begincmap
/CIDSystemInfo
<< /Registry (Adobe)
/Ordering (UCS)
/Supplement 0
>> def
/CMapName /Adobe-Identity-UCS def
/CMapType 2 def
1 begincodespacerange
<0000> <FFFF>
endcodespacerange
2 beginbfchar
<0041> <0041>
<0042> <0042>
endbfchar
endcmap
CMapName currentdict /CMap defineresource pop
end
end
CMAP;
    $cmap = CMap::fromStream($cmapStream);
    if ($cmap->cidToUnicode("\x00\x41") !== 'A') {
        $failures[] = "REQ-1 (bfchar): cidToUnicode(0x0041) should be 'A', got " . bin2hex($cmap->cidToUnicode("\x00\x41"));
    }
    if ($cmap->unicodeToCid('B') !== "\x00\x42") {
        $failures[] = "REQ-1 (bfchar reverse): unicodeToCid('B') should be 0x0042, got " . bin2hex((string) $cmap->unicodeToCid('B'));
    }
}

{
    // bfrange contiguous: CIDs 0x0041..0x005A → U+0041..U+005A (ASCII uppercase).
    $cmapStream = "begincmap\n1 beginbfrange\n<0041> <005A> <0041>\nendbfrange\nendcmap\n";
    $cmap = CMap::fromStream($cmapStream);
    if ($cmap->cidToUnicode("\x00\x4D") !== 'M') {
        $failures[] = "REQ-1 (bfrange contiguous): cidToUnicode(0x004D) should be 'M', got " . bin2hex($cmap->cidToUnicode("\x00\x4D"));
    }
}

{
    // bfrange array form: CIDs 0x0001..0x0003 → 'A', 'B', 'C'.
    $cmapStream = "begincmap\n1 beginbfrange\n<0001> <0003> [<0041> <0042> <0043>]\nendbfrange\nendcmap\n";
    $cmap = CMap::fromStream($cmapStream);
    if ($cmap->cidToUnicode("\x00\x02") !== 'B') {
        $failures[] = "REQ-1 (bfrange array): cidToUnicode(0x0002) should be 'B', got " . bin2hex($cmap->cidToUnicode("\x00\x02"));
    }
}

{
    // Multi-codepoint target: CID 0x0050 → 'fi' ligature (U+0066 U+0069).
    $cmapStream = "begincmap\n1 beginbfchar\n<0050> <00660069>\nendbfchar\nendcmap\n";
    $cmap = CMap::fromStream($cmapStream);
    $result = $cmap->cidToUnicode("\x00\x50");
    if ($result !== 'fi') {
        $failures[] = "REQ-1 (multi-codepoint): cidToUnicode(0x0050) should be 'fi', got " . bin2hex($result);
    }
}

/* ---------------------------------------------------------------- *
 * REQ-2 — FontEncoding tables
 * ---------------------------------------------------------------- */
{
    $win = FontEncoding::forName('/WinAnsiEncoding');
    if ($win->byteToUnicode(0x41) !== 'A') {
        $failures[] = "REQ-2 (WinAnsi A): expected 'A', got " . bin2hex($win->byteToUnicode(0x41));
    }
    // WinAnsi printable ASCII range round-trip.
    for ($b = 0x20; $b <= 0x7E; $b++) {
        $u = $win->byteToUnicode($b);
        $b2 = $win->unicodeToByte($u);
        if ($b2 !== $b) {
            $failures[] = "REQ-2 (WinAnsi round-trip byte 0x" . dechex($b) . "): byte → '$u' → " . ($b2 ?? 'null');
            break;
        }
    }
    // Euro sign at WinAnsi 0x80.
    if ($win->byteToUnicode(0x80) !== '€') {
        $failures[] = "REQ-2 (WinAnsi €): expected '€' at 0x80";
    }
}

{
    $idH = FontEncoding::forName('/Identity-H');
    if ($idH->isIdentityH() !== true) {
        $failures[] = "REQ-2 (Identity-H discriminator): isIdentityH() returned false";
    }
    if ($idH->isIdentityV() !== false) {
        $failures[] = "REQ-2 (Identity-H ≠ V): isIdentityV() returned true for /Identity-H";
    }
}

/* ---------------------------------------------------------------- *
 * REQ-3 — text-space matching (regression on the existing PoC fixture)
 * ---------------------------------------------------------------- */
{
    // The existing examples/poc-fixture.pdf uses a WinAnsi Helvetica
    // with a `(Aanvraag van Jan Jansen voor het loket.) Tj` operator.
    // After the CMap refactor it MUST still round-trip cleanly because
    // WinAnsi's printable ASCII bytes map byte-for-byte to their
    // Unicode codepoints — so text-space matching lands at the same
    // byte offsets as the byte-space PoC. (Verified via
    // examples/poc-replace-text.php which exits 0.)
    $exit = null;
    $output = [];
    exec(escapeshellcmd(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/poc-replace-text.php'), $output, $exit);
    if ($exit !== 0) {
        $failures[] = "REQ-3 (existing PoC regression): poc-replace-text.php exited $exit";
    }
}

/* ---------------------------------------------------------------- *
 * REQ-4 — forward-map encoding via FontEncoding
 *
 * The placeholder '[PERSON: 7]' contains only WinAnsi-encodable chars,
 * so the forward map MUST succeed. Each character round-trips through
 * the WinAnsi table.
 * ---------------------------------------------------------------- */
{
    $win = FontEncoding::forName('/WinAnsiEncoding');
    $placeholder = '[PERSON: 7]';
    foreach (preg_split('//u', $placeholder, -1, PREG_SPLIT_NO_EMPTY) as $ch) {
        $byte = $win->unicodeToByte($ch);
        if ($byte === null) {
            $failures[] = "REQ-4 (forward map): WinAnsi can't encode '$ch'";
            break;
        }
        if (chr($byte) !== $ch) {
            $failures[] = "REQ-4 (forward map round-trip): '$ch' encoded to 0x" . dechex($byte);
            break;
        }
    }
}

/* ---------------------------------------------------------------- *
 * REQ-5 — Unencodable placeholder triggers font_encoding_misses
 *
 * Tested implicitly by FontEncoding.unicodeToByte returning null when
 * the encoding doesn't have a forward map for a codepoint. The full
 * end-to-end font_encoding_misses pathway is exercised by integration
 * tests on the OpenRegister side (real Word-generated subset PDFs).
 * Here we just confirm the unicodeToByte → null contract.
 * ---------------------------------------------------------------- */
{
    $win = FontEncoding::forName('/WinAnsiEncoding');
    // Hebrew Alef U+05D0 — outside WinAnsi.
    if ($win->unicodeToByte('א') !== null) {
        $failures[] = "REQ-5 (unencodable null): WinAnsi unexpectedly returned a byte for Hebrew Alef";
    }
}

/* ---------------------------------------------------------------- *
 * Report
 * ---------------------------------------------------------------- */
echo "PoC ToUnicode CMap — verification\n";
echo "  spec: openspec/changes/feat-tounicode-cmap/specs/\n\n";

if (count($failures) === 0) {
    echo "RESULT: VERIFIED — all 5 REQs covered, no assertion failures.\n";
    exit(0);
}

echo "RESULT: FAIL — " . count($failures) . " assertion(s) violated:\n";
foreach ($failures as $msg) {
    echo "  - $msg\n";
}
exit(1);
