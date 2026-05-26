## ADDED Requirements

### Requirement: LZWDecode SHALL decode per PDF 1.7 §7.4.4

The decoder MUST read variable-width codes (9–12 bits) MSB-first from the input bit stream, maintain a dictionary starting with the 256 single-byte entries plus reserved codes 256 (clear) and 257 (EOD), and emit the dictionary string for each code per the standard LZW state machine.

#### Scenario: Standard LZW round-trip

- **WHEN** the input is a 256-byte buffer encoded by `LZWEncode(...)` with `EarlyChange = 1` (default)
- **THEN** `LZWDecode(...)` MUST return the original 256-byte buffer byte-for-byte

#### Scenario: Clear code resets the dictionary

- **WHEN** the encoded stream contains a clear code (256) mid-stream
- **THEN** the decoder MUST reset the dictionary to its initial 258-entry state and set the code width back to 9 bits before reading the next code

#### Scenario: EOD code halts decoding

- **WHEN** the encoded stream contains the EOD code (257)
- **THEN** the decoder MUST stop and return the output accumulated so far
- **AND** any trailing bits MUST be ignored

#### Scenario: KwKwK special case

- **WHEN** the next code in the bit stream equals the dictionary's next-to-be-assigned index (the case where the dictionary entry doesn't exist yet at lookup time)
- **THEN** the decoder MUST emit `prev_string + first_byte_of_prev_string` per the standard LZW rule

### Requirement: LZWDecode SHALL honour the `EarlyChange` parameter

The decoder MUST honour the `EarlyChange` entry from `/DecodeParms`. Default value is `1` per PDF 1.7 §7.4.4.3 Table 8.

#### Scenario: EarlyChange = 1 (default)

- **WHEN** the dictionary index reaches `2^width - 1` (one less than the full width capacity)
- **THEN** the decoder MUST increase the code width by 1 bit before reading the next code

#### Scenario: EarlyChange = 0

- **WHEN** `/DecodeParms` specifies `EarlyChange = 0` and the dictionary index reaches `2^width` (full width capacity)
- **THEN** the decoder MUST increase the code width by 1 bit before reading the next code

### Requirement: LZWDecode round-trip MUST be lossless

For any input byte string `$P` and any valid `$params`, `LZWDecode(LZWEncode($P, $params), $params)` MUST equal `$P` byte-for-byte.

#### Scenario: Binary round-trip

- **WHEN** the input is `random_bytes(2048)` and `$params` is `null`
- **THEN** the round-trip MUST equal the input byte-for-byte

#### Scenario: Round-trip with EarlyChange = 0

- **WHEN** the input is `random_bytes(2048)` and `$params['EarlyChange']` is `0`
- **THEN** the round-trip MUST equal the input byte-for-byte

### Requirement: LZWDecode SHALL support the PNG predictor scheme

When `/DecodeParms` specifies `Predictor >= 10` (PNG predictors), the decoder MUST apply the same PNG row-filter algorithm used by `FlateDecode`, parameterised by `Colors`, `BitsPerComponent`, and `Columns`.

#### Scenario: PNG predictor unchanged from FlateDecode

- **WHEN** `LZWDecode` is invoked with `Predictor = 12` and the same `Colors` / `BitsPerComponent` / `Columns` parameters as a `FlateDecode` call
- **THEN** the predictor output MUST match `FlateDecode`'s output byte-for-byte for an equivalent decompressed stream

### Requirement: LZWDecode SHALL fail safely on dictionary overflow

If the bit stream demands codes beyond the 4096-entry dictionary limit without an intervening clear code, the decoder MUST call `p_error()` and MUST return the raw input bytes unchanged.

#### Scenario: Dictionary overflow

- **WHEN** the input is a synthetic LZW stream crafted to produce more than 4096 distinct codes without a clear code
- **THEN** the decoder MUST call `p_error()`
- **AND** MUST return the original input bytes unchanged

## MODIFIED Requirements

### Requirement: Array-form `/Filter` SHALL decode in forward chain order

The dispatcher MUST recognise `/LZWDecode` as a valid filter name and route to the LZWDecode helper, propagating `/DecodeParms` per the positional rule from `feat-filter-chain-dispatch`.

#### Scenario: LZW with PNG predictor

- **WHEN** an object has `/Filter /LZWDecode` and `/DecodeParms <</Predictor 12 /Columns 4>>`
- **THEN** `get_stream(false)` MUST apply LZW decode followed by PNG predictor inversion

#### Scenario: LZW outer + Flate inner chain

- **WHEN** an object has `/Filter [/LZWDecode /FlateDecode]`
- **THEN** the chain decode MUST apply LZW first, then Flate

### Requirement: Array-form `/Filter` SHALL encode in reverse chain order

The dispatcher MUST recognise `/LZWDecode` on the encode path and route to the LZWEncode helper.

#### Scenario: LZW-only encode round-trip

- **WHEN** `set_stream($P, false)` is called on `/Filter /LZWDecode`, then `get_stream(false)` is called
- **THEN** the value returned by `get_stream(false)` MUST equal `$P`
