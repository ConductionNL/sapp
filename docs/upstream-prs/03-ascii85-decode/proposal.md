# Proposal — `/ASCII85Decode` filter support

## Why

Continues the filter-decoder series (see `01-asciihex-decode/proposal.md`). `/ASCII85Decode` is the base-85 binary-to-text wrapper from PDF 1.7 §7.4.3, almost always paired with `/FlateDecode` in chains (`/Filter [/ASCII85Decode /FlateDecode]`). Frequency in real-world Woo PDFs is low single digits, but the chains make it disproportionately impactful — when a PDF uses ASCII85 + Flate, the outer ASCII85 must decode first or the inner FlateDecode call sees garbage. Without this filter we'd lose access to a small but real set of PDFs.

Posted after #01 and #02 so the maintainer's review pattern is established.

## What Changes

- **NEW:** Static helper `PDFObject::ASCII85Decode($stream)`. Implements §7.4.3:
  - Strip whitespace.
  - Stop at the `~>` EOD marker.
  - Decode each 5-byte ASCII85 group (`'!'` through `'u'`) to 4 raw bytes via base-85 arithmetic.
  - Expand the `z` shorthand (single `z` → 4 zero bytes).
  - Pad short final group with `u` (the highest valid ASCII85 char) and trim the corresponding padding bytes off the decoded output.
- **NEW case** in `PDFObject::get_stream()` switch.
- **NEW case** in `PDFObject::set_stream()` — encode via base-85 with `~>` EOD marker. No whitespace insertion (legal under the spec).
- **NO change** to the existing FlateDecode / ASCIIHexDecode / RunLengthDecode paths.

## Impact

- **Spec target:** PDF 1.7 §7.4.3 (ASCII85Decode Filter).
- **Why this filter matters more than its raw frequency suggests:** typically paired with FlateDecode in chains. Single-filter handling won't help these chained cases — those wait on PR #05 (filter chaining). But the underlying decoder MUST be in place first, so this PR ships independently.
- **Out of scope:** filter chaining (PR #05 unlocks the pairing with FlateDecode), other filters in the series.


---

## Implementation note (shipped 2026-05-27 on `feat/ascii85-decode`)

Implementation landed on `feat/ascii85-decode` stacked on `feat/runlength-decode` (#02), which stacks on `feat/asciihex-decode` (#01), which stacks on `feat/filter-chain-dispatch` (#05). Canonical contract lives in `openspec/changes/feat-ascii85-decode/`. Method names as shipped (both `protected static` on `PDFObject`):

- `ASCII85Decode($_stream, $params): string|false` — Adobe-tolerant leading `<~` strip (OQ1), whitespace ignored anywhere, `z` shortcut for 4-zero-byte groups, base-85 group decode with overflow detection (`uuuuu` = exactly `2^32 - 1` is the maximum valid value), trailing partial-group padding with `u` per §7.4.3, illegal chars → `p_error()` + return raw input.
- `ASCII85Encode($_stream, $params): string` — full 4-byte groups → 5 `!..u` chars; aligned 4-zero-byte groups emit `z` (D3); trailing partial group pads with `\x00` and emits only `k+1` chars; always emits `~>` EOD. Bit-shift overflow handled defensively for 32-bit PHP platforms (`& 0xFFFFFFFF` + signed-to-unsigned promote).

Wired into `apply_filter_chain_decode` / `apply_filter_chain_encode` via the `case 'ASCII85Decode':` arm.

Verification: `examples/poc-filter-roundtrip-ascii85.php` covers all 5 REQs (z shortcut decode + encode / standard 5-char group / Adobe-tolerant `<~` / whitespace / 1024-byte random + partial-group lengths 1/2/3/5/6/7/9 + zero-padded mixed lossless round-trip / illegal-char fail-safe / chain integration single-filter and ASCII85+Flate two-filter).

Implementation footprint: ~120 LOC for the two helpers + 4 LOC of dispatcher arms. PHP 7.4 compat preserved, no new composer dependencies.
