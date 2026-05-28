## Context

RunLengthDecode operates on bytes with a simple length-prefix scheme:

| Length byte `L` | Interpretation |
|---|---|
| `0 ≤ L ≤ 127` | Copy the next `L + 1` literal bytes |
| `L == 128` | EOD — stop decoding |
| `129 ≤ L ≤ 255` | Copy the next byte `257 - L` times |

Encode is greedy: scan the input for runs of 2+ identical bytes (max 128 per repeat) and emit the repeat form; otherwise accumulate literals (max 128 per literal block).

## Goals / Non-Goals

**Goals:**

- Lossless round-trip on arbitrary binary input.
- Recognise EOD at any position; bytes after EOD are ignored.
- Encode produces compact output for runs (≥3 bytes per emitted repeat group).

**Non-Goals:**

- Optimal encoding (we use greedy; some pathological inputs may compress slightly larger than an optimal RLE).
- Streaming / incremental decode (operates on full buffers, matching upstream's filter convention).

## Decisions

### D1 — Mirror `FlateDecode` shape

`protected static function RunLengthDecode($_stream, $params)` and `protected static function RunLengthEncode($_stream, $params)` as static helpers on `PDFObject`. Same calling convention as the existing FlateDecode helper.

### D2 — Encode literal-then-runs greedy heuristic

Walk the input; when we see ≥ 2 identical adjacent bytes, flush any pending literal run and emit a repeat block (capped at 128 bytes per block). Otherwise accumulate literals (capped at 128 per block). Greedy — not optimal but ~5 LOC vs. dozens for an optimal encoder, and the difference is irrelevant for the small content streams we deal with.

### D3 — Decode rejects truncated input via `p_error` + return raw

If the decoder reads a length byte `L ∈ [0, 127]` but the stream runs out before delivering `L + 1` literal bytes, OR reads `L ∈ [129, 255]` but the stream runs out before delivering the repeat byte, OR reaches end-of-stream before encountering EOD (`L == 128`) — `p_error()` is called and the raw input is returned unchanged. Matches sapp's existing convention.

### D4 — EOD is mandatory on encode, tolerated on decode

The encoder MUST emit the EOD marker (`\x80`) at the end of every output stream. The decoder treats end-of-input without EOD as truncation (D3), but `\x80` followed by trailing garbage is fine — garbage is ignored.

## Risks / Trade-offs

- **Trade-off**: Greedy encoding leaves a few bytes on the floor vs. optimal RLE. → **Mitigation**: documented; in-the-wild RLE streams are typically short and the size difference is negligible. Future optimisation is a one-method swap.

- **Risk**: An attacker-crafted input could request a 128-byte literal run with only 1 byte present, causing a buffer over-read in the decoder. → **Mitigation**: defensive bounds check before each `substr` call; raise `p_error` and return raw input on underflow.

## Open Questions

- **OQ1**: Should the encoder emit an empty stream for empty input, or a single EOD byte `\x80`? **Provisional**: single EOD byte. Matches the convention used by other RLE codecs and makes the encoder's output non-empty even for trivial input (easier round-trip testing).

## Migration Plan

Strictly additive change. No migration required for consumers — string-form callers (and unaware-of-this-change callers) observe byte-for-byte identical behaviour after merge. Rollback path is a clean revert of the commit.

