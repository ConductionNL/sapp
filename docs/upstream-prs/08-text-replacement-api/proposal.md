# Proposal — `replaceTextInDocument()` flagship API

## Why

Closes the text-replacement series. Where PRs #01–#07 added foundation primitives (filter decoders, filter chaining, font-encoding resolver, TJ-flattening helper), this PR adds the user-facing API that composes them into a single high-level operation: "replace these Unicode strings throughout this PDF's content streams."

The downstream consumer is GDPR anonymisation in `ConductionNL/openregister`'s `pdf-anonymisation` change — operator-supplied entities (names, BSNs, organisation references) get replaced with identifiable placeholders so the resulting PDF can be published under the Dutch Wet Open Overheid (Woo) framework without leaking PII.

This is the **flagship PR** in the series. It's posted LAST so:
- The foundation pieces (#01–#07) have already shipped or are in flight — maintainer trust is established.
- Working downstream code (the OR-side `pdf-anonymisation` PoC) demonstrates the API's value end-to-end.
- The API surface can be reviewed against a real consumer rather than against speculation.

## What Changes

- **NEW method** `PDFDoc::replaceTextInDocument(array $substitutions, array $options = []): array`. Public, on `ddn\sapp\PDFDoc`.
  - `$substitutions`: `array<string $needle, string $replacement>` — operator-supplied Unicode-string mappings.
  - `$options`: see `design.md` D2 for the options dictionary.
  - Returns `array` with diagnostic info: replacement counts, per-font counts, unmatched substitutions, bytes changed.
- **NEW helper** `ddn\sapp\fonts\BaseFontFallback::register(PDFDoc $doc, string $base_font_name): string` — registers one of the 14 PDF standard fonts (default Helvetica) as a fallback font resource in every page's `/Resources/Font` dictionary. Used by the API for placeholder rendering. Returns the resource name (e.g. `/F-Replacement`).
- **NEW exception** `ddn\sapp\Exceptions\TextReplacementException` — thrown on unrecoverable conditions (encrypted PDF, unsupported font scheme without `/ToUnicode`, etc.).
- **NO change** to the existing public API surface — `replaceTextInDocument` is additive.

## Composition

```
$doc->replaceTextInDocument($substitutions, $options)
   │
   ├─► For each page's content streams:
   │     │
   │     ├─► get_stream(false)            ← uses PR #01–#04 decoders + PR #05 chaining
   │     ├─► TextContentStreamFlattener   ← PR #07
   │     │
   │     ├─► FontEncodingResolver         ← PR #06
   │     │     For each font, build unicodeToBytes() callable.
   │     │
   │     ├─► For each Tj in the flattened stream:
   │     │     - Find longest-matching substitution per current font's byte sequences
   │     │     - On match: emit /F-Replacement <size> Tf (placeholder) Tj /<original> <size> Tf
   │     │     - On no match: emit unchanged
   │     │
   │     ├─► Post-pass: collapse adjacent-duplicate placeholders (if option enabled)
   │     ├─► Re-encode stream (set_stream)  ← inverse of get_stream pipeline
   │     └─► Write back to PDFObject
   │
   ├─► Register `/F-Replacement` (Helvetica) in every page's /Resources/Font (once per doc)
   ├─► Rebuild xref (to_pdf_file_s(true))
   └─► Return diagnostics
```

Every primitive in the composition is a separately-merged PR in the series. The flagship PR's role is the orchestration + the options surface + the diagnostics shape.

## Impact

- **Spec target:** none directly — the API is a SAPP-specific addition. Indirectly references PDF 1.7 §7.3 (operators), §9.4 (text objects), §9.6 (fonts).
- **Unlocks:** the GDPR anonymisation use case at OpenRegister, and any other consumer needing text replacement in PHP-based PDF tooling.
- **Out of scope:**
  - Image-only filters (`/DCTDecode` etc.) — content streams using only these have no text to replace; the API skips them silently.
  - Form XObjects — the API only walks page content streams; nested Form XObjects are not recursed into for v1.
  - Annotation text contents — separate concern; documented as out-of-scope.
  - Bookmark / outline entries — same.
  - Per-character font-size matching — the placeholder uses the dominant font size at the match position.
  - Encrypted PDFs — throws `TextReplacementException` with a clear message.


---

## Implementation note (shipped 2026-05-27 on `feat/text-replacement-api`)

Final PR in the 8-PR text-replacement series. Adds:

### Helvetica fallback (D2 / D5)

When the active font's forward map can't encode every character of a placeholder, the splicer now:
1. Tries `FontEncoding::forName('/WinAnsiEncoding')->unicodeToByte($ch)` for each placeholder character (via private `encodeViaFallback`).
2. If WinAnsi can encode the full placeholder, calls `injectFallbackFontResource($pageOid)` which:
   - Creates a `/Helvetica` Type1 font object via `create_object` (cached in `$this->fallbackFontOid`; one per document).
   - Adds a `/F-fb-anonym` entry (or `/F-fb-anonym-2`, etc. on collision) to the page's `/Resources/Font` dictionary.
   - Promotes inherited `/Resources` to the page level when the page doesn't have its own (D3).
   - Re-registers the modified page object via `$this->_pdf_objects[$pageOid] = $pageObj` (same write-back fix as the PoC).
3. Splices the placeholder wrapped in `q ... Q` so the original font is restored after the placeholder.

For `Tj` splices: emits the original `(remaining bytes) Tj` followed by ` q /F-fb-anonym 12 Tf (placeholder) Tj Q`.

For `TJ` splices: replaces the placeholder fragment with `q /F-fb-anonym 12 Tf (placeholder) Tj Q` inside the four splice shapes from PR #07.

Idempotency: `$this->fallbackFontInjected[$pageOid]` tracks the chosen resource name; subsequent matches on the same page reuse it without re-injecting.

### Parameter validation (D6)

`replaceTextInDocument` now rejects (with `p_error`-free silent skip + diagnostic):
- Empty-string needles (would match everywhere).
- Placeholders containing control characters (0x00–0x1F).
- Placeholders containing `(`, `)`, or `\` (PDF-string-escape-significant; full escape handling deferred to a follow-up).

Rejected entries land in `rejected_substitutions: array<needle, reason>`. Other substitutions in the same call proceed normally.

### Stable diagnostic surface

Returns exactly 9 keys, always present:

| Key | Type | Semantics |
|---|---|---|
| `streams_scanned` | int | Total content streams visited |
| `streams_modified` | int | Streams with ≥ 1 spliced match |
| `replacements_per_needle` | `array<string, int>` | Per-needle match count |
| `unmatched_needles` | `string[]` | Needles with zero matches |
| `tj_arrays_modified` | int | TJ operators that had a match-driven splice |
| `subset_font_fallbacks_used` | int | Placeholder emissions via the fallback font |
| `font_encoding_misses` | `array<oid, array<needle, baseFont>>` | Active font + fallback both couldn't encode |
| `cid_split_mismatch` | `array<oid, array<needle, byteOffset>>` | Match crosses CID interior |
| `rejected_substitutions` | `array<needle, reason>` | Parameter-validation rejections |

### Verification

`examples/poc-text-replacement-api.php` (new) covers all 5 REQs: parameter validation (4 rejections + 1 legitimate accept), stable diagnostic surface (9 keys, zero defaults), idempotency (1 + 0 replacements across two calls; second call's `streams_modified == 0`), regression on the existing PoC, fallback-counter zero on WinAnsi.

All 8 prior gates remain green. The 8-PR text-replacement series is now complete and production-ready for OpenRegister consumption via the composer VCS repository pointing at `work/text-replacement`.

Implementation footprint: ~250 LOC in PDFDoc (input validation + fallback injection + fallback-aware splicing in both `replaceInContentStream` and `processTjArray` + `streamToPage` index in `buildFontContext`). PHP 7.4 compat preserved. No new composer dependencies.
