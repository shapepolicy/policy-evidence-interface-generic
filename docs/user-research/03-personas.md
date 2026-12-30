# Policy Evidence Site — 4 User Personas & User Stories

**Prepared by:** Amogh Agarwal (from scratch, grounded in hands-on research of policy & evidence repositories)  
**Updated:** 29 December 2026  
**Companion visual page:** Open `personas-profiles.html` in any browser to view the illustrated character-profile cards with portraits (and print to PDF).

---

## Key Research Themes Shaping All 4 Personas

Based on hands-on evaluation of existing policy databases and institutional repositories, four recurring issues stood out:
1. **Rigid organisation & exact-keyword search traps:** Most sites organise reports inside narrow institutional taxonomies and require users to guess *almost the exact official title or jargon* to get relevant results.
2. **Copyright & licensing risk:** Policy reports and grey literature frequently lack clear reuse licences; hosting or exposing third-party PDFs without explicit rights creates real copyright liability, and users themselves need clear licence cues before quoting or reusing material.
3. **Outdated UI & clunky search mechanics:** Dense, legacy interfaces with hidden/duplicate search boxes, weak tablet/touch/mobile layouts, and poor scannability slow users down.
4. **Trust, provenance & link stability:** Users need to know whether a document is a verified published record (not an unvetted draft), who published it, when it was issued, and where the authoritative primary source lives.

---

## Persona 1 — Dr. Priya Subramanian (Academic Tech Policy Researcher)

- **Age:** 38 | **Location:** Melbourne, Australia
- **Role:** Senior Research Fellow, Digital Governance & Regulation (University of Melbourne)
- **Devices & Setup:** Laptop + touchscreen laptop / tablet at 150%–200% zoom
- **Tech Comfort:** High (Zotero, Google Scholar, institutional repositories, Claude/MCP)

### Headline User Story
> **As an academic tech policy researcher**, I want to discover related policy documents across jurisdictions, highlight passages to generate instant copyright-safe citations, and organise my findings on an on-site research board, **so that** I can conduct thorough comparative reviews without fighting rigid keyword databases or scattered browser tabs.

### Character Profile & Background
Priya leads comparative policy studies examining how governments across the Asia-Pacific and Europe regulate AI, data protection, and online platforms. She combines peer-reviewed literature with government grey literature (regulatory orders, discussion papers, parliamentary inquiries). She frequently works across a touchscreen laptop and tablet at 150%–200% zoom and keeps her citations strictly organised in Zotero.

### Goals
- Discover relevant published policy documents without needing to guess exact agency wording, and immediately see **suggested related documents** sharing similar topics/keywords (strictly within her access level).
- **Highlight text** inside a record/document and trigger an **automatic citation** option (with structured Dublin Core metadata and clear copyright/licence status).
- **Bulk export** a set of search or board results as **BibTeX / RIS / CSV** to import directly into **Zotero** or **NVivo** for systematic literature reviews.
- Organise saved documents, notes, and AI/research conversations cleanly in an **on-site research board / workspace doc**, optimised for **tablets and touchscreen laptops**.

### Frustrations
- Legacy repositories where typing `"privacy"` misses a report titled *"Act on the Protection of Personal Information"* because search only matches exact terms.
- Blank or ambiguous copyright notices—she must not breach third-party copyright in published academic work.
- Having to manually copy citations and juggle separate note apps while reading on a tablet or touchscreen laptop.

### User Stories
1. **US-1.1 (Keyword & Topic Discovery — *Live*):** *As an academic researcher, I want to search published policy evidence using plain-language keywords and immediately open structured records, so that I don't waste time guessing exact agency titles.*
2. **US-1.2 (Highlight-to-Cite — *Proposed Feature*):** *As an academic researcher, I want to highlight a passage of text and select an option to automatically generate a formatted citation (including title, author/publisher, date, identifier, and rights status), so that I can cite accurately without manual copy-paste errors.*
3. **US-1.3 (Access-Scoped Related Document Suggestions — *Proposed Feature*):** *As an academic researcher viewing a document, I want the site to suggest other documents sharing similar topics and keywords—strictly limited to records within my access level—so that I uncover relevant cross-jurisdictional evidence without leaking restricted items.*
4. **US-1.4 (Touch-Friendly On-Site Research Board / Doc — *Proposed Feature*):** *As an academic researcher working on tablets and touchscreen laptops, I want an on-site board/document workspace where I can pin records and organise my research notes and conversations cleanly, so that all my synthesis stays in one convenient place.*
5. **US-1.5 (Bulk Citation & Dataset Export — *Proposed Feature*):** *As an academic researcher conducting a systematic review, I want to bulk-export a filtered set of published records as BibTeX, RIS, or CSV (metadata + persistent identifiers + rights status), so that I can import the entire batch straight into Zotero or NVivo without saving items one by one.*
6. **US-1.6 (Copyright, Draft Safety & 200% Zoom Readability — *Live*):** *As an academic researcher, I want unpublished drafts hidden, copyright-unverified PDFs kept protected, and pages readable at 200% zoom (WCAG 2.2 AA), so that my research stays compliant and comfortable.*

---

## Persona 2 — Liam Gallagher (EL1 Senior Policy Officer, Australian Public Service)

- **Age:** 34 | **Location:** Canberra, ACT, Australia
- **Role:** Executive Level 1 (EL1) Senior Policy Officer, Digital Economy & Cyber Policy (Commonwealth Department, Australian Public Service)
- **Devices & Setup:** Locked-down APS corporate laptop (PSPF / ACSC ISM managed), keyboard-first workflow
- **Tech Comfort:** Moderate–High (MS Word Ministerial templates, Excel evidence matrices, keyboard shortcuts, approved AI/MCP tools)

### Headline User Story
> **As an APS EL1 senior policy officer preparing Question Time Briefs, Senate Estimates packs, and Ministerial submissions**, I want to rapidly find, translate, filter against Australian & international compliance standards, and bulk-export verified public policy records as a briefing table, **so that** my advice survives EL2/Deputy Secretary sign-off, FOI requests, and Parliamentary Library scrutiny on tight deadlines.

### Character Profile & Background
Liam works in a Commonwealth department in Canberra where the daily rhythm is driven by **Parliamentary sitting weeks**, **Question Time Briefs (QTBs)**, **Senate Estimates** preparation, **Inter-Departmental Committees (IDCs)**, and **National Cabinet** papers. Every brief he writes passes through a strict APS clearance chain (`EL1 → EL2 → Assistant Secretary → Deputy Secretary → Minister's Office`) and must adhere to the **APS Values** (impartial, apolitical, evidence-based) and remain auditable under **Freedom of Information (FOI)** and **Parliamentary Library** checks. Working under the **Protective Security Policy Framework (PSPF)** and **ACSC Information Security Manual (ISM)** on a locked-down government laptop, he avoids downloading unvetted third-party PDFs, frequently compares Commonwealth vs. State/Territory and Five Eyes/OECD/Indo-Pacific policy (where ~44% of ANU Atlas items are non-English), and wants to export clean evidence tables straight into Word/Excel briefing appendices.

### Goals
- Locate authoritative published policy evidence in under 60 seconds using fast keyboard-friendly search during Parliamentary sitting weeks.
- **Translate non-English policy PDFs/documents** (when permitted by copyright/licence rules) to compare Indo-Pacific and OECD regulations quickly.
- **Supply a list of compliance standards** (e.g., ACSC ISM, PSPF, Privacy Act 1988, Essential Eight, ISO 27001, EU AI Act) so search results are **tailored and prioritised to those standards**.
- **Bulk export a filtered set of records (CSV / Word-ready citation matrix)** to paste directly into an Excel comparison sheet or Ministerial/Senate Estimates briefing appendix.
- Rely on strict OAuth/MCP access controls and copyright-safe metadata views compatible with APS ICT security rules.

### Frustrations
- Outdated, slow repository UIs with hidden/duplicate search bars when a Minister's Office asks for a QTB update in 90 minutes.
- Hitting foreign-language legislation with no built-in translation workflow when preparing an Indo-Pacific/OECD comparative table for an IDC.
- Copying citations one by one into a Senate Estimates evidence matrix instead of exporting a clean batch with verified persistent URLs (critical for FOI auditability).

### User Stories
1. **US-2.1 (Rapid Keyboard Search — *Live*):** *As an APS policy officer on a Question Time Brief deadline, I want to navigate and run a keyword search using only the keyboard (Tab + Enter) with results returning in under 5 seconds, so that I can gather evidence fast.*
2. **US-2.2 (On-Demand PDF / Document Translation — *Proposed Feature*):** *As an APS policy officer comparing Indo-Pacific and OECD regulations, I want an option to translate non-English policy PDFs or extracted text (subject to copyright/licence permissions), so that I can review foreign legislation without leaving my locked-down browser.*
3. **US-2.3 (Compliance-Standard-Tailored Results — *Proposed Feature*):** *As an APS policy officer, I want to enter or select a list of compliance standards (e.g., ACSC ISM, PSPF, Privacy Act, ISO 27001, EU AI Act) so the site caters and ranks search results against those standards, saving hours of manual screening.*
4. **US-2.4 (Bulk Briefing-Pack Export — *Proposed Feature*):** *As an APS policy officer preparing a Senate Estimates pack or Ministerial appendix, I want to bulk-export a filtered set of verified records as CSV or a clean citation table (with persistent source links and licence status), so that I can drop them straight into Excel/Word for EL2 and Deputy Secretary clearance.*
5. **US-2.5 (Copyright-Safe Metadata & Governed MCP Access — *Live*):** *As an APS policy officer under PSPF/ISM ICT controls, I want clean metadata-first views without improperly re-hosted PDFs, and MCP endpoints that enforce OAuth discovery while blocking unauthenticated `/mcp` calls with HTTP 401.*

---

## Persona 3 — Chloe Tan (Honours Public Policy & Law Student)

- **Age:** 22 | **Location:** Canberra, Australia
- **Role:** Final-Year Honours Student in Public Policy & Law (Australian National University)
- **Devices & Setup:** Laptop + smartphone / tablet on campus
- **Tech Comfort:** High on modern web/mobile apps; low familiarity with archaic library query syntax

### Headline User Story
> **As a university policy and law student**, I want to toggle between strict and permissive search modes (within my access level) and be pointed toward helpful external learning resources like videos and articles, **so that** I can explore unfamiliar policy topics without getting trapped by exact-keyword dead ends.

### Character Profile & Background
Chloe is researching comparative online-safety and platform-governance legislation for her 15,000-word honours thesis. Unlike senior bureaucrats, she does not already know exact statutory titles or institutional acronyms. She works across her laptop and phone and wants modern, forgiving search controls, clear mobile layouts, and reputable external primers that help her understand complex regulations without breaching copyright.

### Goals
- Switch between **Strict search** (exact/all terms & tags) and **Permissive search** (broader matches returning documents that share *even some* of the chosen tags or criteria), **always strictly within her access level**.
- Receive curated pointers to **external sources not hosted on the site** (such as explainer videos, reputable web/Google Scholar articles, and official guides) when building background understanding.
- Read clean, modern pages on mobile/narrow viewports and cite primary sources responsibly.

### Frustrations
- Rigid databases where missing one exact term or tag returns `"0 results"` and leaves students stuck.
- Outdated, cramped layouts that break horizontally on phones or tablets.
- Having to bounce back and forth between the repository, YouTube, and Google just to understand what a policy framework means, while worrying about copyright and citation rules.

### User Stories
1. **US-3.1 (Strict vs. Permissive Search Toggle — *Proposed Feature*):** *As a student who may not know exact statutory titles, I want an option to choose between Strict search (all criteria match) and Permissive search (returns results matching even some of my tags/keywords)—strictly respecting my access level—so that I don't miss relevant documents.*
2. **US-3.2 (External Learning Pointers — *Proposed Feature*):** *As a student building background knowledge on a topic, I want the site to point me toward curated external sources not hosted on the site (such as explainer videos and relevant web/Google articles), so that I can learn context quickly while the site stays copyright-safe.*
3. **US-3.3 (Friendly Entry & Zero-Results Recovery — *Live*):** *As a student new to policy databases, I want a clean, error-free homepage and helpful zero-results feedback with an accessible "About searching" guide whenever a narrow query misses.*
4. **US-3.4 (Mobile Readability & Read-Only Safety — *Live*):** *As a student studying across devices, I want pages to reflow cleanly at 390px mobile width with zero horizontal overflow, and admin/bulk editorial pages cleanly blocked.*

---

## Persona 4 — Samira Al-Mansoor (Investigative Tech & Policy Journalist)

- **Age:** 31 | **Location:** Sydney, Australia
- **Role:** Technology & Public Affairs Reporter (National News Desk)
- **Devices & Setup:** Newsroom desktop + mobile browser on the go
- **Tech Comfort:** High (FOI/government portals, fact-checking tools, rapid browser workflows)

### Headline User Story
> **As an investigative tech and policy journalist**, I want fast, reliable search that returns verified primary policy records with clear dates, publishers, source links, and copyright status, **so that** my fact-checking and legal teams can clear stories accurately before print or broadcast deadlines.

### Character Profile & Background
Samira covers AI governance, privacy breaches, and digital platform regulation for a national newsroom. She works under tight daily filing deadlines and relies on primary policy documents to fact-check ministerial claims and corporate press releases. Her newsroom's legal team is strict about copyright clearance (never republishing copyrighted third-party PDFs verbatim without permission) and verifying that a document is officially published rather than an internal draft.

### Goals
- Quickly locate and verify a primary policy record by keyword or jurisdiction before a broadcast/print deadline.
- Confirm authoritative provenance (publisher, issue date, persistent identifier/source link) so fact-checkers can trace every claim.
- Know with certainty that the site exposes only vetted, published records—never unapproved internal drafts or uncopyrighted full-text dumps.

### Frustrations
- Clunky, slow government/policy portals where basic searches take multiple clicks or error out under deadline.
- Ambiguous publication status—worrying whether a linked document is an official release, a draft, or an unverified translation.
- Repositories that hide source URLs or dump copyrighted PDFs with no licence information, triggering legal review delays.

### User Stories
1. **US-4.1 (Deadline Fact-Check Search — *Live*):** *As an investigative journalist on deadline, I want fast, reliable search that returns matching published policy records cleanly with zero server errors, so that I can verify claims quickly.*
2. **US-4.2 (Primary Source & Attribution Clarity — *Live*):** *As a journalist, I want each record page to present a clear heading, structured metadata, and traceable provenance/source information, so that my fact-checking desk can confirm the primary source.*
3. **US-4.3 (Bulk Timeline / Fact-Check Export — *Proposed Feature*):** *As an investigative journalist tracking a multi-year regulatory story, I want to bulk-export a filtered set of primary policy records as CSV (title, publisher, date, source URL, rights status), so that I can build a verifiable chronological timeline in Google Sheets for my editor and legal desk.*
4. **US-4.4 (Strict Draft & Admin Confidentiality — *Live*):** *As a journalist relying on verified public sources, I want unpublished drafts, review queues, and internal activity logs strictly blocked from public access and search, so that unverified draft text never leaks.*
5. **US-4.5 (Copyright-Compliant Clean Presentation — *Live*):** *As a journalist working with newsroom legal counsel, I want the site to respect copyright (no unauthorised third-party PDF hosting when rights are unclear) and render clean, accessible text without console errors or layout breakage.*

---

## Persona-to-Playwright Test Coverage

| Persona | Role | Live Tests (Passing Now) | Planned Feature Acceptance Tests (`test.fixme`) | Playwright Spec File |
|---|---|---|---|---|
| **Dr. Priya Subramanian** | Academic Tech Policy Researcher | Search & record cues, draft/403 isolation, 200% zoom + WCAG 2.2 AA | Highlight-to-cite, access-scoped related docs, touch-friendly research board | `playwright/specs/persona-1-researcher.spec.ts` |
| **Liam Gallagher** | Senior Government Policy Analyst | Keyboard Tab + <5s Enter search, metadata view, MCP OAuth / 401 guard | On-demand PDF translation, compliance-standards filter/ranking | `playwright/specs/persona-2-policy-analyst.spec.ts` |
| **Chloe Tan** | Honours Public Policy & Law Student | Homepage + WCAG 2.2 AA, zero-results & search help, 390px mobile reflow, 403 guards | Strict vs. permissive search toggle (access-scoped), curated external videos/articles | `playwright/specs/persona-3-student.spec.ts` |
| **Samira Al-Mansoor** | Investigative Tech & Policy Journalist | <5s fact-check search + zero internal-note leaks + WCAG 2.2 AA, review queue & log 403 guards | — *(all 4 core stories already verified live)* | `playwright/specs/persona-4-journalist.spec.ts` |
