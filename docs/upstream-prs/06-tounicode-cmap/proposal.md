# Proposal — ToUnicode CMap parser + per-font encoding resolver

## Why

Text replacement in a PDF content stream requires translating an operator-supplied search string (e.g. `"Jan Jansen"`) into the byte sequence that actually appears in a `Tj`/`TJ` operator for a specific font. That byte sequence depends on the font's **encoding**, and PDF defines several:

- Single-byte encodings (`WinAnsiEncoding`, `MacRomanEncoding`, `StandardEncoding`) — character codes 0x20–0x7F map to ASCII; the rest is locale-specific.
- `/Encoding << /BaseEncoding ... /Differences [...] >>` — single-byte encoding with per-character overrides.
- Composite fonts (`Identity-H`, `Identity-V`) — 2-byte glyph IDs that don't map to anything directly; the font's `/ToUnicode` CMap (a separate stream object) provides the glyph-ID → Unicode mapping.

For Word-generated PDFs in real-world Woo correspondence, the encoding distribution skews toward Identity-H (subset fonts). Without a ToUnicode CMap parser, the text-replacement code can only match the WinAnsi-Latin-1 corner — typically a small fraction of body text in modern PDFs.

This PR adds the `FontEncodingResolver` that text-replacement code (PR #08) needs to work on Identity-H fonts. It's the **single most-unlocking** PR in the series.

## What Changes

- **NEW class** `ddn\sapp\fonts\CMap` — parses a `/ToUnicode` CMap stream (FlateDecoded bytes) into:
  - forward table: 2-byte code → Unicode string
  - reverse table: Unicode codepoint → 2-byte code
  - codespace ranges (for validation of in-bounds codes)
- **NEW class** `ddn\sapp\fonts\FontEncodingResolver` — for each font dictionary in a PDF:
  - identifies the encoding scheme (WinAnsi / MacRoman / Standard / Differences / Identity-H/V)
  - builds two callables per font:
    - `unicodeToBytes(string $unicode_text): string` — substitution-map encoder; produces the byte sequence for a Unicode string in this font's encoding
    - `bytesToUnicode(string $bytes): string` — reverse direction, primarily for diagnostics
  - exposes a `resolveAll(PDFDoc $doc): array<string, FontResolution>` entry point
- **NEW namespace** `ddn\sapp\fonts\` — to keep encoding/font code separate from the existing `pdfvalue\` and `helpers\` namespaces. The two new classes live under `src/fonts/`.
- **NO change** to existing public API. The new types are additive.

## Impact

- **Spec target:** PDF 1.7 §9.6 (Type 1 / Type 3 / TrueType fonts) + §9.7 (Composite Fonts) + §9.10.3 (`ToUnicode` CMap).
- **Depends on PR #05** (filter chaining) — `/ToUnicode` CMaps are themselves FlateDecoded; without the chain dispatch the CMap stream is opaque.
- **Unlocks:** the flagship `replaceTextInDocument()` API (PR #08).
- **Scope of the parser:** covers `begincodespacerange`, `beginbfchar`, `beginbfrange` operators including the array-form for non-contiguous range mappings. Defers `begincidchar`, `begincidrange` (used by non-Identity composite fonts; rare) to a follow-up.
- **Out of scope:** font glyph metrics (we don't need to know what each glyph looks like — only which Unicode it maps to); font subsetting analysis (we don't need to know which glyphs are present — the substitution map either matches or doesn't); CFF/Type1C glyph access (we work at the encoding-table level, not the glyph-outline level).


---

## Implementation note (shipped 2026-05-27 on `feat/tounicode-cmap`)

Implementation landed on `feat/tounicode-cmap` stacked on `feat/lzw-decode` (#04). Canonical contract lives in `openspec/changes/feat-tounicode-cmap/`. The implementation introduces two new top-level classes (per D1) and refactors `PDFDoc::replaceTextInDocument` from byte-space to text-space matching.

### New classes

**`src/CMap.php`** (~240 LOC) — parser for ToUnicode CMap streams per Adobe Tech Note 5411. Public API:
- `CMap::fromStream(string $bytes): CMap` — factory; accepts the decoded /ToUnicode stream content
- `cidToUnicode(string $cidBytes): string` — reverse lookup (CID byte sequence → UTF-8 Unicode, NFC-normalised)
- `unicodeToCid(string $unicode): ?string` — forward lookup (UTF-8 Unicode → CID byte sequence)
- `cidWidth(): int` — 1 for simple fonts, 2 for Identity-H/V

Handles `beginbfchar`/`endbfchar` blocks, both `beginbfrange` shapes (contiguous + array), and multi-codepoint Unicode targets (ligatures / decomposed accents). Unsupported directives (`usecmap`, `begincidrange`, etc.) silently ignored; only the bf-block subset is acted on. Tolerant to PostScript comments.

**`src/FontEncoding.php`** (~170 LOC) — implicit-encoding tables for simple fonts. Public API:
- `FontEncoding::forName(string $name): FontEncoding` — factory for `/WinAnsiEncoding`, `/MacRomanEncoding`, `/StandardEncoding`, `/Identity-H`, `/Identity-V`
- `byteToUnicode(int $byte): string` — byte → UTF-8 char
- `unicodeToByte(string $unicode): ?int` — UTF-8 char → byte
- `isIdentityH()` / `isIdentityV()` — composite-font discriminators

WinAnsi covers the full ASCII range + the high-half table per PDF 1.7 Appendix D Table D.2 (Euro at 0x80, smart quotes, etc.). MacRoman covers the common Western European subset.

### PDFDoc refactor

`replaceTextInDocument` now:

1. Walks every `/Type /Page` object to build a per-page font context (`buildFontContext` / `collectPageFonts` / `buildFontInfo`).
2. Maps each page's `/Contents` reference(s) to its font resource set (`streamToFonts`).
3. For each content stream: walks operators with `findNextOperator` (Tj / Tf), parses Tj operands with `findTjOperand` (supports both `(literal)` and `<hex>` shapes), tracks active font via Tf.
4. Resolves operand bytes to text via `resolveOperandToUnicode` — through CMap when present, else FontEncoding, else Latin-1 fallback.
5. Matches each substitution's needle in text space.
6. On match: encodes placeholder via the active font's forward map (`encodeUnicodeViaFont`). When the font can't encode every character, records `font_encoding_misses[$oid][$needle] = $baseFont` and SKIPS the substitution (no corruption — PR #08 adds the Helvetica fallback that recovers from this).
7. Cross-CID-boundary matches → `cid_split_mismatch` diagnostic + skip.
8. Splices the modified operand back into the stream preserving the original shape (`(literal)` vs `<hex>`).

### Backwards compatibility

The existing PoC fixture (WinAnsi-encoded Helvetica with literal-string `Tj`) round-trips byte-for-byte identically because:
- WinAnsi's printable ASCII range maps each byte → identical codepoint
- Text-space matching at codepoint level produces the same byte offsets as the previous byte-space matching
- `escapePdfLiteral` / `unescapePdfLiteral` preserve the literal-string round-trip exactly

`examples/poc-replace-text.php` continues to exit 0 with `streams_modified=1, residual_needles=0, placeholder_hits=1` — verified.

### PHP gotcha caught during testing

`mb_convert_encoding(..., 'UTF-8', 'UTF-32BE')` returns the STRING `'0'` for codepoint 48. The `?:` ternary then substituted `''` because `'0'` is falsy in PHP. Fixed by using an explicit `=== false` check in both `FontEncoding::byteToUnicode` and `CMap::codepointToUnicode`. Worth surfacing in the eventual upstream PR's design notes.

### Verification

`examples/poc-tounicode-cmap.php` (new) — 5 REQs:
- REQ-1: CMap parses bfchar, bfrange contiguous, bfrange array, multi-codepoint target
- REQ-2: FontEncoding WinAnsi round-trip on printable ASCII range + Euro 0x80; Identity-H discriminator
- REQ-3: existing PoC verify gate (`poc-replace-text.php`) still exits 0
- REQ-4: WinAnsi forward map encodes the full `[PERSON: 7]` character set
- REQ-5: WinAnsi `unicodeToByte('א')` → null (Hebrew Alef is out of range)

All 6 prior gates (PoC + dispatcher + 4 filter round-trips) remain green.

Implementation footprint: 2 new files (~410 LOC) + ~570 LOC in PDFDoc (refactor + 8 new helper methods + tokeniser/splicer). PHP 7.4 compat preserved. No new composer dependencies.

### Out of scope (handled by subsequent PRs)

- TJ kerning-array operator (PR #07)
- Helvetica fallback when the active font can't encode placeholder characters (PR #08)
- Full end-to-end PDF fixture with a real Identity-H subset font — the consumer-side OpenRegister integration test is the natural place for that (real Word-generated documents)
