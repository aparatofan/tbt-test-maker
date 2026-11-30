# TBT Test Maker 0.8.0 — "Approve and share" like Drill

Mariusz's decision (30 Nov 2026): every TBT teacher tool's last builder stage looks and behaves like Translation Drill's **Approve and share**. The full rules are in **`TBT-Approve-and-Share-STANDARD.md`** (pasted alongside this spec). The reference code is `aparatofan/translation-drill` 1.9.1: clone it read-only.

Today Test Maker has a **save bar outside the stages** (messages left; Save draft + Publish test/Save changes pushed right), then a separate **Stage 4 "Share"**. There is no Preview and no Back to draft. This release merges the two into one Stage 4 **Approve and share** built to the standard. No schema change (`TBTTM_DB_VERSION` stays `1.0`).

## Phase 0 — read-only (stop and report)

1. Confirm `main` is 0.7.0 with nothing else in flight. **Hard stop** if not.
2. Read Drill 1.9.1's Stage 4 (markup, `refreshApprove()`, `save()`, CSS). Read Test Maker's `render()` save bar, `shareHtml()`, `shareBodyHtml()`, `anotherHtml()` and the matching CSS.
3. Answer these and **stop**:
   - a. Does the student page show a **draft** test to its author? If not, what is the smallest change that lets the author (only) open it, so Preview works for drafts?
   - b. Does the save endpoint accept `status: draft` for a **published** test (needed for Back to draft)? Do attempts/results survive it?
   - c. Which buttons in Test Maker CSS give Drill's **ghost** pill and **ghost + fill** pill? List any that are missing.
   - d. Is the library row's SHARE panel built from `shareBodyHtml()`? (It will then take the new look too. That is fine.)

## Tasks

1. **One Stage 4 card**, `stageHead( 4, 'Approve and share', <state line> )`, holding the following in this order:
   - the action row: **Save draft** (ghost, drafts only) · **Preview as a student** (ghost `<a>`, new tab, once the test has a URL) · **Approve and publish** / **Save changes** (primary) · **Back to draft** (text link, live only)
   - the status line (green, `role="status"`)
   - the share panel (live + URL only)
2. **Remove** the save bar and the old "Share" stage. Errors that went into the save bar's error note now go into a `tbttm-note--error` placed **at the top of the Stage 4 card**, scrolled into view. (The builder has no separate error box today. Report if one exists.)
3. **State line** (standard §2.2): `Not saved yet.` / `Draft — students cannot open it yet.` / `Published — students with the link can take the test.`
4. **Status line** texts per standard §2.5. Replace "Published. Share it with your students below." and "Changes saved.".
5. **Back to draft:** confirm `Move this test back to drafts? Students will no longer be able to open it.`, then save as draft (per Phase 0 b).
6. **Share panel** per standard §2.6: the QR on the left (keep the token colours); on the right, Student link + **Copy link** (ghost) + **Open** (ghost + fill) and the help line:
   - login: `Students must be logged in to TBT to open it. The link stays the same when you edit the test later.`
   - open access: `Anyone with the link can take the test — no login needed. The link stays the same when you edit the test later.`
   
   Below that, the **Put it in a lesson** field (standard §5) with **Copy shortcode**. When no student page is configured, keep today's note, inside the panel.
7. **Copy link** shows `Copied!` for 1.6s, then the original label.
8. **First publish** scrolls the share panel into view (`smooth`, `center`).
9. **Create another test** stays centred below the card, now shown only when published + URL.
10. **CSS:** port Drill's rules for this stage with the `tbttm-` prefix (standard §3 values). Remove the dead `.tbttm-savebar` rules.
11. Add `docs/APPROVE-AND-SHARE-STANDARD.md` (copy of the standard) and the `CLAUDE.md` line "The last builder stage follows docs/APPROVE-AND-SHARE-STANDARD.md; Drill is the reference."
12. `TBTTM_VERSION` and header → `0.8.0`; `CLAUDE.md` "Start here" → `docs/SPEC-0.8.0.md`.

## Validation

```bash
for f in tbt-test-maker.php includes/*.php; do php -l "$f"; done
node --check assets/js/teacher.js
```

## Acceptance (live)

- [ ] New test: Stage 4 "Approve and share", "Not saved yet.", **Save draft · APPROVE AND PUBLISH**. No save bar anywhere else on the page.
- [ ] Save draft → "Draft saved."; **Preview as a student** opens the draft for me.
- [ ] Approve and publish → buttons **Preview as a student · SAVE CHANGES · Back to draft**; QR + Student link + Copy link + Open; Put it in a lesson under it; scrolls into view; **Create another test** below the card.
- [ ] Back to draft → confirm → share panel and Create another hide; old results are still there.
- [ ] An error (e.g. no title) appears at the top of Stage 4, not hidden off screen.
- [ ] Side by side with a Drill, the sections match apart from the nouns and the shortcode field.
- [ ] Hard refresh shows `?ver=0.8.0`.

## Phase 0 decisions (Mariusz, 30 Nov 2026)

1. **Preview for drafts:** the builder gets an owner-only `preview_url`; `url` stays empty for drafts. Full play on a draft (START as a practice run that saves no attempt) was sized: it needs a scoring path without an attempt plus questions sent to a draft page, so it is not a one-check change. 0.8.0 ships the start-screen-only preview; full play is a follow-up.
2. **Button names:** the old transparent `--ghost` becomes `--plain` everywhere (Open, ← Back to tests, Stay, Cancel, Answers, Add answer). Drill's `--ghost`, `--ghost --fill` and primary pill are ported under Drill's names. The primary pill (uppercase, action shadow) applies to every `.tbttm-btn--primary`.
3. **Unpublished tests:** the library shows the attempt count and Results for a draft that has attempts. In-progress attempts are left alone: a student who started can finish.
4. **Other findings follow the standard:** "Copied!", "Students must be logged in to TBT to open it.", one column at 920px. Builder errors go in a `tbttm-note--error` at the top of the Stage 4 card; the Stage 1 image note stays where it is.
