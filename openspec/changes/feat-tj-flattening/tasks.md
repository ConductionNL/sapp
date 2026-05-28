## 1. Pre-flight

- [ ] 1.1 Confirm `feat-tounicode-cmap` is merged into `work/text-replacement`
- [ ] 1.2 Branch off as `feat/tj-flattening`
- [ ] 1.3 Capture a Word-generated fixture that emits the target name across multiple TJ fragments (check via inspection of the decoded content stream) and check in as `examples/poc-fixture-tj-fragmented.pdf`

## 2. Tokeniser TJ support

- [ ] 2.1 Extend `PDFObject::tokeniseOperators` (introduced in upstream-PR #06) to recognise `TJ` array operands
- [ ] 2.2 For each TJ, emit per-fragment text-showing entries with `parent_tj_index` link (D1)
- [ ] 2.3 Preserve kerning numbers as non-text-showing entries between fragments
- [ ] 2.4 Reject nested-array operands via `p_error` (OQ2)
- [ ] 2.5 Skip empty TJ arrays with a `p_debug` log line

## 3. Match-and-splice

- [ ] 3.1 Update the matcher in `PDFDoc::replaceTextInDocument` to consume per-fragment entries as if they were `Tj` operands (the concatenation logic doesn't care about origin)
- [ ] 3.2 When a match's source range covers TJ fragments, compute `m_start` and `m_end` fragment indices within the TJ
- [ ] 3.3 Implement the four splice shapes per D2 (full / prefix / suffix / middle)
- [ ] 3.4 Preserve OUTSIDE-the-match kerning numbers; drop INSIDE-the-match kerning
- [ ] 3.5 Splice the new operator(s) into the source byte range

## 4. Diagnostic surface

- [ ] 4.1 Add `tj_arrays_modified: int` to the returned array

## 5. Tests / verification

- [ ] 5.1 Round-trip on `examples/poc-fixture-tj-fragmented.pdf`: assert needle replaced, placeholder rendered correctly in a real viewer
- [ ] 5.2 Unit fixture: hand-crafted TJ with the four splice positions (full / prefix / suffix / middle)
- [ ] 5.3 Verify `examples/poc-replace-text.php` (Tj-only fixture) still exits 0 with `tj_arrays_modified == 0`
- [ ] 5.4 Negative test: TJ with nested array operand → `p_error` + stream unchanged
- [ ] 5.5 Negative test: TJ with CID-split needle alignment → `cid_split_mismatch` recorded, source unchanged

## 6. Upstream-PR draft

- [ ] 6.1 Update `docs/upstream-prs/07-tj-flattening/{proposal,design,tasks}.md`
- [ ] 6.2 Leave `Posted at: <pending>` placeholder

## 7. Quality gate

- [ ] 7.1 PHP 7.4 compatibility
- [ ] 7.2 No new composer dependencies
- [ ] 7.3 snake_case discipline

## 8. Commit + PR

- [ ] 8.1 Commit on `feat/tj-flattening`
- [ ] 8.2 Open PR `feat/tj-flattening → work/text-replacement` — include before/after operator-sequence diff in the description
