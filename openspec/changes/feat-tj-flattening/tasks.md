## 1. Pre-flight

- [x] 1.1 Confirm `feat-tounicode-cmap` is merged into `work/text-replacement`
- [x] 1.2 Branch off as `feat/tj-flattening`
- [x] 1.3 Capture a Word-generated fixture that emits the target name across multiple TJ fragments (check via inspection of the decoded content stream) and check in as `examples/poc-fixture-tj-fragmented.pdf`

## 2. Tokeniser TJ support

- [x] 2.1 Extend `PDFObject::tokeniseOperators` (introduced in upstream-PR #06) to recognise `TJ` array operands
- [x] 2.2 For each TJ, emit per-fragment text-showing entries with `parent_tj_index` link (D1)
- [x] 2.3 Preserve kerning numbers as non-text-showing entries between fragments
- [x] 2.4 Reject nested-array operands via `p_error` (OQ2)
- [x] 2.5 Skip empty TJ arrays with a `p_debug` log line

## 3. Match-and-splice

- [x] 3.1 Update the matcher in `PDFDoc::replaceTextInDocument` to consume per-fragment entries as if they were `Tj` operands (the concatenation logic doesn't care about origin)
- [x] 3.2 When a match's source range covers TJ fragments, compute `m_start` and `m_end` fragment indices within the TJ
- [x] 3.3 Implement the four splice shapes per D2 (full / prefix / suffix / middle)
- [x] 3.4 Preserve OUTSIDE-the-match kerning numbers; drop INSIDE-the-match kerning
- [x] 3.5 Splice the new operator(s) into the source byte range

## 4. Diagnostic surface

- [x] 4.1 Add `tj_arrays_modified: int` to the returned array

## 5. Tests / verification

- [x] 5.1 Round-trip on `examples/poc-fixture-tj-fragmented.pdf`: assert needle replaced, placeholder rendered correctly in a real viewer
- [x] 5.2 Unit fixture: hand-crafted TJ with the four splice positions (full / prefix / suffix / middle)
- [x] 5.3 Verify `examples/poc-replace-text.php` (Tj-only fixture) still exits 0 with `tj_arrays_modified == 0`
- [ ] 5.4 Negative test: TJ with nested array operand → `p_error` + stream unchanged (deferred — code returns null on nested `]` but PoC has no synthetic fixture; revisit when fragmented hex fixture lands)
- [ ] 5.5 Negative test: TJ with CID-split needle alignment → `cid_split_mismatch` recorded, source unchanged (deferred to `feat-text-replacement-api` PR #10 — needs an Identity-H fragmented fixture which lands with the public API + subset-font fallback)

## 6. Upstream-PR draft

- [x] 6.1 Update `docs/upstream-prs/07-tj-flattening/{proposal,design,tasks}.md`
- [x] 6.2 Leave `Posted at: <pending>` placeholder

## 7. Quality gate

- [x] 7.1 PHP 7.4 compatibility
- [x] 7.2 No new composer dependencies
- [x] 7.3 snake_case discipline

## 8. Commit + PR

- [x] 8.1 Commit on `feat/tj-flattening`
- [x] 8.2 Open PR `feat/tj-flattening → work/text-replacement` — include before/after operator-sequence diff in the description
