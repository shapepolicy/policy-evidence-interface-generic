# User Research Findings: Policy Evidence Discovery, Cataloguing & Reuse

**Prepared for:** Harry Rolf (Shape Policy)  
**Prepared by:** Amogh Agarwal (assisted by Gemini / Antigravity)  
**Date:** 24 December 2026  
**Scope:** Secondary user research synthesis across empirical policy-evidence studies, institutional repository literature, practitioner communities (researchers, policy analysts, librarians), and direct empirical audit of the ANU Global Tech Policy Atlas (`col_1885_275548`).

---

## 1. Research Questions

Before designing personas or Playwright test journeys for the Drupal Policy Evidence site (`policy-evidence-interface-generic`), this research investigated five core questions:

1. **How do researchers, policy analysts, and librarians currently find policy reports and grey literature?**
2. **Where do discovery, verification, and citation break down in practice?**
3. **What makes librarians and repository managers reluctant to host third-party PDFs or accept unreviewed self-submissions?**
4. **What accessibility and usability barriers affect people reading or cataloguing policy documents?**
5. **How are these groups beginning to combine reference managers, aggregators, and AI assistants (including MCP)?**

---

## 2. Key Research Themes & Evidence

### Theme 1 — Fragmented Discovery & "Invisible Web" Silos
- Public policy depends heavily on **grey literature** — government reports, discussion papers, regulatory orders, NGO briefings, inquiries, and think-tank working papers published outside commercial academic journals *(Lawrence et al., 2014; Lawrence, 2016)*.
- Unlike peer-reviewed journal articles indexed centrally in Scopus, Web of Science, or PubMed, policy reports live across thousands of agency sub-domains, think-tank microsites, and repository silos.
- Users rely on a patchwork of targeted institutional searches, curated aggregators such as **APO (Analysis & Policy Observatory)**, **Policy Commons**, and **Overton**, newsletter alerts, and backward/forward citation "snowballing" from known reports.
- **Design implication:** The site must provide fast, predictable keyword and metadata search over published records, clear provenance showing which collection/institution a record came from, and clean URLs/citations that work both for human readers and AI assistants.

### Theme 2 — The Grey Literature Metadata Crisis
- Grey literature metadata is routinely incomplete, inconsistent, or missing altogether *(Lawrence et al., 2014; GreyNet / institutional repository studies; practitioner discussions on Reddit `r/AskAcademia`, `r/libraries`, `r/DataHoarder` and Bluesky `#LibrarySky`, `#PolicyAnalysis`)*.
- Recurring practitioner pain points include:
  - **"Untitled.pdf" & broken embedded metadata:** Agencies upload reports named `Final_Report_v3_FINAL(2).pdf` whose internal PDF author reads `Microsoft Word User` or `Adobe Acrobat Distiller`, forcing manual cleanup in Zotero/EndNote.
  - **Corporate vs. personal authorship confusion:** Policy briefs rarely distinguish cleanly between individual authors, commissioning departments, editors, and funding bodies.
  - **Date & language ambiguity:** Upload dates are confused with publication dates, and translated documents are mis-tagged with the original jurisdiction's language.
- **Direct empirical confirmation (ANU Global Tech Policy Atlas audit, Dec 2026):**
  - Across `1,367` OAI-PMH (`col_1885_275548`) and `2,126` DSpace 7 REST records, roughly **44%** of sampled items are non-English (`ja`, `es`, `pt`, `id`, `zh`, `he`, `de`, `ko`).
  - During live Step 5 testing on `development.shapepolicy.au`, **Node 4** (*Amendment to the Cabinet Order to Enforce the Act on the Protection of Personal Information, 2016*) was tagged `dc.language = ja` in the upstream repository even though the document text is an English tentative translation, and `dc.description` was blank.
- **Design implication:** Using **Dublin Core (DCMI)** provides broad cross-repository interoperability (OAI-PMH, DSpace, Zotero, Google Scholar), but **automated ingest alone is not enough** — an AI-assisted cataloguing step plus human QA review is needed to repair missing descriptions, dates, corporate creators, and language tags before publication.

### Theme 3 — Link Rot & Reference Rot Undermine Policy Accountability
- In a landmark empirical study, **Zittrain, Albert, and Lessig (2014)** found that **more than 70%** of URLs cited in major law reviews (*Harvard Law Review*, *JOLT*, *Harvard Human Rights Journal*) and **roughly 50%** of web URLs cited in U.S. Supreme Court opinions suffered from **link rot** (404 / dead links) or **reference rot** (page silently changed).
- Policy agencies restructure frequently after elections and CMS migrations, wiping out report URLs overnight. Policy analysts auditing a prior brief or preparing ministerial advice need stable identifiers (Handles/DOIs), canonical source links, and visibility into whether a source URL actually resolved during ingest.
- **Design implication:** Every record should preserve canonical identifiers (`dc.identifier`, Handles/DOIs), provenance (`dc.provenance`), and a QA scorecard check (`source_backing`) that explicitly warns editors when a source URL failed to fetch (e.g. HTTP 404) and has no extracted text or file backing.

### Theme 4 — PDF Copyright, Licensing & Third-Party Hosting Risk
- Librarians managing DSpace and institutional repositories identify **copyright and licensing compliance** as one of their largest operational risks *(LIBER Quarterly; IFLA; SHERPA/RoMEO guidance)*:
  - Publishers restrict hosting the Version of Record (VoR) or impose embargoes.
  - Grey literature PDFs frequently contain copyrighted charts, photographs, or third-party extracts.
  - **Direct empirical confirmation (ANU Atlas audit, Dec 2026):** `dc.rights` was **blank on 100% of sampled upstream records** (`99/99` OAI-PMH, `50/50` DSpace 7 REST). Only 1 of the first 10 live-harvested items (Node 12, Laws.Africa) carried an explicit `CC-BY-4.0` statement in the text.
- **Design implication:** Defaulting to **`extract_and_delete`** (extracting metadata/front-matter text without retaining third-party PDFs), offering **`store_hidden`** (internal editorial review only) and **`store_and_attach`** as explicit admin choices, and blocking MCP PDF reading when `dc.rights` is blank directly aligns with real library copyright practice.

### Theme 5 — Mediated Deposit Beats Unreviewed Self-Archiving
- Institutional repository studies consistently show that pure unmediated self-archiving leads to severe metadata drift (wrong fields, missing dates, duplicate records, unverified rights), whereas a **lightweight mediated-deposit review queue** dramatically improves catalogue quality while keeping librarian workload manageable *(DSpace / IR workflow literature)*.
- Librarians already rely on batch tools (OAI-PMH, CSV/OpenRefine, CLI scripts) for large collections alongside a simple single-item web form for ad-hoc additions.
- **Design implication:** Separating the workflow into **Step 1 (Add Source — single `/evidence/add` or bulk `/evidence/bulk`) → Step 2 (Draft & Catalogue — manual or AI-assisted via MCP) → Step 3 (Editorial Review Queue `/admin/content/evidence-review` with 5-point QA scorecard & explicit human Publish)** mirrors proven library workflows while preventing unpublished drafts from ever leaking into public search or MCP tools.

### Theme 6 — Accessibility & Scanned PDF Barriers
- Public-sector digital standards (**GOV.UK Service Manual**, **WCAG 2.2 Level AA**) emphasize that accessibility must be tested from Discovery onward across keyboard-only users, screen-reader users, low-vision/zoom users (200%–400% reflow), and neurodivergent/dyslexic users who need predictable layouts and clear language.
- Automated tools (`axe-core`) catch **30%–50%** of accessibility defects (missing labels, heading skips, contrast, ARIA errors); the rest require keyboard walkthroughs and real-user testing.
- In grey literature repositories, flat image-scanned PDFs without OCR lock out both screen-reader users and full-text search — making structured HTML metadata summaries and clear "scanned/non-extractable PDF" ingest warnings essential.

### Theme 7 — Emerging AI & Reference-Manager Workflows
- Across `r/AskAcademia`, `r/libraries`, and `#LibrarySky`, researchers and librarians increasingly pair Zotero/aggregators with LLM front-matter extraction (reading pages 1–3 of a PDF to draft titles, dates, abstracts, and subjects) — **provided** a human can inspect the extracted source text side-by-side and retain full override control.
- Policy analysts want AI tools that cite **verified, published records with stable links** rather than hallucinating citations or pulling unvetted drafts.

### Theme 8 — Direct Hands-On Database Audit Findings (Amogh Agarwal, Dec 2026)
Hands-on evaluation of existing policy and research repositories reinforced three high-impact UX priorities that directly shaped our final 4 personas and feature roadmap:
- **Exact-keyword search rigidity:** Most databases organise material inside rigid taxonomies where users must enter *almost the exact official wording* to retrieve relevant documents—hurting students and cross-disciplinary researchers. **Proposed UX response:** an explicit **Strict vs. Permissive search toggle** (returning partial tag/keyword matches in Permissive mode while strictly enforcing user access levels) plus **access-scoped related document suggestions**.
- **Strict copyright & licensing compliance:** Unclear reuse terms remain a major blocker across grey-literature databases. **Proposed UX response:** preserve `extract_and_delete` PDF retention by default, keep unpublished drafts and unverified PDFs protected, surface explicit rights status inside **highlight-to-cite** citations, and link students to **curated external learning sources** (videos, Google/web articles) rather than improperly hosting third-party material.
- **Outdated UI & workflow friction:** Legacy search screens, poor tablet/touchscreen ergonomics, foreign-language barriers, and manual compliance screening slow down researchers, analysts, students, and journalists alike. **Proposed UX response:** a modern responsive UI (verified at 390px mobile and 200% zoom), a **touch-friendly on-site research board/doc**, **on-demand PDF translation** (where copyright allows), and **compliance-standard-tailored search filtering**.

---

## 3. Summary of Evidence-to-Feature Alignment

| User Research Theme | Primary Affected Group | How the Policy Evidence Site Addresses It | Gaps / Next-Stage Opportunities |
|---|---|---|---|
| Fragmented discovery | Researchers, Policy Analysts | Published catalogue search (`/search/node`), MCP `search_evidence`, Dublin Core display | Faceted filtering (year, jurisdiction, subject, language) & dedicated public discovery homepage (Step 6) |
| Metadata crisis | All groups | Standardized 15-term Dublin Core + AI-assisted Step 2 cataloguing + 5-point QA scorecard | Controlled subject vocabularies & BibTeX/RIS/CSL-JSON citation export |
| Link & reference rot | Researchers, Policy Analysts | Preserves Handles/DOIs (`dc.identifier`), provenance, and flags failed fetches in `source_backing` | Optional web-archive link field (Perma.cc / Wayback Machine) |
| PDF copyright risk | Librarians, Site Admins | `extract_and_delete` default, `store_hidden`, `store_and_attach`, explicit `dc.rights` PDF gate | Per-collection retention overrides & rights-preset dropdown |
| Cataloguing workload | Librarians, Editors | `/evidence/add`, `/evidence/bulk` (OAI-PMH, DSpace, CSV), deduplication, side-by-side review | Bulk approve/triage actions in `/admin/content/evidence-review` |
| Accessibility | All groups (esp. access needs) | Semantic Claro/Olivero markup, WCAG 2.2 AA Playwright + keyboard + axe checks | Real-user testing with assistive technology (stretch goal) |

---

## 4. Sources & References

1. **Lawrence, A., Houghton, J. W., Thomas, J., & Weldon, P. R. (2014).** *Where is the evidence? Realising the value of grey literature for public policy and practice.* Swinburne Institute for Social Research / Analysis & Policy Observatory (APO), ARC Linkage Project *Grey Literature Strategies*. https://apo.org.au/
2. **Lawrence, A. (2016).** *Influence seekers: The production of grey literature for policy and practice.* *Information Services & Use*, and *Where is the evidence? Research publishing and public policy in Australia* (Doctoral Thesis, RMIT University).
3. **Zittrain, J., Albert, K., & Lessig, L. (2014).** *Perma: Scoping and Addressing the Problem of Link and Reference Rot in Legal Citations.* *Harvard Law Review Forum*, 127 Harv. L. Rev. F. 176. https://harvardlawreview.org/ and https://perma.cc/
4. **UK Government Digital Service (GDS).** *GOV.UK Service Manual — User research, Accessibility and assisted digital, Testing for accessibility, and WCAG 2.2 compliance.* https://www.gov.uk/service-manual/helping-people-to-use-your-service/testing-for-accessibility
5. **UK Government Digital Service (GDS).** *Accessibility Personas (GDS Accessibility Empathy Lab profiles).* https://accessibility.blog.gov.uk/
6. **Nielsen Norman Group (NN/g).** *Personas Make Users Memorable for Product Team Members*, *Jobs-to-Be-Done Framework*, *10 Usability Heuristics for User Interface Design*, and *Why You Only Need to Test with 5 Users*. https://www.nngroup.com/articles/ten-usability-heuristics/
7. **W3C Web Accessibility Initiative (WAI).** *Web Content Accessibility Guidelines (WCAG) 2.2.* https://www.w3.org/TR/WCAG22/
8. **Dublin Core Metadata Initiative (DCMI).** *DCMI Metadata Terms.* https://www.dublincore.org/specifications/dublin-core/dcmi-terms/
9. **Institutional Repository & Library Metadata Literature.** DSpace mediated-deposit workflows, Dublin Core vs. MARC21 granularity, copyright/embargo management, and grey literature curation (*LIBER Quarterly*, *IFLA*, *GreyNet International*). https://www.greynet.org/
10. **Practitioner Community Synthesis (2025–2026).** Public discussions of grey literature discovery, PDF metadata cleanup, Zotero/Overton/Policy Commons/APO workflows, and link preservation across Reddit (`r/AskAcademia`, `r/libraries`, `r/DataHoarder`, `r/Archivists`) and Bluesky (`#LibrarySky`, `#OpenAccess`, `#PolicyAnalysis`).
11. **Playwright & Microsoft Playwright MCP Documentation.** Playwright E2E testing, `@axe-core/playwright` accessibility integration, and accessibility-tree browser automation via `microsoft/playwright-mcp`. https://playwright.dev/docs/accessibility-testing and https://github.com/microsoft/playwright-mcp
12. **Primary Repository Audit (Shape Policy, Dec 2026).** Direct inspection of the ANU Open Research *Global Tech Policy Atlas* collection (`19efa5f3-4767-492b-8da4-d755e79be4a0` / OAI-PMH `col_1885_275548`, 1,367 OAI-PMH / 2,126 DSpace 7 REST items). https://openresearch-repository.anu.edu.au/collections/19efa5f3-4767-492b-8da4-d755e79be4a0
