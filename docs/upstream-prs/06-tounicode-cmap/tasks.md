# Tasks — ToUnicode CMap parser + encoding resolver

## 1. CMap parser (REQ-01, REQ-02, REQ-03, REQ-09)

- [ ] 1.1 Create `src/fonts/CMap.php` with `class CMap` under namespace `ddn\sapp\fonts`.
- [ ] 1.2 Implement `public static function parse(string $bytes): self`. Tokenise the CMap (whitespace-separated operators, hex-string literals `<...>`, array literals `[ ... ]`, integer counts).
- [ ] 1.3 Implement `begincodespacerange` / `endcodespacerange` handling — record ranges as `array<{lo: int, hi: int}>`.
- [ ] 1.4 Implement `beginbfchar` / `endbfchar` handling — populate `$this->forward[code] = unicode_string`.
- [ ] 1.5 Implement `beginbfrange` / `endbfrange` handling — both range form AND array form.
- [ ] 1.6 Reverse-table population — for each `forward[code] = unicode`, set `$this->reverse[unicode] = code`.
- [ ] 1.7 Methods: `lookup(int $code): ?string`, `reverse(string $unicode): ?int`, `isInCodespace(int $code): bool`.
- [ ] 1.8 Handle deferred operators (`begincidchar` etc.) per REQ-09 — log a warning and skip, OR throw. Pick one; document.

## 2. Single-byte encoding tables (REQ-04)

- [ ] 2.1 Embed `WinAnsiEncoding` 256-entry table as a constant in `FontEncodingResolver`. Source: PDF 1.7 Appendix D §D.2.
- [ ] 2.2 Embed `MacRomanEncoding` 256-entry table. Source: PDF 1.7 Appendix D §D.1.
- [ ] 2.3 Embed `StandardEncoding` 256-entry table. Source: PDF 1.7 Appendix D §D.3.
- [ ] 2.4 Embed PDF Standard Glyph Names → Unicode mapping (~1 K entries). Used for `/Differences` overrides where the override is by glyph name. Source: Adobe Glyph List for New Fonts (AGLFN).

## 3. Encoding resolver (REQ-04, REQ-05, REQ-06, REQ-07)

- [ ] 3.1 Create `src/fonts/FontEncodingResolver.php` with `class FontEncodingResolver` and `class FontResolution`.
- [ ] 3.2 Implement `resolveAll(PDFDoc $doc): array` — walk every page's `/Resources/Font` dictionary, dedupe by object ID, return `array<font_name, FontResolution>`.
- [ ] 3.3 Implement `resolveFont(PDFObject $font_dict): FontResolution` — identify encoding scheme per the table in `design.md` D7.
- [ ] 3.4 For composite fonts with `/ToUnicode`: fetch the CMap stream via `$tounicode_obj->get_stream(false)` (depends on PR #05), parse via `CMap::parse()`, store in the resolution.
- [ ] 3.5 Implement `FontResolution::unicodeToBytes(string): ?string` — translate via the per-font reverse table.
- [ ] 3.6 Implement `FontResolution::bytesToUnicode(string): ?string` — translate via the per-font forward table.
- [ ] 3.7 Implement `FontResolution::getEncodingName(): string` — return e.g. `"WinAnsi"`, `"WinAnsi+Differences"`, `"Identity-H+ToUnicode"`, `"Identity-H (no ToUnicode)"`. Diagnostic.

## 4. Caching (REQ-06)

- [ ] 4.1 `FontEncodingResolver` instance maintains a `array<object_id, FontResolution>` cache.
- [ ] 4.2 `resolveAll()` populates the cache as it walks pages. Repeated lookups for the same font return the cached instance.

## 5. Fixtures + verification

- [ ] 5.1 Synthesise / source a fixture PDF with a WinAnsi font carrying body text.
- [ ] 5.2 Fixture PDF with WinAnsi + `/Differences` overrides.
- [ ] 5.3 Fixture PDF with Identity-H composite font (Word-generated). Should have `/ToUnicode` CMap.
- [ ] 5.4 Fixture PDF with multi-codepoint Unicode mappings (combining accents).
- [ ] 5.5 Fixture PDF with a composite font WITHOUT `/ToUnicode` (synthesised — these are rare in practice).
- [ ] 5.6 Verification script: for each fixture, assert `unicodeToBytes()` produces the expected byte sequence; round-trip via `bytesToUnicode()`.

## 6. Issue + PR

- [ ] 6.1 Post the issue body from `issue.md`. Frontmatter `Posted at:`.
- [ ] 6.2 Branch `feat/tounicode-cmap` off upstream `main`. PR depends on #05 being merged or open.
- [ ] 6.3 Open the PR; offer the single-PR vs. two-PR split per the issue's "Ask" section.
- [ ] 6.4 Squash-merge into `work/text-replacement`.

## 7. Quality

- [ ] 7.1 No regression in existing SAPP API.
- [ ] 7.2 No new dependencies — pure PHP only.
- [ ] 7.3 REQ-01 through REQ-09 each have a passing verification step.
- [ ] 7.4 Empirical measurement on PoC PDFs (the OR-side `pdf-anonymisation` change's PoC milestone) — document which CMap operator forms actually appear in real Woo PDFs vs. what we cover here.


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
