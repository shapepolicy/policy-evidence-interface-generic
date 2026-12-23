# User Personas: Policy Evidence Interface Site

**Prepared for:** Harry Rolf (Shape Policy)  
**Prepared by:** Amogh Agarwal (assisted by Gemini / Antigravity)  
**Date:** 24 December 2026  
**Basis:** Grounded in the research themes documented in `02-user-research-findings.md` (Lawrence et al. grey-literature surveys, Zittrain et al. link-rot findings, DSpace/IR librarian studies, practitioner community reports, GOV.UK accessibility personas, and the ANU Global Tech Policy Atlas audit).

> **Methodological note:** These four personas are **proto-personas grounded in secondary research and repository telemetry**. Following NN/g and GOV.UK Service Manual guidance, they are designed to be refined and validated through direct interviews with practitioners (see outreach templates in `01-research-and-testing-plan.md`).

---

## Persona 1 — Dr. Hannah Patel (Academic Policy Researcher)

- **Role & Context:** Senior Research Fellow in technology governance at an Australian university. Writes comparative literature reviews, parliamentary submissions, and grant applications combining peer-reviewed papers with international grey literature.
- **Technical & Access Profile:** Heavy user of Zotero, Google Scholar, APO, and Claude/ChatGPT for literature synthesis. Uses a laptop with browser zoom set to **150%–200%** due to mild visual fatigue during long reading sessions; expects clean reflow, readable typography, and clear heading hierarchy.
- **Jobs-to-Be-Done (JTBD):**
  - *When I am conducting a comparative policy review across jurisdictions,* I want to search verified published policy records and inspect full Dublin Core metadata, identifiers, and provenance, *so that I can cite primary sources accurately without link rot or misattributed authors.*
- **Key Goals:**
  1. Discover relevant published policy documents by keyword without wading through unpublished drafts or duplicate entries.
  2. Verify core citation details (`dc.title`, `dc.creator`, `dc.publisher`, `dc.date`, `dc.identifier` Handle/DOI, `dc.source`) and provenance before adding a source to Zotero.
  3. Confirm `dc.rights` / reuse terms before quoting lengthy passages or running AI analysis on a document.
- **Key Frustrations (from research):**
  - Grey-literature PDFs with blank metadata (`Untitled.pdf`), missing publication dates, or wrong language tags.
  - Broken agency URLs (404s) and ambiguous corporate vs. individual authorship.
  - Repositories that bury citation details behind multi-click downloads or fail to clearly distinguish vetted records from drafts.
- **Core Site Journeys (tested in `persona-1-researcher.spec.ts`):**
  1. Land on the public site, confirm clean semantic navigation and WCAG 2.2 AA baseline (zero critical/serious `axe-core` issues, visible focus, 200% zoom reflow).
  2. Search for a policy topic (e.g., via `/search/node`), open a published `publication` record, and verify title, Dublin Core metadata fields, and canonical source/identifier links are visible.
  3. Confirm unpublished drafts (e.g., `needs_review` items) are strictly hidden from public browsing and search results.
  4. Verify that clicking admin/ingest URLs as an unauthenticated researcher is cleanly denied (403) without exposing internal notes or drafts.

---

## Persona 2 — Marcus Chen (Senior Government Policy Analyst)

- **Role & Context:** Senior Policy Officer in a state or federal digital-economy department. Frequently has **2 to 4 hours** to assemble an evidence brief or ministerial talking points on emerging tech regulation (AI safety, data protection, online harms).
- **Technical & Access Profile:** Works primarily on a locked-down government laptop (often with strict browser/PDF policies and occasional **keyboard-only** navigation when jumping rapidly between briefing docs and tabs). Values scannable summaries, fast page loads, and zero clutter. Also experiments with approved AI assistants connected over MCP for rapid evidence lookups.
- **Jobs-to-Be-Done (JTBD):**
  - *When my director asks for an urgent briefing on how other countries regulate an emerging tech issue,* I want to quickly scan trustworthy published summaries, dates, jurisdictions, and source links, *so that I can defend every claim in my brief under scrutiny.*
- **Key Goals:**
  1. Find relevant published policy evidence in under 60 seconds using keyboard-friendly search and clear page headings.
  2. Immediately judge timeliness (`dc.date`), authoritative source (`dc.publisher` / `dc.source`), and scope (`dc.description`) without downloading a 15 MB PDF first.
  3. Trust that every record visible on the public site (or returned via MCP `search_evidence`) has passed editorial review and will not expose internal working drafts or restricted documents.
- **Key Frustrations (from research):**
  - Information overload and slow multi-site searching across fragmented agency portals.
  - Citations that vanish when an overseas ministry redesigns its website.
  - Ambiguous status — not knowing whether a document is an official published regulation, a tentative translation, or an unverified upload.
- **Core Site Journeys (tested in `persona-2-policy-analyst.spec.ts`):**
  1. Navigate from the homepage to search using keyboard-friendly controls (Tab/Enter, visible focus ring, logical skip-to-main-content link).
  2. Execute a rapid search for a policy keyword, verify results render promptly with clear titles/links, and open a matching published publication.
  3. Verify the publication page surfaces key trust cues (title, publication metadata, source/identifier) cleanly without broken images, console errors, or horizontal overflow on smaller viewports.
  4. Verify MCP discovery endpoints (`/.well-known/oauth-protected-resource/mcp` or public route boundaries) behave predictably and never leak unauthenticated private data.

---

## Persona 3 — Claire O'Sullivan (Research & Repository Librarian / Metadata Specialist)

- **Role & Context:** Digital Repository & Metadata Librarian managing grey-literature collections (similar to ANU Open Research or APO). Responsible for ingesting new submissions, harvesting external OAI-PMH / DSpace feeds, preventing duplicate records, and ensuring copyright compliance.
- **Technical & Access Profile:** Power user of DSpace, OAI-PMH, Dublin Core, CSV/OpenRefine, and Drupal admin forms. Expects clear field labels, explicit feedback on retention policies, predictable validation errors, and safe batch controls.
- **Jobs-to-Be-Done (JTBD):**
  - *When new reports arrive individually or in bulk from partner repositories,* I want to ingest them cleanly into unpublished drafts with duplicate detection and strict PDF copyright controls, *so that the catalogue grows steadily without storing infringing PDFs or publishing half-baked metadata.*
- **Key Goals:**
  1. Add a single report quickly via `/evidence/add` (URL, Handle, or PDF) and see the active **PDF Retention Policy** (`extract_and_delete` / `store_hidden` / `store_and_attach`) clearly stated before submitting.
  2. Run controlled bulk harvests via `/evidence/bulk` (OAI-PMH `xoai`/`oai_dc`, DSpace 7 REST, or CSV upload) into unpublished `draft`/`needs_review`.
  3. Catch duplicate submissions automatically (by source ID, URL, or checksum) rather than creating clutter.
  4. Retain the ability to manually attach a cleared file on the standard Drupal edit form when copyright permission is confirmed.
- **Key Frustrations (from research):**
  - Self-archiving forms that publish unverified metadata directly to the live site.
  - Repositories that force storing third-party PDFs despite ambiguous or blank `dc.rights`.
  - Opaque batch imports that fail silently or duplicate hundreds of records on re-run.
- **Core Site Journeys (tested in `persona-3-librarian.spec.ts`):**
  1. Sign in as an authorised cataloguer/librarian and open `/evidence/add`.
  2. Verify the active PDF retention policy banner is prominently displayed, test empty-submission validation (clear inline error message), and submit a new source into `draft` (confirming redirect to the review screen with `PDF stored: no` under `extract_and_delete` and unpublished status).
  3. Re-submit the exact same source URL/ID to confirm duplicate detection warns the librarian and matches the existing draft without creating a duplicate node.
  4. Open `/evidence/bulk`, verify all three bulk ingest modes (**OAI-PMH**, **DSpace 7 REST**, **CSV Upload**) toggle their respective fields cleanly, and run a small offline CSV batch (2 rows) into `needs_review` with clear summary reporting.

---

## Persona 4 — David Nguyen (Editorial Reviewer & AI-Assisted Site Administrator)

- **Role & Context:** Managing Editor and technical steward for Shape Policy's evidence platform. Reviews drafts prepared by librarians, harvesters, or AI assistants (Claude via MCP), verifies licence/rights compliance, publishes approved records, and governs MCP automation safety.
- **Technical & Access Profile:** Comfortable in Drupal admin UIs, OAuth/MCP settings, and AI assistants. Cares deeply about **auditability**, **human-in-the-loop control**, and having a fast **kill-switch** if an AI tool misbehaves.
- **Jobs-to-Be-Done (JTBD):**
  - *When drafts arrive from bulk harvests or AI-assisted cataloguing,* I want to inspect extracted front-matter text alongside Dublin Core metadata and a 5-point QA/licence scorecard — and control exactly which steps AI tools are allowed to perform — *so that published evidence is accurate, legally safe, and always under human control.*
- **Key Goals:**
  1. Triage pending drafts quickly in `/admin/content/evidence-review` using state filters (`Pending`, `Needs review`, `Draft`, `Published`, `Archived`), QA scores, and `dc.rights` badges.
  2. Open `/admin/content/evidence-review/{nid}` to verify AI-generated descriptions and language/date fixes side-by-side against extracted front-matter text, add/verify `dc.rights`, and approve, return to draft, or archive.
  3. Configure autonomy modes (Manual / AI Assisted / Automated), PDF retention policy, explicit `dc.rights` PDF gating, individual MCP tool switches, and the **Emergency Manual Override** kill-switch in `/admin/config/system/policy-evidence-interface-settings`.
- **Key Frustrations (from research):**
  - "Black-box" AI automation without an audit trail, side-by-side source verification, or an immediate way to pause automated writes.
  - Having to jump across three different Drupal config pages to toggle MCP tools, rate limits, and workflow rules.
  - Accidentally publishing records with dead source URLs or unverified copyright status.
- **Core Site Journeys (tested in `persona-4-editor-admin.spec.ts`):**
  1. Open `/admin/content/evidence-review`, verify toolbar links, status filters (`pending`, `needs_review`, `draft`, `published`, `archived`), QA score column, and `dc.rights` indicators.
  2. Open a draft on `/admin/content/evidence-review/{nid}`, verify the side-by-side layout (Source & Extracted Text + Dublin Core & 5-Point QA Scorecard + Citation), record a review note and `dc.rights`, and test transitioning `draft` → `needs_review` → `published` → `archived` (cleanup).
  3. Open `/admin/config/system/policy-evidence-interface-settings`, verify the **Emergency Manual Override** kill-switch, Steps 1–3 mode selectors, **PDF Retention Policy** radios (`extract_and_delete`, `store_hidden`, `store_and_attach`), explicit `dc.rights` checkbox, and **MCP Tool Enable/Disable Controls** section, toggle and verify settings persist (then cleanly restore original settings).

---

## Persona-to-Playwright Coverage Matrix

| # | Persona | Primary Role | Access / Context Need | Key Routes Tested | Playwright Spec |
|---|---|---|---|---|---|
| 1 | **Dr. Hannah Patel** | Academic Policy Researcher | 200% zoom reflow, WCAG 2.2 AA scan, citation accuracy | `/`, `/search/node`, `/node/{published}`, `/evidence/add` (403 check) | `persona-1-researcher.spec.ts` |
| 2 | **Marcus Chen** | Senior Government Policy Analyst | Keyboard-only navigation, fast scanning, trust cues | `/`, `/search/node`, `/node/{published}`, `/.well-known/oauth-protected-resource/mcp` | `persona-2-policy-analyst.spec.ts` |
| 3 | **Claire O'Sullivan** | Research & Repository Librarian | Clear policy banners, validation, deduplication, bulk modes | `/evidence/add`, `/evidence/bulk` (OAI-PMH, DSpace, CSV), `/admin/content/evidence-review` | `persona-3-librarian.spec.ts` |
| 4 | **David Nguyen** | Editorial Reviewer & Site Admin | Side-by-side audit, QA scorecard, kill-switch & MCP toggles | `/admin/content/evidence-review`, `/admin/content/evidence-review/{nid}`, `/admin/config/system/policy-evidence-interface-settings` | `persona-4-editor-admin.spec.ts` |
