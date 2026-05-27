# Design — Filter chaining

## Decisions

### D1. Normalise-then-apply, not switch-in-place

The current dispatch hard-codes `switch ($this->_value['Filter'])` and only handles single-name `PDFValueType` inputs. We don't extend the switch with array-cases — that'd be brittle. Instead:

1. **Normalise** the `/Filter` entry into an ordered list of filter-name strings.
2. **Normalise** the `/DecodeParms` entry into a parallel list of param dicts.
3. **Walk** the list, dispatching each filter through `decodeOne()`.

This shape works for both single-name and array forms with no per-shape branching in the apply loop.

### D2. Backward-compatibility guarantee

For single-name inputs, the refactored dispatch MUST produce byte-identical output. The simplest proof is that `examples/testdoc.pdf` (FlateDecoded body) re-extracts byte-equal post-refactor. We make this explicit in the spec (REQ-01) and in the PR description.

The `decodeOne()` cases internally are the same code that the old switch had — we're not changing the per-filter behaviour, only the dispatch shape.

### D3. `decodeOne()` as the per-filter dispatch

A simple inner switch on filter name:

```php
protected function decodeOne(string $filter_name, string $data, array $params): string|false {
    switch ($filter_name) {
        case '/FlateDecode':
            return self::FlateDecode(gzuncompress($data), $params);
        case '/LZWDecode':
            return self::LZWDecode($data, $params);
        case '/ASCII85Decode':
            return self::ASCII85Decode($data);
        case '/ASCIIHexDecode':
            return self::ASCIIHexDecode($data);
        case '/RunLengthDecode':
            return self::RunLengthDecode($data);
        case '/Crypt':
            return p_error('encrypted streams are not supported');
        default:
            return p_error('unknown filter: ' . $filter_name);
    }
}
```

Image-only filters (`/DCTDecode`, `/CCITTFaxDecode`, `/JBIG2Decode`, `/JPXDecode`) intentionally fall through to `p_error`. They're not relevant to the text-content-stream use case; if a PDF object includes them, the consumer should detect that and skip (image objects are out of scope for the text-replacement use case anyway).

### D4. Parameter alignment with the filter array

PDF 1.7 §7.4.1 says: when `/Filter` is an array, `/DecodeParms` (when present) is also an array of dictionaries, parallel-indexed. A filter without parameters has a corresponding `null` entry in the `/DecodeParms` array.

The normaliser must:

- Recognise `PDFValueList` as the array form.
- Recognise `null` entries within and substitute an empty dict.
- Pad short `/DecodeParms` arrays to the filter count (rare but spec-permitted).

### D5. Encode path inversion

`set_stream($bytes, false)` runs the filters in REVERSE order on the encode side. If the original `/Filter` was `[/ASCII85Decode /FlateDecode]`, the encoder:

1. FlateDecode-encode the input bytes.
2. ASCII85-encode that result.

This produces the byte stream readable by the matching decode chain.

### D6. No new dispatch abstraction (`FilterRegistry`)

A nicer design would be a `FilterRegistry` mapping names → classes. We don't introduce that here — the dispatch in `decodeOne()` is 7 lines of switch and lives where the rest of the filter logic lives. If the maintainer prefers the registry approach, happy to refactor — flagged in the issue's "Ask" section.

### D7. `Filter` and `DecodeParms` keys access

Currently `$this->_value['Filter']` returns whatever PDFValue-derived type is stored. For the normaliser:

- `PDFValueType` (a single name): wrap in a 1-element array.
- `PDFValueList`: iterate its items.
- Anything else: `p_error("unrecognised /Filter shape")`.

This keeps the type discipline tight and gives a clear error path on malformed PDFs.

## Risks

| Risk | Likelihood | Mitigation |
|------|------------|------------|
| Refactor breaks the single-name FlateDecode path | Low | REQ-01 byte-equivalence check against `examples/testdoc.pdf` |
| `decodeOne` swallows a filter-specific error that the old switch didn't | Low | Every error path runs through `p_error`; behaviour matches the old switch's "unknown compression method" |
| Maintainer prefers the registry abstraction now | Medium | Offer in the issue's "Ask"; defer is fine but documented |
| Parallel-array DecodeParms edge cases (mismatched length, embedded nulls) | Medium | Spec REQ-04 covers normaliser semantics; unit-test all three malformed-input branches |


---

## Implementation note (shipped 2026-05-27 on `feat/filter-chain-dispatch`)

The dispatcher landed on the ConductionNL fork's `work/text-replacement` branch via `feat/filter-chain-dispatch`. Canonical contract lives in `openspec/changes/feat-filter-chain-dispatch/` (proposal, design with decisions D1–D6, spec with REQ-1 through REQ-5, tasks). Method names as shipped (all `protected static` on `PDFObject`):

- `normalise_filter_chain($filterValue): string[]` — coerces `/Filter` (string-form, `PDFValueList` array-form, missing, empty) to a flat array of filter-name strings.
- `normalise_decode_parms_chain($parmsValue, int $chainLength): array` — coerces `/DecodeParms` (single dict, `PDFValueList` of dicts/null, missing) to a fixed-length positional array; trailing missing entries → `null`.
- `build_flate_params($parmsForThisFilter): array` — papers over the optional `/DecodeParms` entries with PDF 1.7 default values (Columns=0, Predictor=1, BitsPerComponent=8, Colors=1) for the existing `FlateDecode` static helper.
- `apply_filter_chain_decode($bytes, array $filters, array $params): string|false` — applies filters in FORWARD order (REQ-1). Unknown filter name → `p_error()` + return `false` (REQ-5).
- `apply_filter_chain_encode($bytes, array $filters, array $params): string|false` — applies filters in REVERSE order (REQ-2). Same failure semantics.

`PDFObject::get_stream` / `set_stream` now normalise + delegate to the chain dispatcher when `$raw === false`; they preserve the original `/Filter` shape on write-back (D2) and leave `_stream` + `Length` unchanged on chain failure (D4).

PR `#01`–`#04` (ASCIIHex / RunLength / ASCII85 / LZW) attach to this dispatcher by adding `case` arms inside `apply_filter_chain_decode` / `apply_filter_chain_encode` — no further structural changes needed.

Verification: `examples/poc-filter-chain-roundtrip.php` exits 0 covering all 5 REQs; the existing `examples/poc-replace-text.php` still exits 0 (single-FlateDecode string-form path unchanged).
