# Tasks — `/LZWDecode`

## 1. Refactor (REQ-03)

- [ ] 1.1 Extract the PNG-predictor logic from the existing `FlateDecode` method into `protected static function ApplyPngPredictor($data, $params): string` in `src/PDFObject.php`. Verbatim move; no behaviour change.
- [ ] 1.2 Update `FlateDecode` to call `self::ApplyPngPredictor` after `gzuncompress`. Verify the existing FlateDecode test (decoding `examples/testdoc.pdf`) produces byte-identical output.

## 2. LZW decoder (REQ-01, REQ-02)

- [ ] 2.1 Add `protected static function LZWDecode($_stream, $params)` to `src/PDFObject.php`. Algorithm per `design.md` D1; honour `EarlyChange` parameter (default 1).
- [ ] 2.2 After LZW decompression, apply `ApplyPngPredictor` if `/Predictor` is set in `$params`.

## 3. Dispatch + encode (REQ-04)

- [ ] 3.1 Add `case '/LZWDecode'` to `get_stream()`'s switch — pass `$DecodeParams` through to `LZWDecode`.
- [ ] 3.2 Add `case '/LZWDecode'` to `set_stream()`'s switch — basic LZW encoder, EarlyChange=1 only.

## 4. Fixtures + verification

- [ ] 4.1 Fixture: a small LZW-encoded PDF stream. Sources:
    - Reference encoder output (PHP-side, written by us)
    - OR an actual legacy PDF using LZW (if we have one)
- [ ] 4.2 Fixture for boundary-crossing: LZW stream that grows past 511 entries (forces 9→10-bit transition).
- [ ] 4.3 Fixture for LZW + PNG predictor: synthetic combination, validate against ImageMagick reference output.
- [ ] 4.4 Verification script: decode + assert each fixture; round-trip via `set_stream` + `get_stream`.

## 5. Issue + PR

- [ ] 5.1 Post the issue body from `issue.md`. Record URL in frontmatter.
- [ ] 5.2 Decide on the single-PR vs. two-PR split based on maintainer's preference (asked in the issue).
- [ ] 5.3 Branch `feat/lzw-decode` (or `feat/png-predictor-extract` + `feat/lzw-decode` if split) off upstream `main`.
- [ ] 5.4 Open the PR(s) referencing the issue.
- [ ] 5.5 Squash-merge into `work/text-replacement`.

## 6. Quality

- [ ] 6.1 FlateDecode tests pass byte-identical post-refactor (REQ-03).
- [ ] 6.2 No regression in ASCIIHexDecode / RunLengthDecode / ASCII85Decode paths.
- [ ] 6.3 No new dependencies.
- [ ] 6.4 LZW round-trip on every fixture.
- [ ] 6.5 REQ-01 through REQ-06 each have a passing verification step.


---

## Implementation note (shipped 2026-05-27 on `feat/lzw-decode`)

Implementation landed on `feat/lzw-decode` stacked on `feat/ascii85-decode` (#03), which stacks on `feat/runlength-decode` (#02), which stacks on `feat/asciihex-decode` (#01), which stacks on `feat/filter-chain-dispatch` (#05). Final filter PR in the four-codec series.

### Refactor (D4)

The PNG predictor logic was lifted out of `FlateDecode` into a new `applyPngPredictor` method. `FlateDecode` is now a one-line wrapper (`return self::applyPngPredictor(...)`) for backward compatibility — every existing caller observes identical behaviour. `LZWDecode` calls `applyPngPredictor` directly after its own decompression step.

### LZW state machine

- `LZWDecode($_stream, $params): string|false` — variable-width MSB-first decoder (9-12 bits). Handles clear (256), EOD (257), KwKwK special case, EarlyChange parameter, PNG predictor invocation. Dictionary overflow at 4096 entries without clear → `p_error` + return raw input.
- `LZWEncode($_stream, $params): string` — standard LZW encoder emitting variable-width codes. Leading CLEAR (OQ2 Acrobat-compatible), final EOD. On dict overflow at 4096 entries: emit CLEAR and reset.
- `lzw_read_code` / `lzw_write_code` — MSB-first bit-stream helpers; caller maintains a 32-bit pending register + bit position.

### Encoder/decoder codeWidth synchronisation

Classical LZW has an off-by-one between encoder and decoder dictionary state: the decoder's first post-CLEAR read doesn't add an entry (`prev` is null), so the decoder lags by exactly one entry. To keep both sides in lockstep on bit-width transitions, the decoder's threshold check uses `($nextCode + 1) >= $threshold` instead of `$nextCode >= $threshold`. Both sides advance at the same iteration count. Surfaced during implementation by `examples/poc-filter-roundtrip-lzw.php` REQ-3 failing on 2048-byte random inputs (encoder emitted 10-bit codes that the decoder was still trying to read as 9-bit). Worth surfacing in the eventual upstream PR's design notes.

### EarlyChange parameter (REQ-2)

`/DecodeParms/EarlyChange` defaults to 1 (Adobe-canonical); EarlyChange=0 supported via explicit `$params['EarlyChange'] = 0`. Encoder uses the same value as the decoder for symmetric round-trip.

### Verification

`examples/poc-filter-roundtrip-lzw.php` covers all 5 REQs:
- Short distinct + repetition + empty round-trip
- EarlyChange=0 round-trip parity on 2048 bytes
- Default round-trip on 2048 random bytes (exercises bit-width transitions)
- PNG predictor 12 with all-zero filter-bytes (verifies `applyPngPredictor` invocation)
- Chain integration (single-filter + LZW+Flate two-filter)

All 5 prior filter gates remain green after the `FlateDecode` → `applyPngPredictor` refactor.

Implementation footprint: ~250 LOC for LZW state machines + bit-stream helpers + 30 LOC for the FlateDecode refactor + 7 LOC of dispatcher arms. PHP 7.4 compat preserved, no new composer dependencies.
