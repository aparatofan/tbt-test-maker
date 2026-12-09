# TBT Test Maker 0.9.0 — The test type comes first, and the importer follows it

Mariusz's decision (9 Dec 2026): a teacher says **what kind of test** they are building before anything else: **Multiple choice** or **Fill in the gaps**. Every question in the test is that kind. The importer then shows only the layout for that kind, with its own template, so the next import is quick.

Today the type is chosen **per question** (a switch on each open question), and the importer takes both kinds in one paste. That is why Mariusz's paste of 20 article sentences (`"… on ___ increase.",the`) failed: the importer read each row as multiple choice with one answer. In 0.9.0, a fill-in-the-gaps test also reads that layout, with `___` where the gap is and the answer in the next column.

The look is fixed by the approved prototype **`docs/prototypes/test-type.html`** (Mariusz adds it to the repo from the project file `TBT-Test-Maker-0.9.0-PROTOTYPE.html`). Where this spec and the prototype disagree, the spec wins. Where the spec is silent, the prototype decides.

Out of scope: the student page, Teacher Mode, Results, the certificate and the email. They already work per question and do not change. The same goes for the QSM importer, AI generation, a word bank, and direct `.xlsx` upload.

---

## Decisions (locked)

| Topic | Decision |
|---|---|
| Where the type lives | New column `kind` on `{prefix}tbttm_tests`: `choice` or `gap`, default `choice`. This is a real schema change, so `TBTTM_DB_VERSION` becomes **`1.1`**. Question rows keep their own `type`, unchanged. |
| Choosing it | A **new** test opens on one card, **What kind of test?**, with two option cards. The stages appear only after a choice. An existing test never shows the chooser. |
| Changing it | Stage 1's first field, **Type of test**, is a two-option segment. It can be changed only while the test has **no questions**. Otherwise it is disabled, with the hint "To change the type, delete the questions first." |
| Questions | Every question takes the test's kind. The per-question type switch is removed. **Add question** adds one of the test's kind. |
| Importer | One layout per kind. A **multiple choice** test keeps today's layout and template, and its hint drops the gap sentence. A **fill in the gaps** test shows two layouts, each with its own **Copy template**: **Answers in brackets** and **Blanks and answers**. |
| "No word" answers | In the blanks layout, an answer cell holding only `-`, `–` or `—` becomes the gap `[-\|x\|0]`, so a student may type -, x or 0. In the brackets layout, the teacher writes `[-\|x\|0]` directly, as the template shows. |
| Server | The server trusts the test's `kind`, not a question's `type` from the client. On save, each question is sanitised as the test's kind. |
| Library | A card's meta line names the kind before the count: `Fill in the gaps · 20 questions`. |

---

## Phase 0 — read-only (stop and report)

1. Confirm `main` is at **0.8.0** with nothing else in flight, and that the checks in `CLAUDE.md` pass. **Hard stop** if not.
2. **Mixed tests.** Give the SQL Mariusz can run in phpMyAdmin, and its expected shape: the number of tests whose questions are all `choice`, all `gap`, **mixed**, and with no questions. **Hard stop** and wait for Mariusz's numbers. If any test is mixed, list it (id, title, owner, status) and propose what happens to it. Do not continue until he decides.
3. List every place that reads or writes the question `type` on the teacher side, with file and function: `mkq()`, `questionHtml()` (the type segment), the `addq` handler, the type-change handler, `problems()`, `payload()`/`basePayload()`, `countLine()`/`pointsOf()`, the importer (`importerHtml()`, the `imp-*` handlers, `TEMPLATE`), `TBTTM_Validator::sanitise_question()`, `TBTTM_DB::save…`, `duplicate_test()`, `TBTTM_Rest::test_payload()`, and the library row in `class-tbttm-teacher.php`.
4. Report how the builder knows it is a **new** test (`CFG.newUrl`, no id), and where the stages are first drawn, so the chooser can sit in front of them.
5. Report how `tests/test-parse.js` loads `parse.js`, so the new `kind` argument can be tested the same way.
6. Report anything that contradicts this spec.

**Stop and report.** Wait for Mariusz's go.

---

## Task 1 — Schema and migration

1. `class-tbttm-db.php`: add `kind varchar(10) NOT NULL DEFAULT 'choice',` to the `tests` table, after `status`. The `dbDelta` rules apply as for the other columns.
2. `TBTTM_DB_VERSION` → `1.1` in `tbt-test-maker.php`.
3. In the version-check upgrade (the `plugins_loaded` path, because FTP deploys never fire activation), after `dbDelta`, run once: set `kind = 'gap'` for every test that has at least one question and whose questions are **all** `type = 'gap'`. Every other test stays `choice`. Handle mixed tests as Mariusz decided in Phase 0.
4. Read `kind` everywhere a test row is read. An empty or unknown value reads as `choice`.

## Task 2 — Server

1. **Validator.** `kind` is read from the save payload (`gap`, otherwise `choice`). `sanitise_question()` takes the kind and **ignores** the question's own `type` from the client. A `gap` test sanitises every question as a gap question, and a `choice` test sanitises every question as multiple choice. The problem messages are as today.
2. **Changing kind.** A save may change `kind` only when the stored test has no questions, or the payload's questions all sanitise cleanly as the new kind. Otherwise the save fails with: "Delete the questions before changing the type of test."
3. **Payload.** `test_payload()` returns `kind`. `duplicate_test()` copies it.
4. **Library row.** Put the kind before the count: `Multiple choice · 12 questions` / `Fill in the gaps · 20 questions`. Use one `<span>`, the existing separator, and translatable strings.
5. Extend `tests/test-validator.php`:
   - a `gap` test whose payload question says `choice` is stored as gap
   - a `choice` test with a `[…]` in a question keeps it as text
   - a kind change with stored questions is refused
   - a kind change on an empty test is accepted
   - a payload with no `kind` reads as `choice`

## Task 3 — The builder

Follow the prototype.

1. **Chooser (new test only).** One stage card, without a number:
   - Title: **What kind of test?**
   - Supporting line: "Every question in the test will be this kind. You can still change it while the test has no questions."
   - Two option cards side by side, each a single `<button>` with the title, one line and a small example (Roboto Slab):
     - **Multiple choice**: "Students pick the right answer from two to six."
     - **Fill in the gaps**: "Students type the missing words into a sentence, a dialogue or a paragraph."
   
   A click sets `kind`, draws the stages and moves focus to the Title field. Nothing is saved until the teacher saves, as today. **← All tests** stays above the card.
2. **Stage 1, first field: Type of test.**
   - A `tbttm-seg` radiogroup: Multiple choice / Fill in the gaps.
   - Hint: "Every question in the test is this kind." When the test has questions, both radios are disabled and the hint reads "To change the type, delete the questions first."
   - Switching while the test is empty closes the importer if it is open, so it redraws for the new kind.
3. **Introduction placeholder** for a gap test: "e.g. Write a, an or the. If no word is needed, write –." A choice test keeps today's placeholder.
4. **Questions.**
   - Remove the type segment from an open question.
   - `mkq()` and **Add question** use the test's kind.
   - Remove the "takes the type of the question before it" logic and its comment.
   - The empty count line reads "No questions yet. Add one, or import rows from Excel." The line with questions is unchanged.
5. **Save payload** sends `kind`.
6. Remove the CSS and handlers that only served the per-question type switch. List them in the PR.

## Task 4 — The importer

### `parse.js`

`readRows( text, kind )`: `kind` is `'choice'` or `'gap'`. When it is missing, it reads as `'choice'`. The header row (first cell `question`) is skipped, as today.

**`kind === 'choice'`.** Rows are read exactly as today, with one change. A row whose first cell holds a `[…]` and whose other cells are empty gives the problem "A fill-in-the-gaps row. This test is multiple choice." Drop the comma fallback into a gap row.

**`kind === 'gap'`.** Each row gives `{ row, type: 'gap', text, gaps, problem }`. `text` is always the body in **bracket form**, ready to store. Trailing empty cells are ignored. A **blank** is a run of two or more underscores (`/_{2,}/`).

| The row | Result |
|---|---|
| First cell has `[…]`, no blanks, no other cells | `text` = the first cell; the problem is Task 1 (0.5.0)'s gap problem, as today |
| First cell has blanks, no `[…]`; one answer cell per blank, in order, none empty | Each blank is replaced by `[answer]`. An answer may hold alternatives separated by `\|`. An answer that is only `-`, `–` or `—` becomes `[-\|x\|0]`. Then the usual gap problems apply. |
| Blanks, and the number of filled answer cells differs from the number of blanks | "2 blanks, 1 answer" (counts and singular/plural from the row) |
| An answer cell holds `[` or `]` | "An answer has a bracket" |
| Both blanks and `[…]` | "Use brackets or blanks, not both" |
| `[…]` and extra cells | "Only the question column, please" |
| Neither | "No gap yet" |

The comma fallback (a sentence with commas read whole) stays for gap tests, but only when the row has **no blanks**. Quoted cells and tabs from Excel need no fallback.

Export `readRows` with the new argument. `gaps` and `gapIssue` are unchanged.

### `teacher.js`

1. `TEMPLATE` becomes `TEMPLATES = { choice, brackets, blanks }`. The values are in the prototype:
   - `brackets`: `question` + `I couldn't agree [more].` / `I [don't|do not] mind at all.` / `I know this song by [-|x|0] heart.` / `It took me ages to [figure] it [out].`
   - `blanks`: `question, answer, answer_2` + `Tom has decided to go on ___ diet. | a` / `I know this song by ___ heart. | -` / `It took me ages to ___ it ___. | figure | out`
2. **Step 1, choice test:** label "1. Use this layout". The hint is today's text without its last sentence ("For fill in the gaps, …"). Then the template table and **Copy template**, as today.
3. **Step 1, gap test:** label "1. Use one of these layouts". Two columns, each with a small heading, a hint, the template table and its own **Copy template** button (`data-tpl="brackets"` / `"blanks"`):
   - **Answers in brackets**: "One sentence per row, question column only. Put each answer in square brackets. Two accepted answers: [don't|do not]. A whole paragraph can go in one cell (Alt+Enter for a new line)."
   - **Blanks and answers**: "Put ___ where the gap is and the answer in the next column. Two gaps, two answer columns. Write - when no word is needed: students can type -, x or 0."
   
   Under both columns: "Copy a template, then paste it into an empty Excel sheet." The button that was clicked reads **Template copied**. Copying uses the existing TSV code.
4. **Step 3, gap test:** the table columns are **Row · Question · Gaps · Check**. A good row shows the answer key (blue chips) and `1 gap` / `3 gaps`. A bad row shows the row's text as typed and the problem. A choice test keeps today's five columns.
5. **"No rows found"** text by kind:
   - gap: "Paste at least one sentence with an answer in square brackets, or with ___ and an answer."
   - choice: "Paste at least one row with a question, two answers and the correct letter."
6. **Add N questions** creates questions of the test's kind. A gap question's body is the row's `text`, already in bracket form.
7. The two layout columns sit side by side and stack below 900 px, as in the prototype.

### Tests

Extend `tests/test-parse.js`:
- Mariusz's real paste. Use the 20 rows in `question,answer` CSV form with quotes, a header and `-` answers: 20 gap rows, 1 gap each. The `-` rows have the gap `["-","x","0"]`.
- The same rows tab-separated, as Excel copies them.
- Two blanks with two answers. Two blanks with one answer gives "2 blanks, 1 answer".
- Answer alternatives in a cell: `a|an`.
- Both brackets and blanks gives the problem.
- A paragraph in one quoted cell with three blanks and three answers.
- A bracket row in a choice import gives the "This test is multiple choice." problem.
- `readRows( text )` with no kind behaves as `'choice'`.

## Task 5 — Finish

1. `TBTTM_VERSION` and the plugin header → `0.9.0`. `TBTTM_DB_VERSION` → `1.1`.
2. `CLAUDE.md`:
   - "Start here" → `docs/SPEC-0.9.0.md`.
   - Under Architecture, add: "A test has one kind (`choice` or `gap`), stored on the test. The server sanitises every question as the test's kind."
   - Add `docs/SPEC-0.9.0.md` (this file).
3. Validation, as in `CLAUDE.md`:
   ```bash
   for f in tbt-test-maker.php includes/*.php; do php -l "$f"; done
   for f in assets/js/*.js; do node --check "$f"; done
   php tests/test-gaps.php && php tests/test-validator.php && php tests/test-results.php
   php tests/test-certificate.php && php tests/test-finish.php && php tests/test-answer-key.php
   node tests/test-parse.js
   ```
4. Work on a feature branch and open a PR, then stop. Never merge, never push to `main`, and never run the deploy.

---

## Acceptance (Mariusz, live)

**Migration**
- [ ] After deploy, the library shows `Fill in the gaps · N questions` on every gap test and `Multiple choice · N questions` on the others. In phpMyAdmin, `tbttm_db_version` is `1.1`.

**New test**
- [ ] **New test** shows only **What kind of test?** with two cards. No stages yet.
- [ ] **Fill in the gaps** shows the stages. **Type of test** shows Fill in the gaps, and the Introduction placeholder mentions "write –".
- [ ] With no questions, switching to Multiple choice works. After adding a question, both options are disabled and the hint says to delete the questions first.

**Import, gap test**
- [ ] Step 1 shows the two layouts side by side, each with **Copy template**. A copied template pastes into Excel as clean columns.
- [ ] Mariusz's 20 article rows, pasted exactly as in the screenshot (`question,answer` + `"…___…",the`), show **20 questions ready**, 1 gap each. The `-` rows show the chips `- or x or 0`.
- [ ] The same rows copied straight from Excel (tabs) give the same result.
- [ ] Taking the test: typing `-`, `x` or `0` in a no-article gap is right, and typing `the` there is wrong.
- [ ] A row with two blanks and one answer shows "2 blanks, 1 answer" and is left out.

**Import, choice test**
- [ ] Step 1 is the familiar single layout, without the gap sentence. A bracket-only row shows "This test is multiple choice."

**Unchanged**
- [ ] An old gap test and an old multiple choice test open, edit, save and run as before, and their results are unchanged.
- [ ] Duplicate keeps the kind.
- [ ] Hard refresh shows `?ver=0.9.0`.
