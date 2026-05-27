# Tasks — TJ flattening

## 1. Tokeniser (REQ-01, REQ-03, REQ-04, REQ-06)

- [ ] 1.1 Create `src/helpers/TextContentStreamFlattener.php` with `class TextContentStreamFlattener` under namespace `ddn\sapp\helpers`.
- [ ] 1.2 Implement a content-stream tokeniser: walk byte-by-byte, recognise operands (literal strings, hex strings, numbers, arrays, names) and operators (alpha tokens).
- [ ] 1.3 Implement the literal-string sub-parser handling balanced parens, escapes, octal codes, line continuations per PDF 1.7 §7.3.4.2.
- [ ] 1.4 Implement the hex-string sub-parser handling whitespace, odd-length-pad.
- [ ] 1.5 Implement the array operand parser.

## 2. Flatten logic (REQ-01)

- [ ] 2.1 Implement `public static function flatten(string $content_stream): string`. Tokenise; for each `TJ` operator, parse the array operand on the operand stack, concatenate strings, drop numbers, emit `Tj`.
- [ ] 2.2 First-element-determines-form logic for mixed-form arrays (REQ-04).
- [ ] 2.3 Empty-array handling (REQ-05).

## 3. Pass-through paths (REQ-02)

- [ ] 3.1 All non-TJ operators pass through with their operands byte-equal to the input.
- [ ] 3.2 Text-object boundaries (`BT`/`ET`), graphics-state changes (`q`/`Q`), text-state-setting operators (`Tf`/`Tm`/...) — verify each passes through.

## 4. Fixtures + verification

- [ ] 4.1 Fixture: a Word-generated PDF page's content stream with multiple TJ operators carrying kerned body text. Source from one of the PoC fixtures.
- [ ] 4.2 Fixture: content stream with all five literal-string escape forms.
- [ ] 4.3 Fixture: content stream with hex-string TJ arrays (Identity-H font).
- [ ] 4.4 Fixture: content stream with mixed-form TJ array.
- [ ] 4.5 Fixture: empty-TJ-array edge case.
- [ ] 4.6 Verification script: for each fixture, flatten + assert output structure; round-trip via re-tokenisation (the flattened output is itself a valid content stream); profile REQ-07 on a 100 KB stream.

## 5. Issue + PR

- [ ] 5.1 Post the issue body from `issue.md`. Frontmatter `Posted at:`.
- [ ] 5.2 Branch `feat/tj-flattening` off upstream `main`. Independent of #06 (CMap parser).
- [ ] 5.3 Open the PR. Note the optional refinement (`treat_large_kerning_as_space`) deferred.
- [ ] 5.4 Squash-merge into `work/text-replacement`.

## 6. Quality

- [ ] 6.1 No regression in existing SAPP API (the helper is additive).
- [ ] 6.2 No new dependencies — pure PHP.
- [ ] 6.3 REQ-01 through REQ-07 each have a passing verification step.
- [ ] 6.4 REQ-07 performance check (100 KB content stream).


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
