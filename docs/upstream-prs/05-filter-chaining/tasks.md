# Tasks — Filter chaining

## 1. Refactor `get_stream`

- [ ] 1.1 Add `protected function normaliseFilterNames($filter): ?array` — handles both `PDFValueType` (single name → 1-element array) and `PDFValueList` (array form → list).
- [ ] 1.2 Add `protected function normaliseDecodeParms($params, int $expected_count): array` — parallel-array normaliser, tolerates `null` entries and short arrays.
- [ ] 1.3 Add `protected function decodeOne(string $filter_name, string $data, array $params)` — per-filter dispatch. Inner switch on filter name.
- [ ] 1.4 Refactor `get_stream(false)` body to call the three helpers in sequence. Preserve the early-return for `$raw = true` and the no-filter path.

## 2. Refactor `set_stream`

- [ ] 2.1 Add `protected function encodeOne(string $filter_name, string $data, array $params)` — per-filter encoder dispatch.
- [ ] 2.2 Refactor `set_stream($stream, false)` to apply the filter list in REVERSE order via `encodeOne`. Update `_value['Length']` after the chain.

## 3. Byte-equivalence proof (REQ-01)

- [ ] 3.1 Pre-refactor: decode every object in `examples/testdoc.pdf` via `get_stream(false)`. Save the outputs.
- [ ] 3.2 Post-refactor: re-decode. Diff against the pre-refactor outputs. MUST be byte-identical.

## 4. Fixtures + verification (REQ-02 through REQ-07)

- [ ] 4.1 Fixture: PDF with `/Filter [/ASCII85Decode /FlateDecode]`. Verify chain decoding.
- [ ] 4.2 Fixture: PDF with `/Filter [/ASCIIHexDecode /ASCII85Decode /FlateDecode]` (three-filter chain).
- [ ] 4.3 Fixture: PDF with `/Filter [/FlateDecode]` and `/DecodeParms [<</Predictor 12 /Columns 100>>]`. Verify parallel-array params.
- [ ] 4.4 Fixture: PDF with `/Filter [/FlateDecode]` and no `/DecodeParms`. Verify default-params path.
- [ ] 4.5 Fixture: PDF with `/Filter [/ASCII85Decode /UnknownFilter /FlateDecode]`. Verify pipeline abort at unknown filter.
- [ ] 4.6 Fixture: PDF object with `/Filter []`. Verify pass-through.
- [ ] 4.7 Fixture: PDF object with `/Filter /DCTDecode` (text-replacement code never encounters this in practice, but the spec REQ-07 says we route through `p_error`).
- [ ] 4.8 Verification script: round-trip each fixture via `set_stream` + `get_stream`. Byte-equal output.

## 5. Issue + PR

- [ ] 5.1 Post the issue body from `issue.md`. Record URL in frontmatter.
- [ ] 5.2 Branch `feat/filter-chaining` off upstream `main`. Note: this PR is best opened AFTER #01–#04 have at least appeared (so the decode functions exist that the chain dispatches into).
- [ ] 5.3 Open the PR referencing the issue.
- [ ] 5.4 Squash-merge into `work/text-replacement`.

## 6. Quality

- [ ] 6.1 REQ-01 byte-equivalence check (testdoc.pdf round-trip).
- [ ] 6.2 No regression in any single-name filter case.
- [ ] 6.3 No new dependencies.
- [ ] 6.4 REQ-02 through REQ-07 each have a passing verification step.


---

## Implementation note (shipped 2026-05-27 on `feat/filter-chain-dispatch`)

The dispatcher landed on the ConductionNL fork's `work/text-replacement` branch via `feat/filter-chain-dispatch`. Canonical contract lives in `openspec/changes/feat-filter-chain-dispatch/` (proposal, design with decisions D1–D6, spec with REQ-1 through REQ-5, tasks). Method names as shipped (all `protected static` on `PDFObject`):

- `normalise_filter_chain($filterValue): string[]` — coerces `/Filter` (string-form, `PDFValueList` array-form, missing, empty) to a flat array of filter-name strings.
- `normalise_decode_parms_chain($parmsValue, int $chainLength): array` — coerces `/DecodeParms` (single dict, `PDFValueList` of dicts/null, missing) to a fixed-length positional array; trailing missing entries → `null`.
- `build_flate_params($parmsForThisFilter): array` — papers over the optional `/DecodeParms` entries with PDF 1.7 default values (Columns=0, Predictor=1, BitsPerComponent=8, Colors=1) for the existing `FlateDecode` static helper.
- `apply_filter_chain_decode($bytes, array $filters, array $params): string|false` — applies filters in FORWARD order (REQ-1). Unknown filter name → `p_error()` + return `false` (REQ-5).
- `apply_filter_chain_encode($bytes, array $filters, array $params): string|false` — applies filters in REVERSE order (REQ-2). Same failure semantics.

`PDFObject::get_stream` / `set_stream` now normalise + delegate to the chain dispatcher when `$raw === false`; they preserve the original `/Filter` shape on write-back (D2) and leave `_stream` + `Length` unchanged on chain failure (D4).

PR `#01`–`#04` (ASCIIHex / RunLength / ASCII85 / LZW) attach to this dispatcher by adding `case` arms inside `apply_filter_chain_decode` / `apply_filter_chain_encode` — no further structural changes needed.

Verification: `examples/poc-filter-chain-roundtrip.php` exits 0 covering all 5 REQs; the existing `examples/poc-replace-text.php` still exits 0 (single-FlateDecode string-form path unchanged).
