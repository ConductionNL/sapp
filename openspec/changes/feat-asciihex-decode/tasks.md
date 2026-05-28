## 1. Pre-flight

- [ ] 1.1 Confirm `feat-filter-chain-dispatch` (upstream-PR #05) is merged into `work/text-replacement` before starting — it's a hard dependency
- [ ] 1.2 Branch off `work/text-replacement` as `feat/asciihex-decode`
- [ ] 1.3 Re-read PDF 1.7 §7.4.2 and confirm decoder rules (whitespace + odd-length + EOD + alphabet)

## 2. Decode helper

- [ ] 2.1 Add `protected static function ASCIIHexDecode($_stream, $params)` in `src/PDFObject.php`, modelled on the existing `FlateDecode` static helper
- [ ] 2.2 Implement the decode state machine: accept hex digits + whitespace, terminate at `>`, pad odd trailing nibble with `0`, fail-safe on illegal characters via `p_error()` + return raw input

## 3. Encode helper

- [ ] 3.1 Add `protected static function ASCIIHexEncode($_stream, $params)` — emit uppercase hex pairs, line-wrap at 80 columns, terminate with `>`
- [ ] 3.2 Handle the empty-input edge case (emit just `>`)

## 4. Chain-dispatch integration

- [ ] 4.1 Add a `case '/ASCIIHexDecode'` arm to `apply_filter_chain_decode` (introduced in upstream-PR #05) routing to `self::ASCIIHexDecode(...)`
- [ ] 4.2 Add the symmetric arm in `apply_filter_chain_encode` routing to `self::ASCIIHexEncode(...)`

## 5. Tests / verification

- [ ] 5.1 Add a round-trip fixture in `examples/poc-filter-roundtrip-asciihex.php`: random 1024-byte buffer → encode → decode → assert byte-for-byte equality
- [ ] 5.2 Verify the existing `examples/poc-replace-text.php` still exits 0 (FlateDecode-only path unchanged)
- [ ] 5.3 Add a chain test exercising `[/ASCIIHexDecode /FlateDecode]` end-to-end (encode plaintext → assert decoded matches)
- [ ] 5.4 Add a negative test asserting `p_error` on an illegal-character input and stream-unchanged behaviour

## 6. Upstream-PR draft

- [ ] 6.1 Update `docs/upstream-prs/01-asciihex-decode/proposal.md` with the spec REQ references
- [ ] 6.2 Update `docs/upstream-prs/01-asciihex-decode/design.md` with D1–D5 decision log
- [ ] 6.3 Update `docs/upstream-prs/01-asciihex-decode/tasks.md` with the implementation summary
- [ ] 6.4 Leave `Posted at: <pending>` placeholder

## 7. Quality gate

- [ ] 7.1 PHP 7.4 compatibility check (no typed properties, no enums, no readonly)
- [ ] 7.2 No new composer dependencies
- [ ] 7.3 snake_case method discipline (`ASCIIHexDecode` / `ASCIIHexEncode` follow upstream's PascalCase-on-filter-names + snake_case-on-utility-method convention; verify against `FlateDecode`)

## 8. Commit + PR

- [ ] 8.1 Commit on `feat/asciihex-decode`
- [ ] 8.2 Open PR `feat/asciihex-decode → work/text-replacement`
