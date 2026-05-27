# Proposal — `/LZWDecode` filter support

## Why

Closes the four-decoder series (see `01-asciihex-decode/proposal.md` for the parent context). `/LZWDecode` was THE standard PDF compression filter pre-version-1.4 (1996-ish era). Modern PDFs use `/FlateDecode`, but legacy government-archive PDFs and some still-active scanning tools emit LZW. Sample rate in real-world Woo PDFs: <2%, but the discovery committed to comprehensive filter coverage so the downstream text-replacement consumer doesn't lose access to legacy documents.

LZW is bigger than the prior three decoders (~80 LOC for the algorithm + a small predictor-helper refactor). Posting it last in the decoder series lets the maintainer review the smaller PRs first; the bigger one arrives with the contribution flow already established.

## What Changes

- **NEW:** Static helper `PDFObject::LZWDecode($stream, $params)` implementing LZW decompression with the variable-bit-width code table per PDF 1.7 §7.4.4.
- **REFACTOR (no behaviour change):** Extract the PNG-predictor logic from the existing `FlateDecode` method into a new shared `protected static function ApplyPngPredictor($data, $params)` helper. Both `FlateDecode` and `LZWDecode` call into it. The refactor preserves byte-for-byte output on existing FlateDecode + predictor inputs.
- **NEW case** in `PDFObject::get_stream()` switch — calls `LZWDecode`, then `ApplyPngPredictor` if a predictor is configured.
- **NEW case** in `PDFObject::set_stream()` — LZW-encode for round-trip parity. Practical use is rare (we don't typically write LZW back) but spec-complete.

## Impact

- **Spec target:** PDF 1.7 §7.4.4 (LZWDecode Filter).
- **Refactor risk:** small — the extracted PNG-predictor function is byte-identical to the current FlateDecode predictor logic; existing FlateDecode tests must still pass.
- **Two-PR split option:** if the maintainer prefers, split into (a) PNG-predictor refactor as a no-behaviour-change PR, (b) LZWDecode consuming the helper. Lower-risk staging at a small review-overhead cost. See `issue.md` § "Refactor note" — open offer in the upstream issue.
- **Out of scope:** filter chaining (PR #05), the rare `EarlyChange = 0` LZW mode (`EarlyChange = 1` is the standard; we support that path).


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
