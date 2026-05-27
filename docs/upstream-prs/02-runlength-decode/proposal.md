# Proposal — `/RunLengthDecode` filter support

## Why

Continues the filter-decoder series (see `01-asciihex-decode/proposal.md` for context). `/RunLengthDecode` is the second-simplest of the text-relevant filters in PDF 1.7 §7.4.5 — a byte-level RLE format with a length-prefix-per-run convention that PDF inherited from PostScript. Frequency in real-world PDFs is low single digits, but the discovery committed to comprehensive filter coverage so the downstream text-replacement consumer doesn't silently lose data on uncommon-but-spec-defined inputs.

Posting this PR after `/ASCIIHexDecode` lands (or alongside it as a parallel PR) builds the contribution cadence without compounding review surface.

## What Changes

- **NEW:** Static helper `PDFObject::RunLengthDecode($stream)`. Reads one length byte (0–127 = literal-run length+1, 129–255 = repeat-byte count, 128 = EOD), emits the corresponding output bytes, advances the cursor, repeats. ~20 lines of PHP.
- **NEW case** in `PDFObject::get_stream()` switch.
- **NEW case** in `PDFObject::set_stream()` — encode via straightforward length-prefixed literal runs (no compression-aware encoding logic needed; we don't try to find optimal run boundaries).
- **NO change** to the existing FlateDecode / ASCIIHexDecode paths.

## Impact

- **Spec target:** PDF 1.7 §7.4.5 (RunLengthDecode Filter).
- **Out of scope:** filter chaining (PR #05), other filters (other PRs in the series), compression-optimal encoding (we emit a simple length-prefixed literal stream on the encode path).


---

## Implementation note (shipped 2026-05-27 on `feat/runlength-decode`)

Implementation landed on `feat/runlength-decode` stacked on `feat/asciihex-decode` (#01), which stacks on `feat/filter-chain-dispatch` (#05). Canonical contract lives in `openspec/changes/feat-runlength-decode/`. Method names as shipped (both `protected static` on `PDFObject`):

- `RunLengthDecode($_stream, $params): string|false` — single-pass state machine; literal blocks (`L ∈ [0,127]`), EOD (`L = 128`), repeat blocks (`L ∈ [129,255]` → repeat next byte `257 - L` times). Defensive bounds check before each `substr` / single-byte read; truncation / missing EOD → `p_error()` + return raw input.
- `RunLengthEncode($_stream, $params): string` — greedy run-or-literal accumulator (D2). Run detection caps at 128 bytes per block; literals cap at 128 per block. Always emits trailing `\x80` EOD (including empty input → single-byte `\x80` output per OQ1).

Wired into `apply_filter_chain_decode` / `apply_filter_chain_encode` via the `case 'RunLengthDecode':` arm.

Verification: `examples/poc-filter-roundtrip-runlength.php` covers all 5 REQs (literal-run / repeat-run / mixed / EOD-halts / encode-shapes / empty-input / 1024-byte mixed-pattern lossless round-trip / 3 truncation fail-safes / chain integration single-filter and RunLength+Flate two-filter).

Implementation footprint: ~70 LOC for the two helpers + 4 LOC of dispatcher arms. PHP 7.4 compat preserved, no new composer dependencies.
