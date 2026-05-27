# Tasks — `/RunLengthDecode`

## 1. Implementation

- [ ] 1.1 Add `protected static function RunLengthDecode($_stream)` to `src/PDFObject.php` per the spec REQ-01 algorithm. Use a simple while-loop with cursor advancement.
- [ ] 1.2 Add `case '/RunLengthDecode'` to `get_stream()`'s switch.
- [ ] 1.3 Add `case '/RunLengthDecode'` to `set_stream()`'s switch — emit literal-run blocks of up to 128 bytes each, terminate with 0x80.

## 2. Fixtures + verification

- [ ] 2.1 Synthesise a fixture PDF with a `/Filter /RunLengthDecode` stream: a mix of literal and repeat runs in the body of a single object. Save under `examples/` matching the maintainer's preferred location.
- [ ] 2.2 Verification script: load fixture, assert decoded bytes match expectation; round-trip via `set_stream` + `get_stream`; trigger the truncated-input path.

## 3. Issue + PR

- [ ] 3.1 Post the issue body from `issue.md` to `dealfonso/sapp`. Record URL in frontmatter.
- [ ] 3.2 Branch `feat/runlength-decode` off upstream `main` (NOT `feat/asciihex-decode` — the two features are independent).
- [ ] 3.3 Open the PR referencing the issue.
- [ ] 3.4 Squash-merge into `work/text-replacement` for downstream integration.

## 4. Quality

- [ ] 4.1 No regression in FlateDecode or ASCIIHexDecode paths.
- [ ] 4.2 No new dependencies.
- [ ] 4.3 Spec REQ-01 through REQ-04 each have a passing verification step.


---

## Implementation note (shipped 2026-05-27 on `feat/runlength-decode`)

Implementation landed on `feat/runlength-decode` stacked on `feat/asciihex-decode` (#01), which stacks on `feat/filter-chain-dispatch` (#05). Canonical contract lives in `openspec/changes/feat-runlength-decode/`. Method names as shipped (both `protected static` on `PDFObject`):

- `RunLengthDecode($_stream, $params): string|false` — single-pass state machine; literal blocks (`L ∈ [0,127]`), EOD (`L = 128`), repeat blocks (`L ∈ [129,255]` → repeat next byte `257 - L` times). Defensive bounds check before each `substr` / single-byte read; truncation / missing EOD → `p_error()` + return raw input.
- `RunLengthEncode($_stream, $params): string` — greedy run-or-literal accumulator (D2). Run detection caps at 128 bytes per block; literals cap at 128 per block. Always emits trailing `\x80` EOD (including empty input → single-byte `\x80` output per OQ1).

Wired into `apply_filter_chain_decode` / `apply_filter_chain_encode` via the `case 'RunLengthDecode':` arm.

Verification: `examples/poc-filter-roundtrip-runlength.php` covers all 5 REQs (literal-run / repeat-run / mixed / EOD-halts / encode-shapes / empty-input / 1024-byte mixed-pattern lossless round-trip / 3 truncation fail-safes / chain integration single-filter and RunLength+Flate two-filter).

Implementation footprint: ~70 LOC for the two helpers + 4 LOC of dispatcher arms. PHP 7.4 compat preserved, no new composer dependencies.
