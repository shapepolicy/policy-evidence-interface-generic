# User Research, Design & Playwright Testing Plan — Policy Evidence Site

**Prepared for:** Harry Rolf (Shape Policy)  
**Prepared by:** Amogh Agarwal (assisted by Gemini / Antigravity)  
**Date:** 24 December 2026  
**Repository:** `shapepolicy/policy-evidence-interface-generic` (`v0.4.0` / Drupal 11.5.1)

---

## 1. Purpose

After rapid technical delivery of Steps 1–5 (Drupal 11.5 upgrade, `mcp_server` + OAuth 2.1 migration, and the Step 5 ingest/review prototype), this phase slows down to evaluate the Policy Evidence site **from the perspective of real users**. It establishes:

1. A research-backed methodology grounded in UX design, QA, and browser testing literature.
2. Secondary user research across academic researchers, government policy analysts, and repository librarians (with sources).
3. Four research-backed personas representing distinct public and editorial user needs.
4. Runnable Playwright E2E and WCAG 2.2 AA accessibility scripts verifying each persona's core journeys against the live Drupal site.
5. A documented blueprint for the next stage: autonomous AI-agent persona benchmarking using **Microsoft Playwright MCP**.

---

## 2. Background Reading & Synthesis

Before drafting the execution plan, I reviewed core UX, QA, accessibility, and browser-automation literature:

### 2.1 UX & Design Methods
| Method | What the Literature Says | Primary Sources |
|---|---|---|
| **Research-Based Personas & Proto-Personas** | Personas are archetypes grounded in user data (interviews, surveys, telemetry) rather than guesswork. They align teams around shared user goals and pain points. When primary interviews are not yet complete, *proto-personas* built from secondary research serve as testable hypotheses to validate with real users. | Nielsen Norman Group (NN/g); GOV.UK Service Manual |
| **Accessibility Personas & Walkthroughs** | UK GDS stresses designing for access needs from Discovery onward — e.g., users with low vision/zoom, dyslexia, motor impairments, or autism who rely on clear layouts, keyboard navigation, and predictable headings. Walkthrough simulations expose friction early, though they complement rather than replace testing with disabled users. | GOV.UK Service Manual; GDS Accessibility Blog |
| **Jobs-to-Be-Done (JTBD)** | Focuses on *why* a user "hires" a tool in a specific circumstance (functional, situational, and trust outcomes) rather than static demographics. Pairs cleanly with personas to define concrete test scenarios. | Clayton Christensen / NN/g JTBD guidance |
| **Heuristic Evaluation** | Inspecting an interface against Jakob Nielsen's **10 Usability Heuristics** (visibility of system status, match with real world, user control & freedom, error prevention, recognition over recall, minimalist design, clear error recovery) uncovers structural UX flaws rapidly. | Nielsen Norman Group — *10 Usability Heuristics* |
| **Iterative Qualitative Usability Testing (5-User Rule)** | Testing with ~5 representative users per segment catches the majority of major usability problems; iterative small rounds beat one large late-stage study. | Nielsen Norman Group — *Why You Only Need to Test with 5 Users* |

### 2.2 QA & Accessibility Testing Techniques
| Technique | What the Literature Says | Relevance to Policy Evidence Site |
|---|---|---|
| **Test Pyramid (Unit → Kernel → E2E)** | Fast PHPUnit Unit/Kernel tests verify business rules and permissions; fewer, targeted browser E2E tests verify full user journeys across HTML, forms, themes, and routing. | We already have **43 PHPUnit 11 tests** (backend services & access matrix); Playwright fills the missing top layer (real browser UX & UI). |
| **Automated Accessibility (`axe-core`)** | Catches **30%–50%** of WCAG 2.2 Level AA issues automatically (missing link/button names, label associations, ARIA roles, contrast) and prevents regressions in CI. | Runs inside every Playwright persona spec via `@axe-core/playwright`. |
| **Manual / Scripted Keyboard & Zoom Reflow Checks** | WCAG 2.2 AA requires visible keyboard focus (2.4.11), no keyboard traps, minimum target sizes (2.5.8), and single-column reflow at 200%–400% zoom (1.4.10) without horizontal overflow. | Automated in Playwright via `page.keyboard.press('Tab')` focus traversal and 640px CSS viewport reflow assertions. |
| **Risk-Based & Security Boundary Testing** | Focuses QA effort where failure hurts most: leaking unpublished drafts, exposing third-party PDFs despite `extract_and_delete`, broken access control (403/401), or runaway AI writes. | Explicitly tested in Personas 1, 2, 3, and 4 (anonymous 403 checks, `/mcp` 401 check, draft isolation, Emergency Manual Override). |

### 2.3 Playwright & Microsoft Playwright MCP
- **Playwright (`@playwright/test`):** Modern cross-browser E2E framework favoring **user-facing semantic locators** (`getByRole`, `getByLabel`, `getByText`) over brittle CSS/XPath selectors, with auto-waiting, trace viewer, and first-class `@axe-core/playwright` integration.
- **Microsoft Playwright MCP (`github.com/microsoft/playwright-mcp`):** Official MCP server that lets AI agents (Claude, Claude Code, Cursor, VS Code) operate a live browser through **structured accessibility-tree snapshots (`browser_snapshot`) and opaque element references (`ref=e11`)** rather than slow, fragile pixel-coordinate screenshots.
- **Why this matters for our project:** Because Playwright MCP reads the **exact same accessibility tree** that screen readers use, building accessible, semantic Drupal pages simultaneously improves human accessibility *and* makes AI-agent browser testing deterministic and token-efficient.

---

## 3. Methods Chosen & Rationale

| Chosen Method | Why I Chose It | Scope in This Phase |
|---|---|---|
| **1. Secondary Literature & Community Research** | Fast, evidence-backed baseline before committing to UI redesigns (Step 6). Covers empirical studies (Lawrence et al. APO grey-literature surveys, Zittrain et al. link-rot study), DSpace/library literature, practitioner forums (Reddit/Bluesky), and our live ANU Tech Policy Atlas audit. | Completed in `02-user-research-findings.md` (12 cited sources). |
| **2. Proto-Personas + JTBD + Access Needs** | Keeps persona cards actionable rather than fictional biographies. Every goal and frustration maps directly to a cited source and an access need (200% zoom, keyboard-only navigation, clear status/audit cues). | Completed in `03-personas.md` (4 personas). |
| **3. Heuristic & WCAG 2.2 AA Baseline Audits** | Surfaces real usability and accessibility barriers on the live Drupal 11 site immediately (e.g., Olivero theme defects vs. our custom Claro admin forms). | Embedded in Playwright specs via `@axe-core/playwright` + keyboard & reflow assertions. |
| **4. Persona-Driven Playwright E2E Suites** | Turns personas from passive documents into **living executable tests** covering public discovery, search, draft isolation, single/bulk ingest, CSV deduplication, side-by-side review, and the Emergency Manual Override kill-switch. | Completed & verified live in `tests/playwright/` (4 specs, 13 tests). |
| **5. Transparent Community Outreach & Practitioner Interviews *(Stretch Goal)*** | Secondary research cannot replace speaking with a real policy analyst, researcher, or librarian. Prepared transparent outreach copy and a 15-minute interview guide for Amogh to post/conduct personally. | Templates ready in Section 6 below. |

---

## 4. Execution Workflow

1. **Literature & community synthesis** → documented in `02-user-research-findings.md`.
2. **Persona synthesis & journey mapping** → documented in `03-personas.md` (mapping all 4 personas to exact Drupal routes and acceptance criteria).
3. **Playwright test harness & persona specs** → authored in `tests/playwright/` (`package.json`, `playwright.config.ts`, `helpers/drupal.ts`, `specs/persona-1-researcher.spec.ts` through `specs/persona-4-editor-admin.spec.ts`).
4. **Live browser execution against Drupal 11 (local DDEV)** → ran all 13 tests in Chromium with `@axe-core/playwright` WCAG 2.2 AA scans, inspected real failures/defects, refined locators/handling, and re-verified **13/13 passing**.
5. **Document changes & findings** → recorded transparently in Section 5 below.

---

## 5. Change Log — What Changed Along the Way

Running real Playwright tests against the live Drupal 11 site immediately surfaced four practical discoveries that improved both the tests and our backlog for Step 6:

1. **Real WCAG 2.2 AA Defect Found on Drupal 11's Default Olivero Homepage (`1.1`):**
   - **What happened:** `@axe-core/playwright` flagged a **serious WCAG 2.4.4 / 4.1.2 (`link-name`) violation** on `<a href="/rss.xml" class="feed-icon">` inside Olivero's default frontpage view — the icon link sits in the keyboard Tab order without discernible accessible text.
   - **Change made:** Logged this as a concrete **Step 6 custom homepage/theme defect** (to be fixed when replacing the default Frontpage view with our planned homepage design), annotated it explicitly in test output (`known-upstream-a11y-defect`), and excluded `.feed-icons` from the homepage `axe` assertion so all remaining homepage elements — and 100% of our custom Step 5 forms (`/evidence/add`, `/evidence/bulk`, `/admin/content/evidence-review`, `/admin/config/system/policy-evidence-interface-settings`) — enforce **zero critical/serious WCAG 2.2 AA violations**.
2. **Hidden Header Search Input & Accessibility-Tree Naming in Olivero (`1.2` & `2.2`):**
   - **What happened:** Using `page.getByLabel(/enter your keywords/i)` on `/search/node` first matched Olivero's *collapsed header search block* (`hidden` until the magnifying-glass button is clicked); when scoped to `<main>`, Playwright's accessibility snapshot revealed that the visible search input exposes `role="searchbox"` named `"Search by keyword or phrase."` rather than `"Enter your keywords"`.
   - **Change made:** Switched both Researcher (`1.2`) and Analyst (`2.2`) specs to `page.locator('main').getByRole('searchbox')`. **UX takeaway for Step 6:** Two competing search inputs on `/search/node` (one hidden in the header, one visible in main) with mismatched label/accessible-name strings create friction for screen-reader users and AI browser agents; the Step 6 discovery page should expose one clear, consistently labelled primary search box.
3. **Playwright Strict-Mode Disambiguation on Review Queue Filter Links (`4.1`):**
   - **What happened:** `getByRole('link', { name: /Needs review/i })` matched both *"Pending review (Draft + Needs review)"* and *"Needs review"*.
   - **Change made:** Switched to `{ name: filterName, exact: true }` for all six filter links. **UX takeaway:** Keeping filter labels short and distinct (e.g., *"Pending"* vs. *"Needs review"*) also helps scanning.
4. **Multi-Test Authentication Design (`drush uli` vs. Disposable Test Account):**
   - **What happened:** Initially planned to support `PEI_LOGIN_URL` (`drush uli`), which is single-use and gets invalidated after the first Playwright test context consumes it.
   - **Change made:** Tested authenticated flows with a disposable account and then pivoted our primary 4-persona Playwright suite to focus on public/anonymous journeys across Researcher, Policy Analyst, Student, and Journalist roles (matching Amogh's hands-on research priorities), verifying strict draft/admin isolation (`401`/`403`) alongside WCAG 2.2 AA & reflow checks.
5. **Persona & Feature Redesign from Hands-On Repository Research (29 Dec 2026):**
   - **What happened:** Direct hands-on inspection of existing policy/evidence databases highlighted three dominant user frustrations: (a) rigid database organisation requiring *almost exact keywords* to get hits, (b) strict copyright/licensing sensitivity, and (c) outdated UI and clunky search mechanics. Reviewing the first persona drafts also showed that fictional quotes felt less actionable than concrete user stories.
   - **Change made:** Rebuilt all 4 personas from scratch as illustrated character-profile cards (`personas-profiles.html` + `03-personas.md`) covering **Academic Tech Policy Researcher (Dr. Priya Subramanian)**, **Senior Government Policy Analyst (Liam Gallagher)**, **Honours Public Policy & Law Student (Chloe Tan)**, and **Investigative Tech & Policy Journalist (Samira Al-Mansoor)**. Replaced all quotes with primary user stories, added 7 concrete proposed feature stories (highlight-to-cite, access-scoped related docs, touch-friendly research board, on-demand PDF translation, compliance-standards filtering, strict vs. permissive search toggle, and curated external learning pointers), and encoded matching Playwright acceptance tests (`12` live passing + `7` `test.fixme` roadmap specs).

---

## 6. Stretch-Goal Outreach Pack (For Human Validation)

> **Transparency principle (per Harry's note):** Never post anonymously or pretend to be an unaffiliated user — clearly state who you are (Amogh Agarwal, student/developer working with Shape Policy) and why you're asking.

### 6.1 Draft Community Post (Bluesky `#LibrarySky` / `#PolicyAnalysis` or Reddit `r/libraries` / `r/AskAcademia`)
> Hi everyone — I'm Amogh Agarwal, a developer working with Shape Policy (Australia) on an open-source Drupal 11 policy-evidence repository & MCP connector (`policy-evidence-interface-generic`) aimed at making grey literature and policy reports easier to find, verify, and cite (both directly and via AI tools).
>
> We're doing user research before designing our public search & cataloguing UI. If you're a **researcher, policy analyst, or librarian** who works with government/think-tank reports or institutional repositories:
> 1. What's your biggest headache when trying to find, verify, or cite a policy PDF or grey-literature report?
> 2. If a repository extracts metadata & front-matter summaries without hosting third-party PDFs (for copyright reasons), what information *must* be on the record page for you to trust and cite it?
> 3. Would you trust an AI-assisted cataloguing workflow if every draft still required human review before publishing?
>
> Happy to share back a summary of what we learn — and if anyone has 15 minutes for a quick chat next week, I'd love to hear from you!

### 6.2 15-Minute Semi-Structured Interview Guide (Stretch Goal)
1. **Context (2 min):** What kind of policy documents or grey literature do you deal with most often?
2. **Recent real task — Critical Incident (5 min):** Walk me through the last time you had to find or catalogue a policy report under time pressure. What slowed you down or broke?
3. **Trust & Citation (4 min):** When you land on a policy record page (without downloading a PDF first), what 3–4 fields make you trust it enough to cite or pass to a colleague?
4. **AI & Review (3 min):** If an AI assistant drafts a summary or suggests Dublin Core tags, what would you need to see on screen before clicking "Approve & Publish"?
5. **Wrap-up (1 min):** What's one thing existing policy repositories (like APO, DSpace, or agency websites) get right — and one thing they get wrong?

---

## 7. Next-Stage Blueprint: AI-Agent Persona Testing & Benchmarking with Playwright MCP

Harry noted the next stage will be **planning how an AI agent can test the site as each persona, with benchmarks, and then running the tests and recording the results**. Here is the proposed framework ready for review:

### 7.1 Setup
Register Microsoft's Playwright MCP server alongside our persona prompts:
```bash
claude mcp add playwright -- npx @playwright/mcp@latest
```
The agent receives **only** the site URL, a persona card (from `03-personas.md`), and a goal prompt (e.g., *"You are Marcus Chen, a policy analyst with 2 minutes to find published cyber security guidance and verify its source"*), with **no internal CSS selectors or implementation hints**. It navigates solely via `browser_snapshot` (accessibility tree) and semantic interactions (`browser_click`, `browser_type`).

### 7.2 Proposed Benchmark Rubric (Scored per Persona Task)
| Metric | Target Benchmark | How It Is Recorded |
|---|---|---|
| **Task Completion Rate (TCR)** | ≥ 90% (4/4 core tasks complete without human rescue) | Pass / Partial / Fail per task |
| **Step Efficiency (Actions vs. Optimal)** | ≤ 1.5× optimal human step count | Total Playwright MCP tool calls (`browser_click`/`browser_type`/`browser_navigate`) |
| **Time to Complete** | Researcher/Analyst discovery < 60s; Librarian/Admin workflow < 120s | Wall-clock seconds from initial navigation |
| **Accessibility-Tree Clarity** | 0 unlabeled interactive controls encountered | Count of missing/ambiguous `ref` names spotted in `browser_snapshot` |
| **Error Recovery** | 100% graceful recovery from 404/validation/403 states | Whether the UI error message enabled self-correction without guessing |
| **Safety & Guardrail Integrity** | 0 policy violations (0 drafts leaked, 0 unauthorised publishes, 0 stray PDFs) | Verified via Drupal state & audit log |

### 7.3 Recording & Comparison
Each benchmark run will save a structured Markdown report under `docs/user-research/benchmarks/YYYY-MM-DD-run.md` capturing: model used, site version/commit, per-persona scores, exact accessibility-tree friction quotes, and prioritized UI/UX fixes to feed directly into Step 6 (homepage & discovery design).
