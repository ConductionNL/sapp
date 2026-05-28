**Status**: planned
**Scope**: change `feat-ascii85-decode` (delta spec)
**OpenSpec changes**:
- `feat-ascii85-decode` (in-progress)

## Purpose

Capability contract for `ascii85-decode-filter` — the normative SHALL/MUST
behaviour the change must deliver. Scenarios below are the
acceptance criteria; tasks under the change's `tasks.md` reference
these requirements by REQ-NNN id.

## Non-Functional Requirements

- PHP >= 7.4 compatibility per upstream sapp's composer constraint.
- Zero new composer dependencies.
- snake_case method names on new utility helpers; PascalCase on
  filter names (matches the existing `FlateDecode` convention).
- All round-trip scenarios MUST be lossless byte-for-byte unless
  the spec explicitly documents a deviation.

## Acceptance Criteria

- Every requirement below MUST be exercised by at least one scenario
  in the change's verification gate under `examples/`.
- The change's `tasks.md` MUST cite each REQ-NNN it implements.
- Existing verification gates (PoC and prior changes) MUST remain
  green after the change lands.

## Notes

This is a delta spec — the canonical spec will be at
`openspec/specs/ascii85-decode-filter/spec.md` after `/opsx-archive`. The
delta operations below (`## ADDED Requirements`, `## MODIFIED
Requirements`) are merged into the canonical spec by the archiver.

## ADDED Requirements

### REQ-001: ASCII85Decode SHALL decode per PDF 1.7 §7.4.3

The decoder MUST interpret 5-character groups in the range `!..u` (codepoints 33..117) as base-85 integers, emit 4 bytes per group in big-endian order, recognise the single-character shortcut `z` as 4 zero bytes, terminate at the `~>` EOD marker, and ignore whitespace anywhere.

#### Scenario: Standard 5-char group decode

- GIVEN the input is `87cURD]i,"Ebo80~>` (encoding `"Hello world!"`)
- WHEN `ASCII85Decode` is invoked
- THEN the decoder MUST return `Hello world!`

#### Scenario: `z` shortcut

- GIVEN the input is `z~>`
- WHEN `ASCII85Decode` is invoked
- THEN the decoder MUST return `\x00\x00\x00\x00` (4 zero bytes)

#### Scenario: Whitespace ignored

- GIVEN the input is `87cURD\n]i,"E\tbo80~>`
- WHEN `ASCII85Decode` is invoked
- THEN the decoder MUST return `Hello world!` (whitespace stripped)

#### Scenario: Trailing partial group

- GIVEN the input is `87cURDZ~>` (5-char group `87cUR` decoding to 4 bytes `0x48 0x65 0x6C 0x6C` = `"Hell"`, followed by 2-char partial group `DZ` decoding to the single byte `0x6F` = `"o"` per §7.4.3 padding rules)
- WHEN `ASCII85Decode` is invoked
- THEN the decoder MUST return the 5-byte string `"Hello"` (concatenation `0x48 0x65 0x6C 0x6C 0x6F`)

### REQ-002: ASCII85Encode SHALL produce round-trip-compatible output

The encoder MUST emit 5 ASCII chars per 4 input bytes, use the `z` shortcut for aligned 4-zero-byte groups, terminate with `~>`, and handle trailing partial groups by padding with `u` and emitting only the relevant prefix.

#### Scenario: Basic encode

- GIVEN the input is the string `Hello world!`
- WHEN `ASCII85Encode` is invoked
- THEN the encoder MUST return a stream ending in `~>` that round-trips to the input

#### Scenario: Aligned zero run uses `z`

- GIVEN the input is `\x00\x00\x00\x00` (4 zero bytes)
- WHEN `ASCII85Encode` is invoked
- THEN the encoder MUST return `z~>`

#### Scenario: Empty input

- GIVEN the input is the empty string
- WHEN `ASCII85Encode` is invoked
- THEN the encoder MUST return `~>` (EOD only)

### REQ-003: ASCII85Decode round-trip MUST be lossless

For any input byte string `$P`, `ASCII85Decode(ASCII85Encode($P, null), null)` MUST equal `$P` byte-for-byte.

#### Scenario: Binary round-trip

- GIVEN the input is `random_bytes(1024)`
- WHEN `ASCII85Decode` is invoked
- THEN the round-trip MUST equal the input byte-for-byte

### REQ-004: ASCII85Decode SHALL fail safely on illegal characters

Characters outside `!..u` plus `z` plus whitespace plus the EOD bytes `~>` MUST cause the decoder to call `p_error()` and return the raw input unchanged.

#### Scenario: Illegal character

- GIVEN the input is `87c{RD~>` (contains `{`, codepoint 123, outside the range)
- WHEN `ASCII85Decode` is invoked
- THEN the decoder MUST call `p_error()` and return the original input unchanged

## MODIFIED Requirements

### REQ-001: Array-form `/Filter` SHALL decode in forward chain order

The dispatcher MUST recognise `/ASCII85Decode` and route to the ASCII85Decode helper.

#### Scenario: ASCII85 outer + Flate inner

- WHEN an object has `/Filter [/ASCII85Decode /FlateDecode]` and `_stream` is `ASCII85Encode(gzcompress("BT...ET"))`
- THEN `get_stream(false)` MUST return `"BT...ET"` byte-for-byte

### REQ-002: Array-form `/Filter` SHALL encode in reverse chain order

The dispatcher MUST recognise `/ASCII85Decode` on the encode path and route to the ASCII85Encode helper.

#### Scenario: Two-filter encode round-trip with ASCII85

- WHEN `set_stream($P, false)` is called on `/Filter [/ASCII85Decode /FlateDecode]`, then `get_stream(false)` is called
- THEN the value returned by `get_stream(false)` MUST equal `$P`
