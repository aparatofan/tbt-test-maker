# TBT Test Maker 0.11.0: The switch from QSM

**Where things stand (11 Dec 2026, live):** 0.10.1 has imported **169** QSM quizzes into Test Maker as published tests. Mariusz **ignored all 48** that needed a look; he'll rebuild them when he gets to those lessons. **28** can't be imported (surveys, flashcards, matching). The map `tbttm_qsm_map` knows which QSM quiz became which test.

This release puts the new tests in the lessons and prepares the site for QSM's removal:

1. **Swap:** in published content, every QSM shortcode or block for an **imported** quiz becomes `[tbt_test test="…"]`. There's a backup and Undo.
2. **Redirect:** each imported quiz's old QSM page (`qsm_url` in the map) sends a 301 to the new test.
3. **Quiet leftovers** (Mariusz, 11 Dec): QSM shortcodes for quizzes that weren't swapped (ignored or can't import) **show nothing** once QSM is deactivated. They stay in the content, so Mariusz can find them when he rebuilds those quizzes.

Then Mariusz deactivates QSM and its add-ons. He deletes them a few weeks later.

Repo `aparatofan/tbt-test-maker`, from `main` at **0.10.1**. For the swap, backup and Divi handling, copy the pattern of the Flashcards glossary move (`aparatofan/flashcards` 2.4.0 / 2.4.1: `_tbt_fc_wdt_backup`, the shortcode swap, `$wpdb->update`, `clean_post_cache()`, `_et_pb_old_content`). Read it; don't reinvent it.

---

## Decisions (locked)

| Topic | Decision |
|---|---|
| What is swapped | In `post_content` of published and draft `post`, `page` and `et_pb_layout` items (not revisions, not `qsm_quiz`): `[qsm quiz=N]` and `[mlw_quizmaster quiz=N]` (quoted or not, other attributes ignored), and the block `<!-- wp:qsm/quiz {"quizID":N…} /-->` (and its closing form, if QSM's block has one). Only when quiz N is **imported** in the map. |
| Replacement | `[tbt_test test="{slug}"]` of the imported test. **Split quizzes** (none today, but the map allows it) become two shortcodes, one after the other. |
| `[qsm_link id=N]…[/qsm_link]` | Becomes a plain link to the test's student URL, keeping the link text: `<a href="{student url}">text</a>`. Phase 0 counts how many there are; if none, skip. |
| Backup | Before the first change to a post, store its original `post_content` in post meta `_tbttm_qsm_backup`, and its `_et_pb_old_content` (if any) in `_tbttm_qsm_backup_old`. Each is written **once**, never overwritten. |
| Divi | Swap inside `_et_pb_old_content` too, with the same rules, as Flashcards did. |
| How it's written | `$wpdb->update()` on `post_content` plus `clean_post_cache()`, as in Flashcards. No revisions, no `save_post` hooks. |
| Undo | Per post: restore both backups, delete the backup meta. **Undo all** restores every swapped post. |
| Redirect | On `template_redirect` (early), if the request path (no query, trailing slash normalised) equals an imported quiz's `qsm_url`, send a 301 to **the first published post that now holds the test's shortcode**, or else to the test's **student link**. This works whether QSM is active or not. Ignored and can't-import quizzes are not redirected. |
| Quiet leftovers | On `init` at priority 99: if `qsm`, `mlw_quizmaster` or `qsm_link` isn't registered (QSM is off), register it to return `''` (`qsm_link` returns its inner text, unlinked). A `render_block` filter returns `''` for `qsm/quiz` when QSM's block isn't registered. When QSM is active, nothing changes. |
| Where | A second tab on the **Import from QSM** screen: **Import** · **Switch lessons**. |
| Schema | No change. |

---

## Phase 0: read-only, then stop and report

1. Confirm `main` is at **0.10.1**, nothing else in flight, and all checks pass.
2. Read Flashcards 2.4.0/2.4.1's swap, backup and `_et_pb_old_content` code, and say what you'll reuse.
3. From QSM's source: the exact shortcode attributes (`quiz`, `id`?), `qsm_link`'s form, and the `qsm/quiz` block's markup.
4. **SQL for Mariusz** (Claude runs it): counts of published and draft posts by type holding each form (`[qsm `, `[mlw_quizmaster `, `[qsm_link `, `wp:qsm/quiz`), and how many of them hold an **imported** quiz vs only ignored or can't-import quizzes. Also whether any quiz shortcode sits in `_et_pb_old_content` only.
5. Report and stop only if something contradicts the decisions.

---

## Task 1: The swapper (`includes/class-tbttm-qsm-switch.php`)

- `find( string $content ): array`: every QSM shortcode or block in the text, with `{ form, quiz_id, match, offset }`.
- `swap( string $content, array $map ): array{content, swapped:int[], left:int[]}`: replaces imported quizzes, and lists quiz IDs left as they are (ignored or can't import).
- `posts(): array`: posts holding any QSM form, each with `{ id, title, type, status, edit_link, view_link, quizzes:[{id, title, state: imported|ignored|cant, test_slug?}], swapped: bool }`. `swapped` = the backup meta exists.
- `switch_post( int $id )` / `undo_post( int $id )`, as in **Decisions**.

Plain-PHP helpers for `find()` and `swap()`, so `tests/test-qsm-switch.php` runs standalone.

## Task 2: Redirects and quiet leftovers (`includes/class-tbttm-qsm-legacy.php`)

These are always loaded, so they keep working after QSM is gone. Read the map once per request, and only when the path could match: compare against a cached list of `qsm_url` paths, stored in a transient and refreshed when the map changes.

## Task 3: REST (`tbttm/v1/qsm/…`)

`GET /switch/posts` · `POST /switch/posts/{id}` · `POST /switch/posts/{id}/undo` · `POST /switch/undo-all`. `manage_options` and nonce, as in 0.10.0.

## Task 4: The **Switch lessons** tab

1. Summary: "160 posts use QSM: 140 can switch · 20 only have ignored or can't-import quizzes · 0 switched." (Real numbers.)
2. Table: **Post** (title linked to view, type, status) · **Quizzes** (each with its state: "→ test *culture_clash*", "ignored", "can't import") · **Status** (Ready / Switched / Nothing to switch) · **Actions** (**Switch** / **Undo**, and **Edit** linking to the post).
3. **Switch all (140)**: confirm ("Swap QSM quizzes in 140 posts for the new tests? Each post can be undone."), then one post at a time with progress and **Stop**, as Import all ready works.
4. **Undo all**: confirm first.
5. Footer: "After switching, deactivate QSM and its add-ons in Plugins. Lessons whose quiz wasn't imported then show nothing in its place until you rebuild it."

## Task 5: Tests

`tests/test-qsm-switch.php`:
- each form, quoted and unquoted
- an imported quiz swapped, and an ignored one left
- two quizzes in one post
- a split quiz → two shortcodes
- `qsm_link` → anchor with its text
- a block
- text that only looks similar (`[qsm_result …]`, `quiz=12` vs `quiz=1`) left alone

## Finish

`TBTTM_VERSION` → `0.11.0`. `CLAUDE.md`: Start here → `docs/SPEC-0.11.0.md`, and note that the legacy class must stay after QSM is removed. Run all checks. Feature branch and PR, then stop.

---

## Acceptance (live)

- [ ] **Switch lessons** counts match Phase 0. Lessons with only ignored quizzes show "Nothing to switch".
- [ ] Switch one lesson by hand: it shows the Test Maker test, and Undo brings QSM back exactly (compare the post in the Divi builder).
- [ ] **Switch all** finishes with no failures.
- [ ] A swapped lesson's old QSM quiz URL redirects (301) to the lesson.
- [ ] Deactivate QSM and its add-ons. Then:
  - swapped lessons still work
  - a lesson with an ignored quiz shows no shortcode text
  - old QSM URLs still redirect
  - no PHP warnings
- [ ] Hard refresh shows `?ver=0.11.0`.

## After this release (Mariusz)

- Keep QSM deactivated for a few weeks, then delete QSM and its add-ons. Their tables can stay; the importer still reads them if needed.
- Rebuild ignored quizzes as you reach their lessons, then replace the leftover `[qsm quiz=N]` in the lesson by hand.
