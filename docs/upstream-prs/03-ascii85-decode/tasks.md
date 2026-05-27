# Tasks — `/ASCII85Decode`

## 1. Implementation

- [ ] 1.1 Add `protected static function ASCII85Decode($_stream)` to `src/PDFObject.php` per the spec REQ-01 algorithm.
- [ ] 1.2 Add `case '/ASCII85Decode'` to `get_stream()`'s switch.
- [ ] 1.3 Add `case '/ASCII85Decode'` to `set_stream()`'s switch with the encoder per the design D5 algorithm.

## 2. Fixtures + verification

- [ ] 2.1 Fixture: a PDF with one `/Filter /ASCII85Decode` content stream. Contents include a `z` shorthand to exercise that path.
- [ ] 2.2 Verification script: decode + assert; round-trip via `set_stream` + `get_stream`; exercise `z` shorthand, short final group, whitespace tolerance, invalid char.

## 3. Issue + PR

- [ ] 3.1 Post the issue body from `issue.md`. Record URL in frontmatter.
- [ ] 3.2 Branch `feat/ascii85-decode` off upstream `main`. Independent of #01 and #02.
- [ ] 3.3 Open PR referencing the issue.
- [ ] 3.4 Squash-merge into `work/text-replacement`.

## 4. Quality

- [ ] 4.1 No regression in FlateDecode / ASCIIHexDecode / RunLengthDecode paths.
- [ ] 4.2 No new dependencies.
- [ ] 4.3 REQ-01 through REQ-04 each have a passing verification step.


---

## Implementation note (shipped 2026-05-27 on `feat/ascii85-decode`)

Implementation landed on `feat/ascii85-decode` stacked on `feat/runlength-decode` (#02), which stacks on `feat/asciihex-decode` (#01), which stacks on `feat/filter-chain-dispatch` (#05). Canonical contract lives in `openspec/changes/feat-ascii85-decode/`. Method names as shipped (both `protected static` on `PDFObject`):

- `ASCII85Decode($_stream, $params): string|false` — Adobe-tolerant leading `<~` strip (OQ1), whitespace ignored anywhere, `z` shortcut for 4-zero-byte groups, base-85 group decode with overflow detection (`uuuuu` = exactly `2^32 - 1` is the maximum valid value), trailing partial-group padding with `u` per §7.4.3, illegal chars → `p_error()` + return raw input.
- `ASCII85Encode($_stream, $params): string` — full 4-byte groups → 5 `!..u` chars; aligned 4-zero-byte groups emit `z` (D3); trailing partial group pads with `\x00` and emits only `k+1` chars; always emits `~>` EOD. Bit-shift overflow handled defensively for 32-bit PHP platforms (`& 0xFFFFFFFF` + signed-to-unsigned promote).

Wired into `apply_filter_chain_decode` / `apply_filter_chain_encode` via the `case 'ASCII85Decode':` arm.

Verification: `examples/poc-filter-roundtrip-ascii85.php` covers all 5 REQs (z shortcut decode + encode / standard 5-char group / Adobe-tolerant `<~` / whitespace / 1024-byte random + partial-group lengths 1/2/3/5/6/7/9 + zero-padded mixed lossless round-trip / illegal-char fail-safe / chain integration single-filter and ASCII85+Flate two-filter).

Implementation footprint: ~120 LOC for the two helpers + 4 LOC of dispatcher arms. PHP 7.4 compat preserved, no new composer dependencies.
