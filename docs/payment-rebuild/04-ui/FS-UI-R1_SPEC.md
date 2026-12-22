# FS-UI-R1 — Fee Setup UI cleanup (spec)

Task: FS-UI-R1 — Fee Setup UI cleanup (UI only). Run in 3 tasks: PART 1 design system + page shell,
PART 2 the three tabs, PART 3 dialogs, drawer, states, responsive/a11y, acceptance.

Target page: the NEW tabbed Fee Setup page (Fee Schedule / Fee Catalogue / Academic Terms) behind
PAYMENT_FEE_SETUP_TABS_ENABLED. NOT the legacy fee-setup-configuration.php.

GOAL: Same features, much less noise. Accounting Admin must see only what they need to decide and
act. Remove, don't add. Read the current Fee Setup page, tabs, dialogs, fee-setup CSS/JS,
assets/css/app-redesign.css and modules/payment/assets/css/payment-components.css first.

## HARD RULES (do not break)
- No API, service, SQL, permission, or business-rule change. Markup, CSS, JS presentation only.
- Keep every approved behaviour: mandatory reasons; confirmation summaries (J5.43); specific error
  reasons (J5.44); status history (J5.33); AY search + status filter + sort (J5.35); FS-07
  applicability has NO default (a new draft starts with nothing chosen; "All" must be picked
  explicitly); OR-07 manual "all students assessed" checkbox on Close; Accounting Admin only (FS-08).
- Messages are pop-up dialogs only (no banners, no inline alerts). Helper text only where listed.
- Use the existing tokens: primary #17477f, primary-dark #123660, primary-xlight #eaf2fb, body bg
  #f5f7fa, Inter, card radius 12px, button radius 9px. Use the existing danger/success/warning
  tokens; do not invent new colours.

## DESIGN SYSTEM
- Type scale: page title 24px/600 · card title 16px/600 · body 14px/400 · meta 13px/400 muted ·
  table header 12px/600 uppercase, letter-spacing .04em. Uppercase ONLY in table headers.
- Spacing: 8px grid · card padding 20px · gap between cards 16px · table row min-height 48px ·
  section gap 24px.
- Buttons: height 36px (32px inside tables/cards), padding 0 14px, 14px/500.
  primary = navy fill, white text, icon allowed · secondary = white, 1px border, navy text, no icon ·
  ghost = no border, muted text · danger = existing danger fill (only Close term, Archive confirm).
  ONE primary per card and per dialog. No green buttons.
- Overflow menu: "⋯" ghost icon button 32px, aria-label "More actions"; menu items 14px; destructive
  items in danger colour at the bottom.
- Tags (pills): height 22px, padding 0 8px, radius 999px, 12px/600, no icons, sentence case.
  Active = green · Open = green · Draft = amber · Upcoming = blue · Superseded/Closed/Archived = gray
  · One-Time = outline (navy border, navy text) · Excluded from enrollment = outline gray.
- Money: "₱1,000.00", right-aligned, font-variant-numeric: tabular-nums. Never coloured red.
- Dates: "Nov 15, 2026" and "Nov 15, 2026, 3:21 PM". Never raw "2026-11-15 15:21:25".
- System codes (GRP-…, BRK-…): never in lists. Show only in a Details view or a title tooltip.

## PAGE SHELL (all tabs)
```
Accounting Admin / Fee Setup                       (breadcrumb, 13px)
Fee Setup                                  [tab primary action button]
─ Fee Schedule ─  Fee Catalogue   Academic Terms   (tabs, 15px/600)
[tab toolbar: one compact row, sticky under the navbar while scrolling]
[content]
```
- Remove the subtitle "Set up academic years, terms, and the fee schedule…".
- Tabs: 15px/600, icon 16px, active = navy text + 2px navy underline.
- Header action per tab: Schedule = "Copy schedule" (primary only when the term has no versions,
  else secondary) · Catalogue = "Add group" (primary) + "More ▾" secondary menu (Program codes,
  Set payment priority) · Terms = "Add academic year" (primary). Remove the header "Add Term"
  (it stays per academic year).

## TAB 1 — FEE SCHEDULE
Toolbar (sticky, no card): `Term [ 1st Semester · AY 2026–2027 ▾ ]  [Open]`
- ONE select listing every term as "<semester> · AY <yyyy–yyyy>", newest first, grouped by AY;
  status tag beside it. Remove the separate AY + Semester selects and the sentence
  "Drafts can be activated in this term."
- Sections: "Non-academic" then "Academic"; header row: title 16px/600 left, "2 groups" meta right.
  Remove the description lines ("General school services…").

Group card (white, 1px border, radius 12, no coloured background for any state):
```
#1  Miscellaneous  [Active · v2]                          ₱2,450.00  ⋯
All programs · All year levels                    [Make a new draft]
FEE                                   BEHAVIOUR      APPLIES TO   AMOUNT
Registration                                                     ₱400.00
RFID Validation                       [One-Time]     1st year    ₱150.00
```
- "#1" = payment priority, 13px muted, title attribute "Payment priority 1"; "#–" when unset.
- Version tag text: "Active · v2" / "Draft · v2".
- Applies-to line under the title, 13px muted.
- Total: 16px/600, normal text colour, label "Total" 12px muted above it on wide screens.
- Columns: Fee (left, flexible) · Behaviour (ONLY a One-Time tag; Standard = empty) · Applies to
  (empty when same as group; else e.g. "1st year" / "BSIT, BSCS") · Amount (right, last, 120px).
- Actions by state:
  - Active → secondary "Make a new draft"; ⋯ = Version history.
  - Draft → primary "Activate", secondary "Edit"; ⋯ = Version history, Archive draft (danger).
  - No version in this term → muted "No schedule for this term" + secondary "Create draft".
  - Closed/Archived term → no buttons; ⋯ = Version history only.

## TAB 2 — FEE CATALOGUE
- Toolbar: `[ ] Show archived` (toggle, label only; long sentence moves into a title tooltip).
- Group card: `#1  Miscellaneous  [Excluded from enrollment] (only when true)   [+ Add fee]  ⋯`
  ⋯ = Edit group, Reorder fees, Archive group (danger).
- Rows: order number 13px muted · fee name · row actions on hover/focus as ghost icon buttons
  (Rename, Archive) with tooltips; always visible on touch.
- Remove the "Active" tag from every row; show an "Archived" tag only on archived rows (visible
  when Show archived is on). Remove group/fee codes from the list.

## TAB 3 — ACADEMIC TERMS
- Toolbar (one compact row, no card): `[Search academic year…] [All statuses ▾] [Newest first ▾]`
- Academic year card:
```
AY 2026–2027  [Active]   Jun 1, 2026 – May 31, 2027 · 2 terms     [+ Add term]  ⋯ (Edit, Archive year)
TERM            DATES                   STATUS
1st Semester    Aug 1 – Dec 20, 2026    [Open]       [Close]   ⋯
2nd Semester    Jan 10 – May 20, 2027   [Upcoming]   [Open]    ⋯
```
- Term column shows the semester name only. Show the custom Term Name as a 13px muted second line
  ONLY if it differs from "<semester>, AY …".
- One contextual secondary button per row: Upcoming → Open · Open → Close · Closed → none.
  ⋯ = Details & history, Edit (only when editable), Archive (when allowed, danger).
- Empty AY: muted "No terms yet." + the card's "+ Add term".

## DIALOGS — common anatomy
- Width: 480px (simple), 640px (summary/confirm), 880px (Edit draft). Max-height 85vh; body scrolls,
  header and footer fixed.
- Header: title 18px/600 + one 13px muted context line (e.g. "1st Semester · AY 2026–2027").
  No uppercase eyebrows ("CONFIRM", "FEE CATALOGUE", "DRAFT V2 · …" are removed).
- Footer: right-aligned [Cancel] (secondary) + ONE main button (primary, or danger for destructive).
  Main button disabled until required fields are valid.
- Required fields: label + red "*"; optional fields say "(optional)".
- Reason fields: textarea 3 rows, label "Reason", placeholder e.g. "Why is this changing?".
- Checks block (Activate, Open, Close, Archive): when ALL pass, one row "✓ All 5 checks passed" with a
  "Show" link that expands the list. When any fails, show only the failing checks expanded, each with
  its specific reason (J5.44), and disable the main button.

### Edit draft (880px)
```
Applies to
  Programs      ( ) All   ( ) Choose →  [BSIT] [BSCS] [+]   (chips)
  Year levels   ( ) All   ( ) Choose →  [1st] [2nd] [3rd] [4th]
```
- No bordered boxes inside the dialog. Nothing pre-selected on a new draft (FS-07).
- Fees table: drag handle · Fee · Amount (₱ input, right-aligned) · Behaviour (select) · Applies to
  (select, default "Same as group") · remove (ghost × icon, danger on hover).
- "+ Add fee" ghost button under the table; disabled with tooltip when every fee is added.
- Total row: "Total  ₱250.00" right-aligned 16px/600.
- Remove "(preview; the server computes the saved total)" and "Nothing is chosen for you…".
- Fix the wrapping "ORDE/R" header (no header text for the drag column).
- Footer: Cancel · [Save draft].

### Activate (640px)
- Title "Activate Supplementary v2?" · context line = term.
- Summary list (no table borders): Applies to · Total · Fees (name, One-Time tag, amount).
- Checks block (collapsed when all pass). Footer: Cancel · [Activate] (primary navy).
- Remove "Supplementary draft v2 is ready. Check the summary below." and the v2 Draft→Active diagram.

### Open term / Close term / Archive (640px)
- Same pattern. Close keeps the OR-07 checkbox "I confirm every enrolled student in this term has
  been assessed." and the Reason. Close and Archive main buttons are danger.

### Add group (480px)
- Category (Academic / Non-academic, note "Can't be changed later" 13px muted) · Name · Description
  (optional) · "Include in enrollment payments?" Yes / No · Reason. Footer: Cancel · [Add group].

### Reorder fees (480px)
- Numbered rows with drag handle + up/down ghost icons · Reason.

### Copy schedule (640px, 2 steps)
- Step indicator "1 Choose terms · 2 Review" 13px.
- Selects show full labels (no truncation; widen or wrap). Keep the two short helper lines.
- Step 2 lists what will be copied / skipped with reasons.

### Version history (right drawer 480px, a LIST not a table, no horizontal scroll)
```
v4  [Active]  1st Semester · AY 2026–2027   Activated Nov 15, 2026, 3:21 PM
v3  [Draft]   2nd Semester · AY 2026–2027   —
```
- Footer note 13px muted: "History can't be edited."

### Result pop-ups (success / error / warning)
- 420px, icon 40px in a soft circle, title 16px/600, one-sentence message, single [OK].
- Keep existing texts such as "Supplementary v2 is now active. No one was billed."

## STATES
- Loading: skeleton rows (no spinners in the middle of the page).
- Empty: one muted sentence + the relevant button.
- Error loading: error pop-up with [Retry].

## RESPONSIVE / ACCESSIBILITY / DARK MODE
- ≥1200px as above; 768–1199px: Applies-to column moves under the fee name; <768px: cards stack,
  actions go into ⋯.
- Focus visible on every control; dialogs trap focus, Esc closes, focus returns to the trigger;
  every icon-only button has aria-label + tooltip; contrast AA in light and dark.

## ACCEPTANCE
1. Before/after screenshots (light, dark, narrow) for: Schedule (Active, Draft, empty term, closed
   term), Catalogue (normal, show archived), Terms, Edit draft (new + existing), Activate (pass + one
   failing check), Close term, Add group, Reorder, Copy schedule (step 1 + 2), Version history,
   success and error pop-ups.
2. No GRP-/BRK- codes, no "Same as group", no "Standard" tags, no red totals, no uppercase eyebrows,
   no banners anywhere (static test that greps the rendered markup).
3. FS-07 test: a new draft opens with neither "All" nor "Choose" selected.
4. All existing suites pass (Fee Setup tabs, legacy view-only, shared UI, academic-term, fee
   catalogue, schedule, copy) on MariaDB 11.8.
5. Report: what was removed, what moved into ⋯ menus, screenshots folder, PROGRESS line.
6. Commit this spec as docs/payment-rebuild/04-ui/FS-UI-R1_SPEC.md in the PART 1 commit.
Commit, push the branch. Do not move rebuild. End with the standard completion line.
