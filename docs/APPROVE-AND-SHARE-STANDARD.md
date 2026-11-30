# TBT standard — the "Approve and share" stage

**Status:** locked 30 Nov 2026 (Mariusz). **Applies to:** every TBT teacher tool with a builder, current and future: Translation Drill, Fill, Test Maker, Drag & Drop, Swipe, Matching Game, and any new tool.
**Reference implementation:** Translation Drill **1.9.1** (`aparatofan/translation-drill`, `main`). When this document and Drill's shipped code disagree, Drill's code wins; report the difference so this document can be fixed.

- Markup: `includes/class-tbtd-teacher.php`, the `data-stage="4"` section and the `another-row` div after it.
- Behaviour: `assets/js/teacher.js`, `refreshApprove()`, `save()`, `copyText()`, `drawQr()` and the button handlers after `save()`.
- Styles: `assets/css/teacher.css`, the "Approve and share" block, `.tbtd-another-row`, the stage-card rules and the 920px breakpoint.

Why: the teacher should find the same buttons in the same places in every tool, without hunting for them.

---

## 1. Where it sits

- The **last stage** of the builder, in its own stage card, styled like the tool's other stage cards.
- Nothing else in that card. No save bar outside the stages, no Save button in an earlier stage, no separate "Share" stage after it.
- **Create another &lt;noun&gt;** sits **below the card, centred, outside it**. Starting the next item ends the whole flow, not this stage.

## 2. Layout, top to bottom

```
┌──────────────────────────────────────────────────────────────────────┐
│ N  APPROVE AND SHARE                                                 │  heading
│ Published — students with the link can practise.                    │  state line
│                                                                      │
│ [tool warnings, if any]                                              │  optional
│                                                                      │
│ (Save draft) (Preview as a student) [APPROVE AND PUBLISH] Back to draft  action row
│ Published. Share the link or the QR code with your students.         │  status line
│ ──────────────────────────────────────────────────────────────────── │  divider
│ ┌────────┐  Student link                                             │
│ │   QR   │  [https://…?x=slug             ] (Copy link) (Open)       │  share panel
│ │        │  Students must be logged in … The link stays the same …   │
│ └────────┘  [Put it in a lesson — optional, see §5]                  │
└──────────────────────────────────────────────────────────────────────┘
                     [ CREATE ANOTHER <NOUN> ]                            below the card
```

### 2.1 Heading
- Text: **Approve and share**, the same in every tool.
- The number follows the tool's own stage-heading pattern, so every stage on one page looks the same. Drill shows a bold blue number (`<b>4</b>`). A tool whose other stages read "Stage 2." keeps that form for now ("Stage 3. Approve and share"). If that tool's stage headings are reworked later, they all move to Drill's form together.

### 2.2 State line
Under the heading, in the stage-subtitle style (17px, ink-soft). Exactly one of:

| State | Text |
|---|---|
| Never saved | `Not saved yet.` |
| Draft | `Draft — students cannot open it yet.` |
| Published | `Published — students with the link can <verb>.` (*practise* / *play* / *take the test* / *do the exercise*) |

### 2.3 Warnings (optional)
A tool-specific list of things to check before publishing, using Drill's `.tbtd-warnings` look: amber panel with a 4px left border. Each item is a link button that jumps to the problem. A blocking item uses maroon text. Leave it out if the tool has no warnings.

### 2.4 Action row — fixed order, fixed styles
One flex row, left-aligned, gap 12px, wrapping. The DOM order is always this. Visibility depends on the state:

| # | Control | Style | Never saved | Draft | Published |
|---|---|---|---|---|---|
| 1 | **Save draft** | ghost pill (`--ghost`) | shown | shown | **hidden** |
| 2 | **Preview as a student** (`<a>`, new tab) | ghost pill | hidden | shown (once there is a URL) | shown |
| 3 | **Approve and publish** → **Save changes** | primary pill (uppercase, blue, action shadow) | "Approve and publish" | "Approve and publish" | "Save changes" (saves and stays published) |
| 4 | **Back to draft** | text link button (`--linkbtn`, underlined, blue, 15px 600) | hidden | hidden | shown |

- **Back to draft** asks first: `Move this <noun> back to drafts? Students will no longer be able to open it.` Then it saves as a draft.
- While a save runs, buttons 1–4 are disabled.
- Publishing is refused with the reason (shown in the builder's error box) when the item is not ready. Each tool keeps its own readiness rules.

### 2.5 Status line
Directly under the action row: `role="status" aria-live="polite"`, 15px, weight 600, green, `min-height: 1.5em` (so the page does not jump).

| After | Text |
|---|---|
| During a save | `Saving…` |
| Save draft | `Draft saved.` |
| First publish | `Published. Share the link or the QR code with your students.` |
| Save changes (already live) | `Saved. Students see the changes straight away.` |
| Back to draft | `Draft saved.` |

Errors never go in the status line. They go in the builder's error box.

### 2.6 Share panel
Shown **only when the item is published and has a URL**. Hidden otherwise, including right after Back to draft.

- Divider: 2px top border in `line-soft`, with 24px margin-top and 24px padding-top.
- Two-column grid (`auto | minmax(0,1fr)`, gap 32px, vertically centred).
- **Left, QR code:** a 216×216 white box with a 3px blue border, 16px radius and the md shadow, holding a 176×176 QR code (qrcodejs, dark `#0E2A4F`, light `#FFFFFF`, correct level M). It is drawn in the browser, with no request to an outside server.
- **Right:**
  - Label `Student link` (Roboto Slab, 15px, 600, ink).
  - Link row (flex, gap 12px, wrapping):
    - read-only input in the mono face (14px, white, `flex: 1 1 260px`)
    - **Copy link** (ghost pill). For 1.6s after a click its text reads `Copied!`, then goes back. Use the clipboard API, with a hidden textarea + `execCommand('copy')` as the fallback.
    - **Open** (ghost pill **filled blue**, `--ghost --fill`, new tab)
  - Help line (15px, ink-soft): `<access sentence> The link stays the same when you edit the <noun> later.` The access sentence must be true for the tool:
    - Login required: `Students must be logged in to TBT to open it.`
    - Open link: `Anyone with the link can <verb> — no login needed.`
- On first publish, scroll the share panel into view (`smooth`, `center`).
- At ≤920px the grid becomes one column, with the QR code above the link (`justify-items: start`).

### 2.7 Create another &lt;noun&gt;
- A primary pill `<a>` to the tool's "new" URL, inside a flex row centred under the card: margin 32px top, 48px bottom.
- Visibility is the same as the share panel's (published + URL).
- Unsaved edits still trigger the browser's own "Leave site?" prompt. The tool's existing `beforeunload` handling stays.

## 3. Exact values (resolved from Drill's tokens)

Use the plugin's own `--tbt-*` tokens where they exist. Where one is missing, use the value written as a fallback, e.g. `var(--tbt-line-soft, #E8F0FB)`.

| Token | Value |
|---|---|
| ink / ink-soft | `#0E2A4F` / `#4E6689` |
| blue / blue-deep / blue-wash | `#0856C9` / `#06429B` / `#E3EEFD` |
| action / action-hover | `#0856C9` / `#4B84CE` |
| green | `#2E7D4F` |
| surface / line / line-soft | `#FFFFFF` / `#D5E2F5` / `#E8F0FB` |
| s2 s3 s4 s5 s6 s7 | 8 / 12 / 16 / 24 / 32 / 48 px |
| r-md r-lg r-xl r-pill | 12 / 16 / 22 / 999 px |
| shadow-md | `0 2px 4px rgba(14,42,79,.07), 0 12px 28px rgba(14,42,79,.10)` |
| shadow-action | `0 2px 6px rgba(8,86,201,.24), 0 10px 24px rgba(8,86,201,.18)` |
| display / mono | Roboto Slab / `ui-monospace, 'SF Mono', Menlo, Consolas, monospace` |

**Stage card:** white, 1px `line` border, **5px blue top border**, 22px radius, md shadow, 32px padding (24/16 under 580px).
**Primary pill:** 16px, 600, uppercase, letter-spacing .08em, padding 17px 48px, `action` background, white text, action shadow; hover `action-hover`.
**Ghost pill:** Roboto Slab, 15px, 600, sentence case, padding 9px 24px, white background, `blue-deep` text, 1.5px `line` border; hover gives a blue border and `blue-wash` background. **Ghost + fill:** blue background, white text; hover `blue-deep`.

Copy Drill's CSS rules for this stage **with the tool's own class prefix** (`.tbtf-`, `.tbttm-`, `.tbtdd-`, `.tbts-`/`.tbt-`, `.tbtmg-`). Do not invent new values. Do not touch Hub's locked `tbt-components.css`.

## 4. Markup skeleton (Drill, prefix `tbtd`)

```html
<section class="P-stage" data-stage="N">
  <div class="P-stage-card">
    <div class="P-stage-head">
      <h2 class="P-stage-title"><b>N</b> Approve and share</h2>
      <p class="P-stage-sub" data-role="state-line"></p>
    </div>
    <ul class="P-warnings" data-role="warnings" hidden></ul>            <!-- optional -->
    <div class="P-save-row">
      <button type="button" class="P-btn P-btn--ghost"   data-role="save">Save draft</button>
      <a class="P-btn P-btn--ghost" data-role="preview" href="#" target="_blank" rel="noopener" hidden>Preview as a student</a>
      <button type="button" class="P-btn P-btn--primary" data-role="publish">Approve and publish</button>
      <button type="button" class="P-linkbtn" data-role="unpublish" hidden>Back to draft</button>
    </div>
    <p class="P-saved-msg" data-role="saved-msg" role="status" aria-live="polite"></p>
    <div class="P-share" data-role="share" hidden>
      <figure class="P-qr" data-role="share-qr"></figure>
      <div class="P-share-body">
        <label class="P-label" for="P-share-url">Student link</label>
        <div class="P-linkrow">
          <input type="text" class="P-input P-input--mono" id="P-share-url" data-role="share-url" readonly>
          <button type="button" class="P-btn P-btn--ghost" data-role="share-copy">Copy link</button>
          <a class="P-btn P-btn--ghost P-btn--fill" data-role="share-open" href="#" target="_blank" rel="noopener">Open</a>
        </div>
        <p class="P-help">…access sentence… The link stays the same when you edit the <noun> later.</p>
        <!-- optional §5 shortcode field here -->
      </div>
    </div>
  </div>
</section>
<div class="P-another-row" data-role="another-row" hidden>
  <a class="P-btn P-btn--primary" href="…new url…">Create another <noun></a>
</div>
```

The tool may build this in PHP (Drill, Fill) or in JS (Test Maker, DD, MG). Either is fine as long as the rendered DOM, order, classes-per-role and behaviour match. "Save draft" is hidden when live; Drill does not relabel it.

## 5. Optional extra field: "Put it in a lesson"

Tools with a lesson shortcode (Test Maker, Drag & Drop, Matching Game) keep it. It goes **inside the share panel's right column, under the Student link help line**, as a second field with the same look:

- 24px gap above it.
- Label `Put it in a lesson`.
- Link row: read-only mono input with the shortcode + **Copy shortcode** (ghost). **No** Open button.
- Help: `Paste it into any page or post, such as a lesson in Divi, and the <noun> appears there.`

The shortcode field shows only with the share panel (published). Tools without a shortcode leave it out.

## 6. Out of scope for this standard

- The library rows (Open / Copy link / QR code / Edit / Delete) and the QR modal. When a tool's library share panel reuses the same renderer as the builder, it may take on the new look. That is acceptable, not required.
- Earlier builder stages, the hero, the library toolbar.
- Server-side rules for what may be published.

## 7. Checklist for a new tool (copy into its spec)

- [ ] The last stage is "Approve and share", in its own card, built from §4.
- [ ] State line texts from §2.2. Status line texts from §2.5.
- [ ] Action row order: Save draft · Preview as a student · Approve and publish/Save changes · Back to draft, with visibility as in §2.4.
- [ ] Share panel only when published + URL: QR on the left; Student link + Copy link + Open (filled) on the right; a help line with a true access sentence.
- [ ] Copy link → "Copied!" for 1.6s.
- [ ] First publish scrolls the share panel into view.
- [ ] Create another &lt;noun&gt; centred below the card, shown with the share panel.
- [ ] Back to draft confirms, then hides the share panel and Create another.
- [ ] Side by side with Drill at 100% zoom on desktop, the two sections look the same apart from the nouns.
