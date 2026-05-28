## 1. Pre-flight

- [ ] 1.1 Confirm `feat-filter-chain-dispatch` is merged into `work/text-replacement`
- [ ] 1.2 Branch off as `feat/lzw-decode`
- [ ] 1.3 Re-read PDF 1.7 §7.4.4 + §7.4.4.3 (`EarlyChange`) + §7.4.4.4 (predictor)
- [ ] 1.4 Find or create a reference LZW-encoded fixture decodable by Adobe Reader to lock the EarlyChange behaviour

## 2. Refactor: lift PNG predictor out of FlateDecode

- [ ] 2.1 Add `protected static function applyPngPredictor(string $bytes, array $params)` in `src/PDFObject.php` containing the existing predictor logic
- [ ] 2.2 Update `FlateDecode` to call `applyPngPredictor` instead of inlining the row-filter loop
- [ ] 2.3 Verify `examples/poc-replace-text.php` still exits 0 (predictor path unchanged for FlateDecode callers)

## 3. Bit-stream helpers

- [ ] 3.1 Add `protected static function lzw_read_code(string $stream, int &$bitPos, int $codeWidth): int` — MSB-first variable-width code reader
- [ ] 3.2 Add a symmetric write helper for the encoder

## 4. Decode helper

- [ ] 4.1 Add `protected static function LZWDecode($_stream, $params)`
- [ ] 4.2 Initialise dictionary (256 single-byte entries + reserved 256/257)
- [ ] 4.3 Implement the state machine: clear code, EOD, user codes, KwKwK special case
- [ ] 4.4 Honour `EarlyChange` (default 1; honour 0 if specified) — D5
- [ ] 4.5 Cap dictionary growth at 4096; `p_error` + return raw on overflow — D6
- [ ] 4.6 After LZW decode, call `applyPngPredictor` if `Predictor >= 10`

## 5. Encode helper

- [ ] 5.1 Add `protected static function LZWEncode($_stream, $params)`
- [ ] 5.2 Emit clear code at stream start (OQ2 — Acrobat-compatible)
- [ ] 5.3 Standard LZW encode state machine; emit clear code on dictionary overflow
- [ ] 5.4 Emit EOD code at the end
- [ ] 5.5 Honour `EarlyChange` symmetrically with the decoder

## 6. Chain-dispatch integration

- [ ] 6.1 Add `case '/LZWDecode'` arms in both `apply_filter_chain_decode` and `apply_filter_chain_encode`

## 7. Tests / verification

- [ ] 7.1 Round-trip fixture `examples/poc-filter-roundtrip-lzw.php`: 2048-byte buffer, default params
- [ ] 7.2 Round-trip fixture with `EarlyChange = 0`
- [ ] 7.3 Round-trip fixture with PNG predictor (`Predictor = 12, Columns = 4`)
- [ ] 7.4 Adobe-compat test: decode a reference fixture produced by Adobe Distiller (or Ghostscript with `-sFilter=LZW`) and assert the expected plaintext
- [ ] 7.5 Verify `examples/poc-replace-text.php` still exits 0
- [ ] 7.6 Negative test: dictionary-overflow stream → `p_error` + unchanged input
- [ ] 7.7 Chain test `[/LZWDecode /FlateDecode]` round-trip

## 8. Upstream-PR draft

- [ ] 8.1 Update `docs/upstream-prs/04-lzw-decode/{proposal,design,tasks}.md` — include the predictor-refactor note for reviewers
- [ ] 8.2 Leave `Posted at: <pending>` placeholder

## 9. Quality gate

- [ ] 9.1 PHP 7.4 compatibility — no bitwise operations that depend on 64-bit ints (LZW max code width is 12 bits → safe on 32-bit)
- [ ] 9.2 No new composer dependencies
- [ ] 9.3 snake_case discipline on the bit-stream helpers; PascalCase on filter helper names (matches `FlateDecode`)

## 10. Commit + PR

- [ ] 10.1 Commit on `feat/lzw-decode`
- [ ] 10.2 Open PR `feat/lzw-decode → work/text-replacement` — flag the predictor refactor as a noteworthy review point
