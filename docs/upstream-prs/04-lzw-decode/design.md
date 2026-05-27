# Design — `/LZWDecode`

## Decisions

### D1. Variable-bit-width LZW codes

PDF's LZW format starts with 9-bit codes and grows to 12 bits as the code table fills. The decoder MUST:

- Initialise the code table with entries 0–255 (literal byte values), 256 (clear code), 257 (EOD code).
- Read codes via bit-by-bit accumulation (PHP doesn't have a native bit-stream reader; we shift bytes into a buffer and mask).
- Track current bit width: start at 9, grow at table-size thresholds (511, 1023, 2047 — at code table position $2^{width} - 1$ when `EarlyChange = 1`, or $2^{width}$ when `EarlyChange = 0`).
- On clear-code (256): reset the code table to its initial state, reset bit width to 9.
- On EOD-code (257): stop decoding.
- Otherwise: emit the code's string, append `(previous_string + first_char_of_current)` to the table, advance.

The full algorithm is ~80 lines of PHP. Reference implementations:

- zen-pdf's LZW decoder
- pdfly's pure-Python implementation
- ImageMagick's `coders/lzw.c`

### D2. `EarlyChange` parameter

PDF 1.7 §7.4.4 specifies the `/EarlyChange` parameter in `/DecodeParms`:

- `EarlyChange = 1` (default): bit width grows one code EARLIER than would otherwise be expected
- `EarlyChange = 0`: bit width grows at the natural code-table size boundary

The decoder MUST honour the parameter. Default is 1 per spec, matching the existing predictor's parameter defaults.

### D3. PNG predictor extraction

The current `FlateDecode` method has the PNG-predictor row-reconstruction baked in. LZWDecode needs the same predictor support (per §7.4.4, `/Predictor` applies to LZW too). Inlining a copy would duplicate ~50 lines; extracting to a helper is cleaner.

**Extracted function:** `protected static function ApplyPngPredictor($data, $params): string`. Inputs: the decoded byte stream + the predictor parameters (`Columns`, `Predictor`, `BitsPerComponent`, `Colors`). Output: row-reconstructed bytes. Verbatim algorithm from the current FlateDecode body; the only change is moving it.

**Callers after refactor:**

- `FlateDecode` calls `ApplyPngPredictor` after `gzuncompress`.
- `LZWDecode` calls `ApplyPngPredictor` after LZW decompression.

Both unchanged at the public level.

### D4. Two-PR split (offered, optional)

The refactor + the new decoder COULD ship as one PR or two:

- **One PR**: refactor + new decoder + new tests, single review.
- **Two PRs**: (a) refactor PNG predictor (zero behaviour change, FlateDecode tests prove it), (b) LZWDecode consuming the helper.

The two-PR path is safer (the refactor lands first; the new code is reviewed against a known-stable helper) but doubles the round-trip. The PR opens the offer; the maintainer chooses.

### D5. Encode path is technically optional

We won't typically write LZW back to a document — the consumer's text-replacement output is usually FlateDecoded. But the encode path is included for round-trip completeness and to match the existing decoder pattern (`set_stream` cases match `get_stream` cases). The encoder is ~30 LOC; defer it to a follow-up if the maintainer prefers PR scope minimisation.

## Risks

| Risk | Likelihood | Mitigation |
|------|------------|------------|
| Off-by-one in the variable-bit-width transition (the `EarlyChange = 1` "grow early" semantics) | Medium-High | Fixture: a stream that crosses the 9→10-bit boundary; assert byte-equal decode |
| PNG-predictor refactor introduces a regression in FlateDecode | Low (verbatim move) | The existing FlateDecode test fixtures MUST decode byte-equal post-refactor; one verification step in the PR |
| LZW encoder produces non-decodable output | Low | Round-trip every fixture (encode then decode); discrepancy fails the PR |
| Patent concerns | None (expired 2003) | LZW patents expired worldwide by 2004; PDF spec uses the algorithm without restriction |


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
