# Proposal — TJ kerning-array flattening helper

## Why

Word-generated PDFs encode kerned body text using the `TJ` operator with mixed-content arrays:

```
[(J) 5 (a) -3 (n) 10 ( ) (J) -2 (a) -3 (n) 5 (s) -1 (e) -5 (n)] TJ
```

The strings between parentheses are per-character glyph fragments; the integers are per-character kerning adjustments (in 1/1000 of font units; negative = move closer to the next character, positive = move farther apart).

Substitution-map matching has to operate on the **logical text** ("Jan Jansen") not on per-character fragments. Without flattening, search would have to scan across multiple TJ-array string elements — fragile and slow. With flattening, each TJ becomes a single Tj string and matching reduces to plain string search.

This helper is a self-contained utility that text-replacement code (PR #08) calls before running substitution-map matching.

## What Changes

- **NEW class** `ddn\sapp\helpers\TextContentStreamFlattener` under namespace `ddn\sapp\helpers`.
- **NEW static method** `public static function flatten(string $content_stream): string`:
  - Tokenises the content stream.
  - For each `TJ` operator: parses its bracketed array, concatenates string elements (preserving their original encoding form — literal `(...)` strings stay literal; hex `<...>` strings stay hex), discards numeric kerning adjustments, emits a single `Tj` operator.
  - All other operators (`Tj`, `Tf`, `Tm`, `TD`, `BT`, `ET`, ...) pass through unchanged.
  - Returns the rewritten content stream.
- **NO change** to existing API.

## Impact

- **Spec target:** PDF 1.7 §9.4.3 (Text-Showing Operators).
- **Trade-off:** typographic kerning is lost in flattened output. For body text in Word-generated PDFs this is visually imperceptible. For typographic publications relying on per-character kerning, the difference would be visible.
- **Use case:** the downstream consumer (text-replacement) calls `flatten()` BEFORE matching. SAPP itself doesn't currently take any opinion on text-fidelity — the helper is purely opt-in.
- **Out of scope:**
  - Other text-showing operators (`'` and `"`) — these don't take kerning arrays.
  - Font / text-state tracking — the helper rewrites TJ-array shape only; it doesn't track `Tf`/`Tm` state.
  - Optimal-kerning preservation (we discard all numbers; PR #08 documents the loss).


---

## Implementation note (shipped 2026-05-27 on `feat/tj-flattening`)

Stacked on `feat/tounicode-cmap` (#06). Adds TJ kerning-array support to the text-space matcher introduced in PR #06. New PDFDoc helpers:

- `processTjArray($stream, $tjPos, $copyFrom, $substitutions, $fontInfo, $oid, $stats): ?array` — main handler invoked when the operator walker hits a `TJ`. Locates the `[...]` operand, parses entries, matches needles, and returns `[preChunk, replacement, opEndOffset]` for the caller to splice.
- `parseTjArrayContent($content): ?array` — walks the array's inner bytes, producing entries of two kinds: `text` (with bytes + shape `literal|hex`) and `kern` (with the original numeric token).
- `renderTjArray($entries)` / `renderTjFragment($entry)` — emit a list of entries back to PDF syntax preserving the original shapes.

Splice algorithm per D2:

| Match position | Output |
|---|---|
| Full TJ matched | `(placeholder) Tj` |
| Prefix matched | `(placeholder) Tj [<remaining>] TJ` |
| Suffix matched | `[<leading>] TJ (placeholder) Tj` |
| Middle matched | `[<leading>] TJ (placeholder) Tj [<trailing>] TJ` |

Kerning OUTSIDE the match span is preserved; kerning INSIDE is discarded (per D2 — micro-kerning values are character-specific and don't apply to the synthetic placeholder). Trailing/leading kerning entries in the surrounding arrays are trimmed to avoid degenerate `[... -5]` shapes.

CID-boundary alignment: matches whose start or end falls in the interior of a fragment (e.g. one fragment resolves to a `fi` ligature and the needle ends with `f` only) are skipped and recorded as `cid_split_mismatch` — same diagnostic key as PR #06's CID-interior-split case.

Diagnostic surface grew with `tj_arrays_modified: int` (counter for matched TJ operators, separate from `streams_modified`).

### Verification

`examples/poc-tj-flattening.php` (new) — 5 REQs covered via synthesised PDF fixtures with character-level TJ kerning splits:
- Full TJ matched → `(placeholder) Tj` (no surrounding TJ)
- Prefix matched → `(placeholder) Tj [<remaining>] TJ`
- Suffix matched → `[<leading>] TJ (placeholder) Tj`
- Middle matched → `[<leading>] TJ (placeholder) Tj [<trailing>] TJ`
- Existing PoC `Tj`-only path still green

All 7 prior gates remain green. The whole stack (PoC + dispatcher + 4 filters + CMap + TJ) is now production-ready except for the Helvetica fallback (PR #08).

Implementation footprint: 4 new helpers in PDFDoc (~250 LOC). PHP 7.4 compat preserved. No new composer dependencies.
