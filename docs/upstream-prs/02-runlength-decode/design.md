# Design — `/RunLengthDecode`

## Decisions

### D1. Spec-faithful decoder

PDF 1.7 §7.4.5 defines the format byte-for-byte:

- Length byte 0–127: copy the next (length + 1) bytes literally.
- Length byte 128: end-of-data marker; stop.
- Length byte 129–255: repeat the next byte (257 − length) times.

The decoder reads bytes off the input in a single linear pass and accumulates output. ~20 lines including the EOD check.

### D2. Encode path is simple

We don't search for repeating runs. The encoder emits literal-run blocks of up to 128 bytes each, followed by the 128 EOD marker. This is not compression-optimal but it IS spec-valid, and the use case (round-tripping content streams during text replacement) doesn't benefit from RLE compression — the data we write is usually one-shot output, not designed to be re-read with RLE savings in mind. If a downstream consumer cares about output size, they can re-encode via FlateDecode later.

### D3. Same architectural choices as #01

The decoder lives as a `protected static` helper on `PDFObject`, dispatch is the per-string `switch`, no registry abstraction yet. PR #05 (filter chaining) is the moment to discuss restructuring the dispatch.

## Risks

| Risk | Likelihood | Mitigation |
|------|------------|------------|
| Off-by-one on the literal-run length (the spec's "length + 1" / "257 - length" inverse) | Medium | Three explicit unit tests covering minimum (`length=0` → 1 byte literal), middle, and maximum (`length=127` → 128-byte literal) boundary cases |
| Missing EOD marker in input — decoder runs past the buffer | Low | The decoder MUST tolerate truncated input gracefully; route through `p_error` on overrun |
| Encode path produces larger output than the FlateDecode equivalent | Acceptable | Documented in `proposal.md` §What Changes; RLE is not for compression here |


---

## Implementation note (shipped 2026-05-27 on `feat/runlength-decode`)

Implementation landed on `feat/runlength-decode` stacked on `feat/asciihex-decode` (#01), which stacks on `feat/filter-chain-dispatch` (#05). Canonical contract lives in `openspec/changes/feat-runlength-decode/`. Method names as shipped (both `protected static` on `PDFObject`):

- `RunLengthDecode($_stream, $params): string|false` — single-pass state machine; literal blocks (`L ∈ [0,127]`), EOD (`L = 128`), repeat blocks (`L ∈ [129,255]` → repeat next byte `257 - L` times). Defensive bounds check before each `substr` / single-byte read; truncation / missing EOD → `p_error()` + return raw input.
- `RunLengthEncode($_stream, $params): string` — greedy run-or-literal accumulator (D2). Run detection caps at 128 bytes per block; literals cap at 128 per block. Always emits trailing `\x80` EOD (including empty input → single-byte `\x80` output per OQ1).

Wired into `apply_filter_chain_decode` / `apply_filter_chain_encode` via the `case 'RunLengthDecode':` arm.

Verification: `examples/poc-filter-roundtrip-runlength.php` covers all 5 REQs (literal-run / repeat-run / mixed / EOD-halts / encode-shapes / empty-input / 1024-byte mixed-pattern lossless round-trip / 3 truncation fail-safes / chain integration single-filter and RunLength+Flate two-filter).

Implementation footprint: ~70 LOC for the two helpers + 4 LOC of dispatcher arms. PHP 7.4 compat preserved, no new composer dependencies.
