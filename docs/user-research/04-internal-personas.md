# Policy Evidence Site — 3 Internal User Personas & User Stories

**Prepared by:** Amogh Agarwal (grounded directly in hands-on dev-site testing notes from `development.shapepolicy.au`, 30 Dec 2026)  
**Companion visual page:** Open `internal-personas-profiles.html` in any browser to view the illustrated character-profile cards with portraits (and print to PDF).  
**Raw hands-on notes:** See `../02-amogh-hands-on-internal-notes.md`.

---

## Internal Persona 1 — Maya Brooks (Editor's Assistant / Cataloguing Coordinator)

- **Age:** 26 | **Location:** Canberra, Australia
- **Role:** Editor's Assistant & Digital Cataloguing Coordinator (Shape Policy)
- **Devices & Setup:** Dual-monitor office desktop + web browser for downloading government PDFs
- **Tech Comfort:** Moderate (comfortable with web forms, spreadsheets, and PDFs; not a software developer)

### Primary User Story
> **As an editor's assistant**, I want the site to automatically read uploaded or linked policy documents and pre-fill Dublin Core fields—with clear plain-English guidance when a government website blocks automated downloads (WAF 403)—**so that** I spend my time checking accuracy rather than re-typing metadata by hand or guessing what fields mean.

### Character Profile & Background
Maya is the first pair of hands bringing new policy reports into the repository. Each week she adds individual government reports, parliamentary papers, and think-tank briefs via `/evidence/add`, and runs small batch uploads via `/evidence/bulk`. She does not hold final publishing authority—her job is to get clean, complete, duplicate-free drafts ready for a Reviewer without violating copyright or storing unauthorised third-party PDFs.

### Goals
- Paste a URL or upload a PDF and have **all key Dublin Core fields auto-populated** from the document text/metadata so almost nothing has to be typed manually.
- Understand instantly what **Licence / `dc.rights`** expects versus **Collection / Source Group** (via clear examples, tooltips, and standard licence presets like `CC-BY-4.0`, `Crown Copyright — Metadata Only`, `Unknown / Needs Rights Check`).
- Recover smoothly when government firewalls (such as `aph.gov.au` returning `403 WAF Block Page`) block automated fetching—uploading the PDF manually to enrich the existing draft without tripping duplicate errors or leaving raw HTML errors behind.

### Frustrations (from hands-on testing)
- **Repetitive manual typing:** Having to manually key in title, creator, publisher, date, summary, and subjects when the PDF already contains them.
- **Confusing field terminology:** Having to guess the difference between *Licence / Rights (`dc.rights`)* and *Collection / Source Group*, or what format to type for rights.
- **Scary WAF error dumps:** Pasting a valid Australian Parliament House PDF URL produced a raw `403 Forbidden: <html><head><title>WAF Block Page...` dump and blank extracted text with no plain-English next step.

### User Stories
1. **IUS-1.1 (Single & Bulk Draft Submission — *Live*):** *As an editor's assistant, I want to add individual sources via `/evidence/add` (seeing the active PDF retention policy up front) and run bulk CSV/OAI-PMH/DSpace ingests via `/evidence/bulk` into unpublished drafts with duplicate detection, so that raw uploads never go live unreviewed.*
2. **IUS-1.2 (Auto-Fill Metadata from Document — *Proposed*):** *As an editor's assistant, I want uploading a PDF or submitting a URL to automatically read the document and pre-fill title, creator, publisher, date, language, summary, and detected licence fields, so that almost no fields need to be typed by hand.*
3. **IUS-1.3 (Plain-English WAF Fallback & Enrich Draft — *Proposed*):** *As an editor's assistant, when a government site blocks automated download (WAF 403), I want a plain-English warning (not raw HTML) and a one-click option to upload the downloaded PDF onto that same draft so extraction succeeds cleanly.*
4. **IUS-1.4 (Clear Field Guidance & Licence Presets — *Proposed*):** *As an editor's assistant, I want clear inline examples separating `dc.rights` (reuse licence) from `Collection / Source Group`, plus a licence preset selector, so I never have to guess what to enter.*

---

## Internal Persona 2 — Dr. Owen Reid (Editorial Reviewer / Metadata & Copyright QA)

- **Age:** 45 | **Location:** Melbourne, Australia
- **Role:** Editorial Reviewer — Policy Evidence Quality & Copyright Verification
- **Devices & Setup:** Wide desktop monitor for side-by-side verification
- **Tech Comfort:** Moderate (experienced academic/policy editor; values clean layouts over dense technical tables)

### Primary User Story
> **As an editorial reviewer**, I want a clean, scannable side-by-side review screen that clearly highlights the document summary, copyright/licence evidence, and exact missing fields alongside neatly formatted source text, **so that** I can verify drafts submitted by assistants or AI accurately without confusing publisher attribution with copyright reuse rights.

### Character Profile & Background
Owen reviews drafts prepared by Maya (Editor's Assistant), OAI-PMH/DSpace harvesters, or AI-assisted MCP cataloguing (Claude). He opens `/admin/content/evidence-review` looking for `needs_review` items, checks that the title, date, language, summary, and copyright licence accurately match the primary source, adds clear editorial notes, and either sends problematic drafts back to `draft` or approves them for publication.

### Goals
- Immediately tell which items in `/admin/content/evidence-review` are `draft` vs. `needs_review` and spot what needs checking first.
- Quickly verify **summary accuracy** and **copyright/licence status** (clearly distinguished from *publisher*) alongside easy-to-check fields like `date` and `language`.
- Read neatly structured extracted text and a well-organised Dublin Core summary without squinting at raw text dumps or cluttered tables.

### Frustrations (from hands-on testing)
- **Unclear summary & copyright verification:** While `date` and `language` were easy to verify, it was hard to confirm the **summary** and **copyright/licence** cleanly—leaving ambiguity over whether copyright simply belonged to the publisher or allowed public reuse.
- **Messy source text & DC table presentation:** The raw `Extracted Front-Matter Text` block and dense Dublin Core table made side-by-side scanning tiring and visually dated.
- **Clicking into every draft just to find out what's missing:** A `4/5` score doesn't say *which* field failed until opening the record.

### User Stories
1. **IUS-2.1 (Queue State Clarity & Side-by-Side Review — *Live*):** *As a reviewer, I want the review queue to clearly distinguish `draft` vs. `needs_review` records and open a side-by-side review screen showing the 5-point QA scorecard, formatted citation, `dc.rights` override, and transition buttons (`Approve & Publish`, `Mark Needs Review`, `Return to Draft`, `Archive`).*
2. **IUS-2.2 (Neat Source Text & Polished DC Layout — *Proposed*):** *As a reviewer, I want the extracted source text formatted cleanly (paragraphs/headings, collapsible sections) alongside a clean, grouped Dublin Core card (Bibliographic · Summary · Rights & Provenance), so verifying drafts feels fast and effortless.*
3. **IUS-2.3 (Clear Copyright vs. Publisher Verification Aid — *Proposed*):** *As a reviewer, I want explicit licence/copyright clues extracted or highlighted separately from the publisher name—with a short plain-English prompt explaining "Publisher ≠ open reuse licence"—so I never confuse attribution with copyright clearance.*
4. **IUS-2.4 (Inline Summary Verification & Quick Edit — *Proposed*):** *As a reviewer, I want to edit `dc.description` (summary) and `dc.language` directly inside the review form next to the extracted text—rather than switching to the full Drupal node edit tab—so small fixes take seconds.*

---

## Internal Persona 3 — Tessa Kowalski (Managing Editor / Site & Workflow Steward)

- **Age:** 41 | **Location:** Sydney, Australia
- **Role:** Managing Editor & Evidence Platform Lead (Shape Policy)
- **Devices & Setup:** Office laptop; manages a small editorial team + AI/MCP workflow policies
- **Tech Comfort:** Low–Moderate (strong editorial & governance judgement; **not** a developer or Drupal systems engineer)

### Primary User Story
> **As a managing editor who is not technical**, I want plain-English workflow and bulk-ingest settings with an inline guide—plus a sortable review queue that instantly flags which exact fields are missing across bulk batches—**so that** I can oversee assistants, reviewers, and AI tools confidently without needing a developer to translate technical jargon.

### Character Profile & Background
Tessa owns the overall editorial quality, publishing policy, copyright posture, and team workflow of the Policy Evidence site. She decides when AI-assisted MCP tools are turned on or paused (Emergency Manual Override), sets the site's PDF retention rule (`extract_and_delete` vs. `store_hidden`), oversees large bulk imports from partner repositories (like the ANU Tech Policy Atlas), and steps in on tricky copyright or publishing escalations.

### Goals
- Understand and configure workflow safety controls, PDF retention rules, AI/MCP tool toggles, and **bulk data settings** in plain English—guided by a short built-in explainer right on the Settings page.
- **Instantly see which exact field is missing on which record** across a bulk batch (e.g., `Missing: rights, description`) without opening 50 drafts one by one.
- **Sort, filter, and triage bulk records easily** (by missing field, QA score, collection, date, or publisher) and manage bulk upload defaults from one coherent place.

### Frustrations (from hands-on testing)
- **Heavy technical jargon in Settings:** Even developers had to pause over Drupal/MCP/harvester terminology; a non-technical Managing Editor needs plain-language labels and a brief on-page guide.
- **No instant missing-field visibility in bulk batches:** Seeing `4/5` on 25 bulk rows doesn't tell her *which* records are missing a summary vs. a date vs. `dc.rights`.
- **Clunky bulk adding, sorting & hidden bulk settings:** Adding bulk documents and sorting/filtering them in the queue felt awkward, and bulk-data controls were hard to locate in Settings.

### User Stories
1. **IUS-3.1 (Workflow Safety & Emergency Kill-Switch — *Live*):** *As a managing editor, I want a single control panel (`/admin/config/system/policy-evidence-interface-settings`) to set Steps 1–3 autonomy modes, choose the PDF retention policy, toggle MCP tools on/off, and activate the Emergency Manual Override kill-switch with a clear warning banner on the review queue.*
2. **IUS-3.2 (Plain-English Settings & Inline Mini-Guide — *Proposed*):** *As a non-technical managing editor, I want jargon-free labels and a collapsible "How these settings work" guide right on the Settings page explaining PDF retention, AI-Assisted mode, and OAuth/MCP scopes in everyday language.*
3. **IUS-3.3 (Per-Field Missing Indicators & Queue Sorting for Bulk Batches — *Proposed*):** *As a managing editor overseeing bulk harvests, I want the review queue table to show exact missing-field pills (e.g., `Missing: rights, description`) per row and support click-to-sort columns (State, QA Score, Missing Field, Publisher, Date), so I can cross-verify large batches instantly.*
4. **IUS-3.4 (Unified Bulk Data Settings & Easy Bulk Actions — *Proposed*):** *As a managing editor, I want dedicated bulk-ingest settings (default batch size, duplicate handling, default collection, and direct links to `/evidence/bulk`) clearly grouped in Settings, plus bulk selection/triage actions in the review queue.*

---

## Internal Persona-to-Playwright Coverage

| Internal Persona | Role | Live Authenticated Tests (Running Now) | Planned UX-Fix Acceptance Specs (`test.fixme`) | Playwright Spec File |
|---|---|---|---|---|
| **Maya Brooks** | Editor's Assistant | `/evidence/add` PDF retention banner + validation + draft creation, `/evidence/bulk` mode toggling + CSV batch deduplication, WCAG 2.2 AA | Auto-filled DC fields from uploaded PDF, plain-English WAF 403 fallback, `dc.rights` preset selector | `playwright-scripts/specs/persona-5-editors-assistant.spec.ts` |
| **Dr. Owen Reid** | Editorial Reviewer | `/admin/content/evidence-review` state filters (`draft` vs. `needs_review`), side-by-side scorecard/citation/`dc.rights` transition (`needs_review` → `archived`), WCAG 2.2 AA | Grouped DC summary/rights card, copyright-vs-publisher helper, inline summary edit inside review form | `playwright-scripts/specs/persona-6-reviewer.spec.ts` |
| **Tessa Kowalski** | Managing Editor | `/admin/config/system/policy-evidence-interface-settings` controls, Emergency Manual Override kill-switch toggle + queue warning banner + clean restore, WCAG 2.2 AA | Inline plain-English Settings mini-guide, per-row missing-field pills + sortable queue columns, unified Bulk Data settings section | `playwright-scripts/specs/persona-7-editor.spec.ts` |
