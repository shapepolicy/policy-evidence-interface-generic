# Preliminary External Persona Test Report (Playwright & Live Site Audit)

**Date:** 30 December 2026  
**Prepared by:** Amogh Agarwal (assisted by Gemini / Antigravity)  
**Target Site Tested:** Local Drupal 11.5.1 DDEV (`https://drupal-mcp-dev.ddev.site`, `policy-evidence-interface-generic` `v0.4.0` / `50fea9c`, seeded with live ANU Global Tech Policy Atlas records)  
**Personas Tested:** Dr. Priya Subramanian (Academic Researcher), Liam Gallagher (Policy Analyst), Chloe Tan (Student), Samira Al-Mansoor (Journalist)  
**Tooling:** Playwright (`@playwright/test` Chromium) + `@axe-core/playwright` (WCAG 2.0/2.1/2.2 Level AA) + live anonymous HTML & search probes

---

## 1. Executive Summary

Running the four external persona Playwright suites live against the Drupal 11 site produced **12/12 passing automated checks** (`7` planned future-feature specs cleanly tracked via `test.fixme`, `0` unexpected failures, `35.98s` total runtime) — **and surfaced two major real-world UX & QA findings** that explain why testing from the user's perspective matters before Step 6:

1. **Public record pages currently hide all Dublin Core metadata (High-Priority UX Gap):** While MCP tools (`search_evidence`, `get_dublin_core_metadata`) return rich Dublin Core fields and citations, the public Drupal `publication` view display (`node.publication.default`) is not yet configured to render `field_dc_*` fields. An anonymous visitor opening `/node/13` sees **only the title and `"By admin, 23 December, 2026"`** — no publisher, original publication year, abstract, subjects, source URL, or `dc.rights` badge.
2. **Drupal core search (`search_node`) misses metadata-only terms (Validates Exact-Keyword Pain Point):** Because `field_dc_*` fields aren't configured in the `search_index` display mode, core search primarily matches titles (`"Policy"` → 10 hits; `"Cyber"` → 1 hit; `"privacy"` → 0 hits; `"AI Governance"` → 0 hits).
3. **Playwright QA Lesson Learned:** Our initial `US-1.1` / `US-4.2` Playwright assertions checked `mainText.length > 40`, which passed on a 125-character title + `"By admin"` byline even though citation metadata was missing on screen. Tightening Playwright assertions to verify visible bibliographic labels (`Publisher`, `Date`, `Source`, `Licence / Rights`) will prevent false-green passes in future runs.

---

## 2. Playwright Run Results by Persona

| Persona | Live Tests Passed | Planned Specs (`test.fixme`) | Measured Performance / Key Result |
|---|---:|---:|---|
| **1. Dr. Priya Subramanian** (Academic Researcher) | **3 / 3** | 3 (`US-1.2` Highlight-to-Cite, `US-1.3` Related Docs, `US-1.4` Touch Research Board) | Search + record open (`7.4s`), draft/403 isolation (`1.2s`), 200% zoom 640px reflow + WCAG 2.2 AA (`2.1s`, 0 severe violations) |
| **2. Liam Gallagher** (Policy Analyst) | **3 / 3** | 2 (`US-2.2` PDF Translation, `US-2.3` Compliance-Standards Filter) | Keyboard Tab + Enter search `"Cyber"` completed in **`429ms`** (<5s target); RFC 9728 OAuth discovery `200` & unauthenticated `/mcp` blocked with `401` (`286ms`) |
| **3. Chloe Tan** (Honours Student) | **4 / 4** | 2 (`US-3.1` Strict vs. Permissive Search, `US-3.2` External Videos/Articles) | Clean homepage (`2.5s`, 0 console errors), zero-results recovery + `About searching` help page (`3.0s`), 390px mobile reflow (`0.9s`, 0 overflow), admin/bulk 403 guards (`0.9s`) |
| **4. Samira Al-Mansoor** (Investigative Journalist) | **2 / 2** | 0 | Fact-check search `"Data"` completed in **`727ms`** (<5s target); zero internal-note leaks; review queue & activity log blocked with `403` (`1.0s`) |
| **Totals** | **12 / 12** | **7 planned** | **Total duration: `35.98s` · `0` failures · `0` flaky** |

---

## 3. What Worked Well (Verified Strengths)

- **Strict Draft, Editorial & Copyright Isolation:**
  - Anonymous visitors are cleanly blocked (`401`/`403`) from `/evidence/add`, `/evidence/bulk`, `/admin/content/evidence-review`, `/admin/config/system/policy-evidence-interface-settings`, and `/admin/reports/policy-evidence-interface/activity-log`.
  - Unpublished drafts (`[Draft] Unpublished Internal Tech Policy Note`, unpublished ANU drafts `#14–#17`) never appear in public search results.
  - No third-party PDFs were exposed (`extract_and_delete` active).
- **MCP Security Boundary:** `/.well-known/oauth-protected-resource/mcp` returns valid RFC 9728 metadata advertising `policy_evidence:read`, while unauthenticated JSON-RPC requests to `/mcp` fail cleanly with `HTTP 401`.
- **Speed, Stability & Responsive Reflow:**
  - Searches completed in `429ms–727ms` (well below Liam's & Samira's 5-second threshold), with zero HTTP 5xx errors and zero browser console errors.
  - Pages reflowed cleanly at both **200% zoom (`640px`)** and **mobile (`390px`)** with zero horizontal overflow.
  - Zero critical/serious WCAG 2.2 AA violations on `/search/node`, search help, and record pages (excluding the known upstream Olivero RSS icon on `/`).

---

## 4. What Needs Fixing (Actionable Findings for Step 6 & Script Tightening)

### Finding 1 — Configure Public `publication` View & Search Index Displays (Critical for Human Users)
- **Observed on `/node/13`:** Anonymous visitors see only:
  > *Notice of Further Strict Management to Effectively Prevent Minors from Addiction to Online Games — By admin, 23 December, 2026*
- **Why this hurts all 4 external personas:**
  - **Priya (Researcher)** & **Samira (Journalist)** see `"By admin, 23 December, 2026"` (the Drupal import user & date) instead of the actual document's `dc.creator`, `dc.publisher`, `dc.date`, `dc.identifier` (Handle), `dc.source`, `dc.description`, and `dc.rights` licence status!
  - **Liam (APS Policy Analyst)** cannot judge document timeliness or authority without the real publication year and source organisation.
  - **Chloe (Student)** cannot verify attribution or browse by `dc.subject` tags.
- **Recommended fix:** Update `PublicationSchemaInstaller` (or Drupal Manage Display) so `node.publication.default` renders mapped Dublin Core fields + a formatted citation + a clear `dc.rights` / metadata-only badge (while keeping `field_ingest_*` internal fields hidden!), hide the misleading `"By admin"` node author line on publications, and expose `field_dc_*` to `search_index` so Drupal search indexes descriptions, subjects, creators, and publishers.

### Finding 2 — Exact-Keyword Search & Dual Search Input Friction
- **Live query probe on `/search/node`:**
  - `"Policy"` → `10` results · `"Cyber"` → `1` result · `"privacy"` → `0` results · `"AI Governance"` → `0` results.
- **Olivero UI quirk:** `/search/node` renders two search inputs (a hidden header search block + `<main>`'s visible `searchbox`), which initially confused Playwright and will also confuse screen-reader users and AI browser agents (`playwright-mcp`).
- **Recommended fix:** For Step 6, move to a dedicated single-bar discovery view with faceted filters (Subject, Year, Language, Licence status) and a **Strict vs. Permissive** mode toggle.

### Finding 3 — Upstream Olivero Homepage Accessibility Defect
- Default Drupal 11 Olivero renders `<a href="/rss.xml" class="feed-icon">` on `/` without accessible text (WCAG 2.4.4 / 4.1.2 `link-name` violation). Replacing the default Frontpage view in Step 6 will resolve this cleanly.

### Finding 4 — Tightening Our Playwright Scripts (QA Improvement)
- Our first-pass Playwright scripts caught structural issues, security boundaries, zoom/mobile reflow, and WCAG bugs, **but** passed `US-1.1` / `US-4.2` despite missing visible Dublin Core fields on `/node/13`.
- **Next script upgrade (once `node.publication.default` display is configured):** Add explicit assertions that published record pages display `Publisher`, `Date`, `Source / Identifier`, and `Rights / Licence` (and do NOT misattribute `"By admin"` as the document author).

---

## 5. How to Run This Same Preliminary Check Against `development.shapepolicy.au`

```powershell
cd b:\Drupal\planning\personas-review\playwright
$env:PEI_BASE_URL = "https://development.shapepolicy.au"
$env:PEI_BASIC_AUTH_USER = "<apache_basic_user>"
$env:PEI_BASIC_AUTH_PASS = "<apache_basic_pass>"
$env:PEI_RESEARCHER_QUERY = "Personal Information"
$env:PEI_ANALYST_QUERY = "Personal Information"
$env:PEI_JOURNALIST_QUERY = "Personal Information"
npx playwright test
```

---

## 6. Next Steps (Aligning with Harry's 30 Dec Notes)
1. **Amogh hands-on trial:** Complete the 20-minute rough-notes trial on `development.shapepolicy.au` (`02-internal-personas-hands-on-notes-worksheet.md`) for **Editor**, **Editor's Assistant**, and **Reviewer**, plus notes on **Bulk Record Export** and **APS-specific context for Liam**.
2. **Polish & share:** Turn Amogh's hands-on notes into 3 illustrated Internal Personas (+ Playwright specs) and update the 4 External Personas with Bulk Export + APS details.
3. **Upload to Shared Google Drive:** Upload the entire `User Research and Testing` folder (`b:\Drupal\planning\drive-upload\User Research and Testing\`) to `Shape Team → MCP connector`.
