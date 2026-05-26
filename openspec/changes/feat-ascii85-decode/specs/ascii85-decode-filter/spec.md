## ADDED Requirements

### Requirement: ASCII85Decode SHALL decode per PDF 1.7 §7.4.3

The decoder MUST interpret 5-character groups in the range `!..u` (codepoints 33..117) as base-85 integers, emit 4 bytes per group in big-endian order, recognise the single-character shortcut `z` as 4 zero bytes, terminate at the `~>` EOD marker, and ignore whitespace anywhere.

#### Scenario: Standard 5-char group decode

- **WHEN** the input is `87cURD]i,"Ebo80~>` (encoding `"Hello world!"`)
- **THEN** the decoder MUST return `Hello world!`

#### Scenario: `z` shortcut

- **WHEN** the input is `z~>`
- **THEN** the decoder MUST return `\x00\x00\x00\x00` (4 zero bytes)

#### Scenario: Whitespace ignored

- **WHEN** the input is `87cURD\n]i,"E\tbo80~>`
- **THEN** the decoder MUST return `Hello world!` (whitespace stripped)

#### Scenario: Trailing partial group

- **WHEN** the input is `87cURDZ~>` (5-char group + 2-char trailing group = 4 bytes + 1 byte)
- **THEN** the decoder MUST return the appropriate 5-byte string per §7.4.3 padding rules

### Requirement: ASCII85Encode SHALL produce round-trip-compatible output

The encoder MUST emit 5 ASCII chars per 4 input bytes, use the `z` shortcut for aligned 4-zero-byte groups, terminate with `~>`, and handle trailing partial groups by padding with `u` and emitting only the relevant prefix.

#### Scenario: Basic encode

- **WHEN** the input is the string `Hello world!`
- **THEN** the encoder MUST return a stream ending in `~>` that round-trips to the input

#### Scenario: Aligned zero run uses `z`

- **WHEN** the input is `\x00\x00\x00\x00` (4 zero bytes)
- **THEN** the encoder MUST return `z~>`

#### Scenario: Empty input

- **WHEN** the input is the empty string
- **THEN** the encoder MUST return `~>` (EOD only)

### Requirement: ASCII85Decode round-trip MUST be lossless

For any input byte string `$P`, `ASCII85Decode(ASCII85Encode($P, null), null)` MUST equal `$P` byte-for-byte.

#### Scenario: Binary round-trip

- **WHEN** the input is `random_bytes(1024)`
- **THEN** the round-trip MUST equal the input byte-for-byte

### Requirement: ASCII85Decode SHALL fail safely on illegal characters

Characters outside `!..u` plus `z` plus whitespace plus the EOD bytes `~>` MUST cause the decoder to call `p_error()` and return the raw input unchanged.

#### Scenario: Illegal character

- **WHEN** the input is `87c{RD~>` (contains `{`, codepoint 123, outside the range)
- **THEN** the decoder MUST call `p_error()` and return the original input unchanged

## MODIFIED Requirements

### Requirement: Array-form `/Filter` SHALL decode in forward chain order

The dispatcher MUST recognise `/ASCII85Decode` and route to the ASCII85Decode helper.

#### Scenario: ASCII85 outer + Flate inner

- **WHEN** an object has `/Filter [/ASCII85Decode /FlateDecode]` and `_stream` is `ASCII85Encode(gzcompress("BT...ET"))`
- **THEN** `get_stream(false)` MUST return `"BT...ET"` byte-for-byte

### Requirement: Array-form `/Filter` SHALL encode in reverse chain order

The dispatcher MUST recognise `/ASCII85Decode` on the encode path and route to the ASCII85Encode helper.

#### Scenario: Two-filter encode round-trip with ASCII85

- **WHEN** `set_stream($P, false)` is called on `/Filter [/ASCII85Decode /FlateDecode]`, then `get_stream(false)` is called
- **THEN** the value returned by `get_stream(false)` MUST equal `$P`
