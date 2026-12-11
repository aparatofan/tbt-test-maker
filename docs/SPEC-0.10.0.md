# TBT Test Maker 0.10.0 — Import from QSM

Mariusz's decision (11 Dec 2026): move every QSM quiz into Test Maker automatically, then remove QSM from the site. About 200 quizzes are too many to rebuild by hand. **Old QSM results are not moved.** Test Maker starts with no results for imported tests.

The move takes two releases:

- **0.10.0 (this spec): the importer.** It converts QSM quizzes into Test Maker tests. It doesn't touch lessons or QSM.
- **0.11.0 (next spec): the switch.** It swaps QSM shortcodes in lessons for `[tbt_test test="…"]` and redirects old QSM quiz URLs. Then Mariusz deactivates QSM and later deletes it.

The importer only **reads** QSM's tables. It never writes to them, so it also works with QSM deactivated, as long as the tables are still in the database.

Repo: `aparatofan/tbt-test-maker`, from `main` at **0.9.0**. QSM's source for reference: the public repo `QuizandSurveyMaster/quiz_master_next`. Clone it with `--depth 1` and read it only.

There's no prototype. This is a wp-admin tool for one admin, built from standard WordPress admin markup (`wrap`, `widefat striped`, `button`, `notice`). It follows the house rules for wording and layout.

---

## Decisions (locked)

| Topic | Decision |
|---|---|
| Where it lives | A new wp-admin screen, **Import from QSM**, next to **Test Maker Settings** (under TBT Hub when `TBT_HUB_SLUG` is defined, otherwise under Settings). Capability `manage_options`. |
| What is read | QSM quizzes that aren't deleted (`{prefix}mlw_quizzes`), with their questions that aren't deleted (`{prefix}mlw_questions`), in QSM's question order. No QSM results, leaderboard, categories, hints, comments or points. |
| How a test is written | Only through Test Maker's own code: `TBTTM_Validator` and then `TBTTM_DB::insert_test()`. The importer never writes SQL to Test Maker's tables. |
| Owner | The admin who runs the import. |
| Status | A quiz that converts **cleanly** passes `validate()` and is imported as **published**. A quiz that **needs a look** can be imported as a **draft** through `sanitise()`, listing what to fix. Publishing doesn't show it to anyone until 0.11.0 puts the shortcode in a lesson. |
| Kind | All questions multiple choice → `choice`. All fill in the blank → `gap`. Text/HTML sections don't count. **Mixed** (Mariusz, 11 Dec): the kind with more questions wins, and the other kind's questions are left out, each listed in `info` ("Question 3, multiple choice, left out"). It isn't a note, so a quiz can still be Ready. The one exception is a quiz whose smaller kind has **more than 5 questions** (today only quiz 17, *how to be happy in English*: 99 + 74). It is imported as **two tests**, "… (multiple choice)" and "… (fill in the gaps)", both in the map under the same QSM ID (`test_id` becomes `test_ids: [int, int]` for that entry only; readers accept both forms). |
| Not a test | Mariusz (11 Dec): **only multiple choice and fill-in-the-gaps tests are imported.** A quiz with no multiple choice or fill-in-the-blank question is shown as **Can't import** ("A survey, flashcards or matching: not a test"). It has no Import button and doesn't count as to do. That covers today's 31 surveys, flashcard and matching quizzes and the 12 empty quizzes. They stay in QSM untouched. |
| Which questions | **QSM's page list decides.** Phase 0 found that every quiz has `quiz_settings → pages` and 328 questions are on no page, so students never see them. The reader takes questions in page order and skips any question on no page, without a note. With no `pages` list, it uses `question_order`, then `question_id`. |
| Correct answer by points | 165 quizzes are graded by points. When no answer in a multiple choice question has the correct flag, the answer with the highest points above 0 is the correct one. If two or more share it, or none is above 0, the question needs a look. |
| More than 6 answers | Mariusz (11 Dec): needs a look ("Question 5 has 9 answers; Test Maker takes up to 6"). He fixes these himself. `OPTIONS_MAX` stays 6. |
| Settings | **Title** = QSM quiz name. **Introduction** = QSM's text before the quiz, as plain text. **Pass mark** = QSM's passing percentage if one is set, else none. **Who can take it** = logged in if QSM requires login, otherwise open. **Certificate** = on if QSM's certificate is on for the quiz. **Feedback** = `now` if QSM shows the right answer after each question, otherwise `end`. **Bulls** = the site default. **Class**, **lesson** and **email result** stay empty or off. Phase 0 says where QSM keeps each of these. A setting QSM doesn't have keeps Test Maker's default. |
| Text | Question and answer text becomes plain text: tags removed, `<br>` and `</p>` turned into line breaks, entities decoded, white space collapsed. Formatting (bold, italics, links) is lost. |
| Remembering imports | One option, `tbttm_qsm_map` (autoload **no**): `{ "<qsm_id>": { "test_id": int, "imported_at": "Y-m-d H:i:s", "status": "imported" \| "ignored", "qsm_url": "/path/" } }`. `qsm_url` is the path of the QSM quiz's own page (the `qsm_quiz` post linked through its `quiz_id` meta), stored for 0.11.0's redirects. The keys are a data contract. |
| No double import | A quiz in the map can't be imported again until its import is undone. |
| Undo | Deletes the Test Maker test and its map entry, but only if the test has **no attempts** and hasn't been **saved since the import** (`updated_at` = `imported_at`). Otherwise it refuses: "This test has been changed or taken since the import. Delete it in Test Maker if you really want to." For a split quiz, both tests must pass the check, and both are deleted together. |
| Ignore | Any quiz can be marked **Ignore** (old copies, tests of QSM itself). Ignored quizzes leave the to-do counts. **Show again** brings one back. |
| Schema | No change. `TBTTM_DB_VERSION` stays `1.1`. |

### Converting questions

QSM's type numbers below are a guide. Phase 0 confirms them from QSM's source.

| QSM question | Becomes | Needs a look when… |
|---|---|---|
| Multiple choice (vertical, horizontal, drop-down) | `choice`. Body = question text. Options = the answers in order. `correct` = the answer marked correct. | no answer or more than one is marked correct · fewer than 2 or more than 6 answers · an answer is longer than 300 characters |
| Fill in the blank (type 14, and the add-on's text type `fill-in-the-blank` if Phase 0 confirms it is stored the same way) (`%BLANK%` in the text) | `gap`. Each `%BLANK%` is replaced, in order, by `[answers]`. **As many answers as blanks:** one answer per blank, in order. **One blank, several answers:** all are accepted, `[a\|b\|c]`. An answer that is only `-`, `–` or `—` becomes `[-\|x\|0]`, as in 0.9.0. | answers and blanks don't match in any of these ways · an answer holds `[`, `]` or `\|` · more than 6 accepted answers in one gap · an answer longer than 100 characters · no `%BLANK%` in the text |
| Text/HTML section (an information block, not a question) | Left out. | Never. A note says "1 information block left out". |
| Any other type (multiple response, short answer, paragraph, number, date…) | Left out. | Always: "Question 7 is a type Test Maker doesn't have (Multiple response)." |
| Any question or answer with `<img`, `<iframe`, `<audio`, `<video` or `[audio`/`[video` | Converted as text. | Always: "Question 4 had a picture." Test Maker questions are text only. |

A quiz also needs a look when it has **no questions** left after conversion, **more than 200** questions, a question over Test Maker's length limits (`BODY_MAX` 2000 for multiple choice, `TBTTM_Gaps::BODY_MAX` 6000 for gaps), or QSM's **case-sensitive** setting on a fill-in-the-blank question. In that last case the note reads "QSM checked capital letters here; Test Maker doesn't." Test Maker's own `TBTTM_Validator::problem()` messages are added as they are.

---

## Phase 0 — read-only, then stop and report

**Status (11 Dec 2026):** Claude ran the queries in step 3 in phpMyAdmin, and Mariusz made the decisions in step 6. The numbers are in `docs/PHASE0-0.10.0-RESULTS.md` (the project file `TBT-Test-Maker-0.10.0-Phase0-RESULTS.md`), and the decisions are now in **Decisions** above. Steps 2, 4 and 5 still need doing from the code. In step 2, also confirm:
- what QSM types 15, 18 and the text type `fill-in-the-blank` are (probably from the active add-on `qsm-advance-question`)
- the exact shape of `quiz_settings → pages`
- how the certificate add-on stores "on" for a quiz
- the points field in `answer_array`

Report, and stop only if something contradicts the decisions.

1. Confirm `main` is at **0.9.0** with nothing else in flight, and the checks in `CLAUDE.md` pass. **Hard stop** if not.
2. **QSM's data, from its source.** Report, with file and function:
   - the columns of `mlw_quizzes` and `mlw_questions` that this spec needs
   - every `question_type_new` value and its name
   - how `answer_array` is stored (a serialized list of `[text, points, correct]`?)
   - where the question text is: `question_name`, or `question_settings` → `question_title`, and which one QSM shows
   - how fill in the blank matches answers to blanks (in order, or any order), and where its case-sensitive setting is
   - where the text before the quiz, pass percentage, "require login", "show correct answer after each question", certificate on/off and featured image are kept
   - how a quiz is linked to its `qsm_quiz` post
   
   Note anything this spec assumes that is wrong.
3. **SQL for Mariusz.** Write the queries he runs in phpMyAdmin (database `serwer135893_bluetree`, prefix `wp_`), each with the shape of result you expect:
   - **a.** Quizzes: total, deleted, not deleted.
   - **b.** Questions by type, counting both questions and quizzes, for quizzes that aren't deleted.
   - **c.** How many quizzes are all multiple choice, all fill in the blank, **mixed**, or have no questions. List the mixed ones: ID, name, question count by type.
   - **d.** How many quizzes and questions have a picture or media (see the table above).
   - **e.** How many fill-in-the-blank questions have more than one `%BLANK%`, and how many have a different number of blanks than answers.
   - **f.** How many multiple choice questions have no correct answer, or more than one.
   - **g.** Where the quizzes are used: published `post`, `page` and other posts whose `post_content` contains `[qsm `, `[mlw_quizmaster ` or `[qsm_link `, by post type. Also how many quizzes appear in **no** published post.
   
   **Hard stop** until Mariusz pastes the results.
4. Report how a Test Maker test is created in code today (the REST save → `TBTTM_Validator::validate()`/`sanitise()` → `TBTTM_DB::insert_test()`), and what `validate()` returns when it refuses. The importer reuses exactly this path.
5. Report how `class-tbttm-settings.php` registers its menu, so the new screen sits next to it.
6. **Propose** what happens to the mixed quizzes from 3c, with the numbers: for example, split one quiz into two tests ("… (multiple choice)" and "… (fill in the gaps)"), or import as a draft with the minority questions left out and listed. Mariusz decides.

**Stop and report.** Don't edit anything until Mariusz answers.

---

## Task 1 — The converter (`includes/class-tbttm-qsm-convert.php`)

`TBTTM_QSM_Convert`: plain PHP with no WordPress function, like `TBTTM_Gaps`, so `tests/test-qsm.php` runs standalone. Pass in the WordPress helpers it needs, such as an entity decoder, or write them in plain PHP.

- `convert( array $quiz, array $questions ): array` takes the QSM quiz row and its question rows, with `answer_array` and `question_settings` already unserialized. It returns:
  ```
  [ 'payload' => <the array a REST save sends: kind, title, intro, pass_mark, access, feedback, certificate, bulls: null, questions[]>,
    'notes'   => [ "Question 4 had a picture.", … ],   // needs a look
    'info'    => [ "1 information block left out", … ], // shown, but doesn't block
    'counts'  => [ 'questions' => n, 'left_out' => n ] ]
  ```
  `bulls: null` means "use the site default". Task 3 fills it in.
- `plain( string $html ): string` turns HTML into text as described under **Text**.
- `gap_body( string $text, array $answers ): array{body:string, note:string}` implements the fill-in-the-blank rules.
- Mixed quizzes, "not a test", page order and points: as in **Decisions**. A split quiz returns two payloads (`payloads[]`). Every other quiz returns one.
- Introduction: QSM's default "Welcome to your %QUIZ_NAME%" becomes empty. Any other `%VARIABLE%` is removed, with an info line.
- Certificate: on only if QSM's certificate setting is actually enabled for the quiz (Phase 0), not just because the key exists.

## Task 2 — The reader (`includes/class-tbttm-qsm.php`)

`TBTTM_QSM`: read-only, through `$wpdb->prepare()`.

- `available(): bool`: both QSM tables exist (`SHOW TABLES LIKE`).
- `quizzes(): array`: every quiz that isn't deleted, with its question count by type, and how many published posts use it (Phase 0 3g's search, by quiz ID). This is one pass for the whole list, not one query per quiz.
- `quiz( int $id ): ?array`: one quiz and its questions, unserialized with `unserialize( $s, array( 'allowed_classes' => false ) )`. A value that won't unserialize becomes an empty array plus a note.
- `qsm_url( int $id ): string`: the path of the quiz's `qsm_quiz` post, or `''`.
- `map()` / `save_map()`: the `tbttm_qsm_map` option.

## Task 3 — Import, undo, ignore (`includes/class-tbttm-qsm-import.php`)

- `import( int $qsm_id, int $user_id ): array|WP_Error`:
  1. Refuse if the quiz is already in the map.
  2. Run `quiz()` → `convert()`, and set `bulls` to `TBTTM_Settings::default_bulls()`.
  3. With no notes, run `validate()`. If it passes, insert as **published**. If it refuses, add its problems to the notes and go on to step 4.
  4. With notes, `sanitise()` and insert as **draft**.
  5. Write the map entry (`test_id`, `imported_at` = the test's `created_at`, `status`, `qsm_url`).
  
  Return `{ test_id, status, notes, edit_url }`.
- `undo( int $qsm_id )`: as in **Decisions**.
- `ignore( int $qsm_id, bool $on )`: sets or clears `status: ignored`. An imported quiz can't be ignored.

## Task 4 — REST (`tbt-test-maker/v1/qsm/…`)

Every route: `permission_callback` → `current_user_can( 'manage_options' )`, nonce `wp_rest`.

| Route | Does |
|---|---|
| `GET /qsm/quizzes` | The list: id, title, question counts, kind (`choice` / `gap` / `mixed` / `empty`), used-in count, map status, `notes` and `info` from a dry-run `convert()`, and the test's edit link if imported. |
| `GET /qsm/quizzes/{id}/preview` | The converted questions as Test Maker will store them, with the answer key, plus notes. |
| `POST /qsm/quizzes/{id}/import` | Task 3 `import()`. |
| `POST /qsm/quizzes/{id}/undo` | Task 3 `undo()`. |
| `POST /qsm/quizzes/{id}/ignore` `{on: bool}` | Task 3 `ignore()`. |

Bulk import is the screen calling `import` one quiz at a time, so no request can time out and one bad quiz never stops the rest.

## Task 5 — The screen (`assets/js/qsm-import.js`, `assets/css/qsm-import.css`)

Loaded only on this admin page. Vanilla JS. Standard admin markup, with no colour values of its own.

1. **No QSM tables:** a notice: "There are no QSM tables in this database, so there is nothing to import."
2. **Summary line:** "245 QSM quizzes: 170 ready · 32 need a look · 0 imported · 0 ignored · 43 can't import." (Real numbers.)
3. **Filters**, as links: All · Ready · Needs a look · Imported · Ignored · Can't import. Plus a search box on the title. The default view is **All** without the Can't import rows.
4. **Table** `widefat striped`, columns: **QSM ID · Title · Questions** (e.g. `12 · fill in the gaps`) **· Used in** (`3 lessons`, or `—`) **· Status · Actions**.
   - Ready: status "Ready". Actions: **Preview · Import · Ignore**.
   - Needs a look: status "Needs a look", with the notes under it (small text, one per line). Actions: **Preview · Import as draft · Ignore**.
   - Imported: "Imported, published" or "Imported, draft" with **Open in Test Maker**. Actions: **Undo**.
   - Ignored: "Ignored". Actions: **Show again**.
   - Can't import: "Can't import: a survey, flashcards or matching" (or "no questions"). No actions.
   - A split quiz (17) shows "Imports as 2 tests" under its status. Once imported, it shows both **Open in Test Maker** links.
5. **Preview** opens a row under the quiz: its settings in one line (kind, pass mark, who can take it, certificate, feedback), then the questions as Test Maker shows them in Teacher Mode, with the right answer marked. Gaps appear as blue chips, as in the builder's answer key. Info lines and notes go under it.
6. **Import all ready (150)** above the table. It confirms first: "Import 150 quizzes as published tests? Nothing changes in your lessons until the next step." Then it imports one at a time, with a progress line ("Importing 37 of 150…") and **Stop**. Each row updates as it finishes. A failure is shown on its row and the run goes on.
7. A footer line: "Importing doesn't change your lessons or QSM. The next release swaps the quizzes in your lessons."

## Task 6 — Tests (`tests/test-qsm.php`)

Plain PHP fixtures, no WordPress:

- A multiple choice question with HTML, `&amp;`, `&#8217;` and `<br>` gives clean text and the right `correct` index.
- No correct answer, two correct answers and 7 answers each give their note.
- One blank with three answers gives `[a|b|c]`. Two blanks with two answers gives one per blank in order. Two blanks with three answers gives the note.
- An answer `–` gives `[-|x|0]`. An answer with `|` gives the note.
- `<img` in a question gives "had a picture". A text/HTML section gives an info line, not a note.
- An unknown type gives its note with the type's name.
- A quiz with only text/HTML sections gives "no questions".
- Mixed quiz with 1 multiple choice and 12 gaps → one `gap` test and an info line, no note. A quiz with 99 + 74 → two payloads.
- A quiz with only Polar, type 15 or type 18 questions → "not a test". A quiz with no questions → "not a test" (no questions).
- Page order: questions follow `pages`, and a question on no page is left out. With no `pages`, `question_order` decides.
- Points: no correct flag, highest points 2 → that answer is correct. Two answers share the top points → note.
- 9 answers → the "takes up to 6" note.
- Introduction "Welcome to your %QUIZ_NAME%" → empty.
- Settings: pass percentage, login, feedback and certificate map as in **Decisions**. Missing settings keep the defaults.

## Task 7 — Finish

1. `TBTTM_VERSION` and the plugin header → `0.10.0`. `TBTTM_DB_VERSION` stays `1.1`.
2. `CLAUDE.md`:
   - "Start here" → `docs/SPEC-0.10.0.md`.
   - Under Architecture, add: "The QSM importer only reads QSM's tables and writes tests only through `TBTTM_Validator` and `TBTTM_DB::insert_test()`. `tbttm_qsm_map` remembers what was imported."
   - Add `tests/test-qsm.php` to Validation.
3. Run every check in `CLAUDE.md`, plus `php tests/test-qsm.php`.
4. Feature branch and PR, then stop. Never merge, never push to `main`, and never run the deploy.

---

## Acceptance (Mariusz, live)

**Before**
- [x] Phase 0 numbers collected and decisions made (11 Dec).

**Counts**
- [ ] The summary line's total is 245, and Can't import shows about 43 quizzes, none of them a multiple choice or fill-in-the-gaps test.
- [ ] Quiz 17 shows "Imports as 2 tests". Quizzes 51, 70, 77, 166 and 168 are Ready as fill-in-the-gaps tests, with the stray question listed as left out.
- [ ] A quiz whose page list hides questions imports only the questions students saw in QSM.

**Screen**
- [ ] **TBT Hub → Import from QSM** opens. The summary line adds up to the number of QSM quizzes from Phase 0 3a.
- [ ] Filters and search work.

**One quiz at a time**
- [ ] Preview a multiple choice quiz and a fill-in-the-blank quiz: the questions, answers and right answers match QSM.
- [ ] Import one ready quiz of each kind. Each opens in Test Maker as a published test with the right kind, title, introduction and settings. Taking it on its student link works, and the score is right.
- [ ] Import a quiz that needs a look as a draft. It opens in the builder, and the notes say what to fix.
- [ ] **Undo** on an untouched import removes the test, and the quiz shows as Ready again. Edit and save another import, then **Undo** refuses with the message.
- [ ] **Ignore** and **Show again** work, and the counts follow.

**All at once**
- [ ] **Import all ready** runs to the end with the progress line, and **Stop** stops it after the current quiz.
- [ ] In Test Maker's library, the number of new tests equals the number imported.

**Nothing else changed**
- [ ] Lessons still show their QSM quizzes, and QSM still works.
- [ ] Older Test Maker tests and their results are unchanged.
- [ ] Hard refresh shows `?ver=0.10.0`. No new PHP warnings in the log.

---

## Next: 0.11.0, the switch (not in this release)

Swap `[qsm quiz=N]`, `[mlw_quizmaster quiz=N]` and `[qsm_link id=N]` in posts for `[tbt_test test="slug"]` from `tbttm_qsm_map`. Keep a backup of the content, handle Divi's `_et_pb_old_content` as the Flashcards glossary move did, and offer Undo. 301-redirect each stored `qsm_url` to the lesson holding the test, or to the test's student link. These redirects keep working after QSM is gone. Then: deactivate QSM, wait a few weeks, delete it.
