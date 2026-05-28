## 1. Pre-flight

- [ ] 1.1 Confirm `feat-filter-chain-dispatch` is merged into `work/text-replacement`
- [ ] 1.2 Branch off as `feat/ascii85-decode`
- [ ] 1.3 Re-read PDF 1.7 §7.4.3 — confirm `z` shortcut + EOD + partial-group padding semantics

## 2. Decode helper

- [ ] 2.1 Add `protected static function ASCII85Decode($_stream, $params)` in `src/PDFObject.php`
- [ ] 2.2 Strip whitespace, optionally strip leading `<~` (OQ1 — Adobe-tolerant)
- [ ] 2.3 Process `z` shortcut as 4 zero bytes
- [ ] 2.4 Process 5-char groups as base-85 integers, big-endian to 4 bytes
- [ ] 2.5 Handle trailing partial group with `u` padding
- [ ] 2.6 Fail-safe on illegal characters via `p_error()`

## 3. Encode helper

- [ ] 3.1 Add `protected static function ASCII85Encode($_stream, $params)`
- [ ] 3.2 Walk input 4 bytes at a time; emit `z` for aligned 4-zero-byte groups (D3)
- [ ] 3.3 Emit standard 5-char groups otherwise
- [ ] 3.4 Handle trailing partial group (pad with `\x00` bytes, emit only `k+1` chars where `k` is the partial length)
- [ ] 3.5 Emit trailing `~>` EOD marker

## 4. Chain-dispatch integration

- [ ] 4.1 Add `case '/ASCII85Decode'` arms in both `apply_filter_chain_decode` and `apply_filter_chain_encode`

## 5. Tests / verification

- [ ] 5.1 Round-trip fixture `examples/poc-filter-roundtrip-ascii85.php`: 1024-byte buffer including 4-zero-byte runs (exercises `z` shortcut)
- [ ] 5.2 Verify `examples/poc-replace-text.php` still exits 0
- [ ] 5.3 Negative test: illegal character → `p_error` + unchanged
- [ ] 5.4 Chain test `[/ASCII85Decode /FlateDecode]` round-trip
- [ ] 5.5 Adobe-tolerance test: input with leading `<~` decodes correctly

## 6. Upstream-PR draft

- [ ] 6.1 Update `docs/upstream-prs/03-ascii85-decode/{proposal,design,tasks}.md`
- [ ] 6.2 Leave `Posted at: <pending>` placeholder

## 7. Quality gate

- [ ] 7.1 PHP 7.4 compatibility; verify int is 32-bit-or-wider on target platform
- [ ] 7.2 No new composer dependencies
- [ ] 7.3 snake_case discipline

## 8. Commit + PR

- [ ] 8.1 Commit on `feat/ascii85-decode`
- [ ] 8.2 Open PR `feat/ascii85-decode → work/text-replacement`
