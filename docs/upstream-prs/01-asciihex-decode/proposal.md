# Proposal — `/ASCIIHexDecode` filter support

## Why

`PDFObject::get_stream($raw = false)` dispatches by `$this->_value['Filter']`. The current `switch` statement handles `/FlateDecode` only; every other filter value falls through to `p_error('unknown compression method ...')` and the stream cannot be read or written. Real-world PDFs carry content streams encoded with other filters defined in PDF 1.7 §7.4 — `/LZWDecode`, `/ASCII85Decode`, `/ASCIIHexDecode`, `/RunLengthDecode` — and any document using one of those becomes opaque to SAPP-based tooling.

This feature is the first in a series adding decoder coverage for the text-relevant subset of the PDF filter set. The downstream consumer is text replacement in PDF content streams for GDPR anonymisation; without filter coverage, the consumer would silently lose data on any PDF outside the FlateDecode happy path.

`/ASCIIHexDecode` is the simplest of the four to add (~10 LOC), so it's the first PR. It also doubles as a low-stakes first contribution to feel out the maintainer's review preferences (code style, test idioms, scope expectations) before the larger PRs in the series ship.

## What Changes

- **NEW:** Static helper `PDFObject::ASCIIHexDecode($stream)` — strips whitespace, locates the `>` EOD marker, pads odd-length input per PDF 1.7 §7.4.2, decodes via `hex2bin`. Returns the decoded bytes or routes through `p_error` on invalid input.
- **NEW case** in `PDFObject::get_stream()` switch: `'/ASCIIHexDecode' => self::ASCIIHexDecode($this->_stream)`.
- **NEW case** in `PDFObject::set_stream()` switch: encode via `bin2hex` + `>` EOD marker for write-back round-trip parity.
- **NO new public types.** The helper is `protected static` like its `FlateDecode` sibling.
- **NO change** to the existing FlateDecode path.

## Impact

- **SAPP API surface:** unchanged at the public level. `get_stream(false)` and `set_stream(..., false)` now handle one more filter.
- **Downstream consumers:** PDF objects using `/Filter /ASCIIHexDecode` become readable / writable. Nothing previously working regresses.
- **Spec target:** PDF 1.7 §7.4.2 (ASCIIHexDecode Filter).
- **Out of scope:** filter chaining (`/Filter [/X /Y]` array form, separate PR), other filters in the series (separate PRs).


---

## Implementation note (shipped 2026-05-27 on `feat/asciihex-decode`)

Implementation landed on `feat/asciihex-decode` stacked on `feat/filter-chain-dispatch` (#05). Canonical contract lives in `openspec/changes/feat-asciihex-decode/`. Method names as shipped (all `protected static` on `PDFObject`):

- `ASCIIHexDecode($_stream, $params): string|false` — strips whitespace via PDF 1.7 §7.5.1 character class, finds EOD `>` and discards anything after, pads odd trailing nibble with `0` (§7.4.2 ¶3), illegal chars → `p_error()` + return raw input.
- `ASCIIHexEncode($_stream, $params): string` — `strtoupper(bin2hex(...))` + `chunk_split(..., 80, "\n")` + EOD `>`, empty input emits just `>`.

Both are wired into `apply_filter_chain_decode` / `apply_filter_chain_encode` via the `case 'ASCIIHexDecode':` arm.

Verification: `examples/poc-filter-roundtrip-asciihex.php` covers all 5 REQs (basic + odd-length + whitespace + lowercase + trailing-after-EOD + lossless round-trip on 1024 random bytes + illegal-char fail-safe + chain integration single-filter and ASCIIHex+Flate two-filter). Companion dispatcher test on `feat/filter-chain-dispatch` updated to use `/SappTestUnknownFilter` so it stays valid as subsequent filter PRs land real implementations.
