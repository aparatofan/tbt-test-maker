# TBT Test Maker 0.10.1: QSM import, two fixes found live

From `main` at **0.10.0**. On 11 Dec 2026, Claude imported QSM quizzes 31 and 3 live and took both tests. Scoring is right (9/10 each, as answered), and gap answers ignore capital letters. Two things need fixing before **Import all ready**.

## 1. Typed question numbers show twice

QSM authors typed the number into the question text: `1. I can hear my neighbours…`. Test Maker numbers questions itself, so the result screen shows **"1. 1. I can hear…"**.

- Live count: **1621 of 2254** questions in the 167 ready quizzes, in **97** quizzes (91 of them numbered throughout).
- **Fix:** in `TBTTM_QSM_Convert`, after `plain()`, remove one leading number from a question body: `^\s*\d{1,3}\s*[.)]\s+`. Only the question body, not answers, and only at the very start.
  - Example: `12) Steve couldn't [contain] his anger.` → `Steve couldn't [contain] his anger.`
  - Example: `1990 was a good year.` stays as it is (no `.` or `)` right after the number).
- Tests: a body with `1. `, `12) `, ` 3 . ` and `1990 was` (unchanged), plus a gap body whose number is followed by a gap.

## 2. A test deleted in Test Maker still counts as imported

Imports that have been taken can't be undone, by design. So the way to redo one is to delete the test in Test Maker. The map entry stays, though, and the quiz then can't be imported again.

- **Fix:** when reading `tbttm_qsm_map`, an entry whose test (or, for a split quiz, every test) no longer exists counts as **not imported**. It is removed from the map on the next list load, and the quiz shows Ready or Needs a look again. If only one test of a split quiz is gone, the entry stays, with a note: "One of the two tests was deleted."
- Tests: delete the test, then list → the quiz is Ready again, and importing it works.

## Finish
`TBTTM_VERSION` → `0.10.1`. `TBTTM_DB_VERSION` stays `1.1`. Run all checks plus `tests/test-qsm.php`. Feature branch and PR, then stop.

## Acceptance (live)
- [ ] Preview of quiz 3 (*Metaphors and Idioms - part 1*): question 1 reads "I can hear my neighbours…", with no "1.".
- [ ] Delete test 8 (the imported quiz 3) in Test Maker. On the import screen, quiz 3 is Ready again. Import it, and the result screen shows single numbers.
- [ ] Hard refresh shows `?ver=0.10.1`.
