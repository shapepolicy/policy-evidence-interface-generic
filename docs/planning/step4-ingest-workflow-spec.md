# Step 4 — Policy Evidence Ingest & Automation Workflow Design Specification

**Project:** Policy Evidence Interface (Generic Connector) — `shapepolicy/policy-evidence-interface-generic`  
**Prepared by:** Amogh Agarwal (with Gemini / Antigravity) for Harry Rolf (Shape Policy)  
**Date:** 2026-12-22  
**Status:** **Design / Planning Only** (no implementation until reviewed and agreed)  
**Companion Visual Wireframes:** [step4-ui-wireframes.html](step4-ui-wireframes.html) (interactive Claro-styled Drupal UI mockups for all 3 steps + Module Settings)

---

## 0. Executive Summary & Design Philosophy

Bringing evidence into a Drupal policy repository is not just a bulk-import script — it is a **human-friendly publishing workflow** that must work equally well for:
- A **policy researcher or staff member** dropping in a single report PDF or URL in 30 seconds,
- A **partner organisation** contributing a spreadsheet + folder of reports, and
- A **scheduled harvester** pulling hundreds of records from an OAI-PMH or DSpace repository (starting with the **ANU Global Tech Policy Atlas** as our Step 5 test routine).

### The "Self-Driving Car" Autonomy Model

Every one of the **three core workflow steps** has an independent **autonomy dial** that site administrators can turn up, dial back, or put into **Manual override** at any time without changing code:

| Autonomy Mode | Metaphor | Behaviour | Human Role |
| --- | --- | --- | --- |
| **Manual (Level 0)** | Hands on wheel | Zero AI calls. Standard human Drupal forms, manual field entry, manual review & publish. | Drives every action. |
| **Assisted / Co-pilot (Level 1)** | Lane assist & cruise control | AI pre-fills, checks, or suggests with inline **confidence badges & source citations**, but **never saves or advances state without a human click**. | Reviews suggestions and confirms. |
| **Automated / Autopilot (Level 2)** | Highway autopilot with guardrails | Runs automatically via queue/schedule (e.g., auto-extract + AI catalogue into Draft, or auto-publish records that pass strict policy gates). **Hard safety guardrails** always force human review on low confidence, missing `dc.rights`, or duplicate collisions. | Handles exceptions & audits logs; instant **Manual Override** switch available at any time. |

```mermaid
flowchart LR
    subgraph Step1["Step 1: Adding a Source"]
        direction TB
        S1M["Manual: Contributor uploads PDF / pastes URL"]
        S1A["Assisted: URL/DOI lookup + dedup check"]
        S1X["Automated: Scheduled OAI-PMH / REST / Watch folder"]
    end

    subgraph Step2["Step 2: Processing into a Draft"]
        direction TB
        S2M["Manual: Editor fills Dublin Core form"]
        S2A["Assisted: Click 'Draft with AI' -> review inline"]
        S2X["Automated: Queue extracts PDF + AI maps 15 DC fields -> saves Draft"]
    end

    subgraph Step3["Step 3: Reviewing & Publishing"]
        direction TB
        S3M["Manual: Editor checks PDF, rights & publishes"]
        S3A["Assisted: AI QA Checklist flags gaps & licence risk -> Human publishes"]
        S3X["Automated: Policy-gated auto-publish (open licence + high confidence only)"]
    end

    Step1 -->|"Ingest Envelope\n(Source + File/URL)"| Step2
    Step2 -->|"Drupal Draft Node\n(Moderation: Needs Review)"| Step3
    Step3 -->|"Published / Metadata-Only"| MCP["MCP Connector (/mcp)\nClaude, ChatGPT, APIs"]
```

---

## 1. Benchmark Research: What Others Do

Before designing our screens and services, we examined real-world policy repositories and modern Drupal 11 AI workflows:

### 1.1 APO — Analysis & Policy Observatory (`apo.org.au`)
APO's long-running Drupal policy repository proves one critical UX lesson: **separate low-friction submission from rigorous bibliographic cataloguing.**
- **Streamlined Contributor Intake ("Add a Resource"):** Logged-in contributors only supply **Title**, **Resource Type**, **File upload OR external URL**, and optional **Subjects**. Contributors are *intentionally not asked* for author disambiguation, publisher records, persistent identifiers, or copyright statements — reducing form abandonment.
- **Editorial Cataloguing & Moderation Queue:** APO editors verify organisational authorship, policy relevance, and recency, normalize titles (sentence case), link authoritative publisher/author entities, assign hierarchical controlled subjects, and check open-access rights before publishing.
- **Design Takeaway for Shape Policy:** Our **Step 1** should mirror APO's 30-second minimal submission form (plus an optional "Collection / Feed" tab for repositories like ANU Atlas), while **Step 2** automates the heavy bibliographic normalization that APO editors currently do by hand, and **Step 3** gives editors a fast verification & rights-approval view.

### 1.2 ANU Global Tech Policy Atlas (`openresearch-repository.anu.edu.au`, live probe 2026-12-21)
- Supports single user contributions via a web form (`techpolicydesign.au/atlas-contribution`) and bulk deposits via staff contact.
- Exposes sanctioned machine feeds requiring **zero scraping**:
  - **OAI-PMH (`set=col_1885_275548`, `xoai`/`ore`):** `1,367` records with direct PDF download URLs, MD5 checksums, file sizes, and DSpace pre-extracted `TEXT` bundles (`*.pdf.txt`), plus incremental `from`/`until` harvesting.
  - **DSpace 7 REST API (`scope=19efa5f3-...`):** `2,126` records (`759` more than OAI-PMH's current index); `12/12` probed PDFs return HTTP 200 (avg `1.41 MB`, ≈ `3.0 GB` total for all `2,126`).
  - **Real-world messiness our workflow MUST handle:** **~44% non-English** (`ja`, `es`, `pt`, `id`, `zh`, `he`, `de`, `ko`), and **`dc.rights` is blank on 100% of sampled records** (`99/99` OAI-PMH, `50/50` REST) — proving why Step 3 needs an explicit **Rights / Licence Gate**!

### 1.3 Drupal 11 AI Ecosystem (`drupal/ai` + `ai_automators` + `eca`)
- **`drupal/ai`** (Drupal AI Initiative) provides a single **provider-agnostic abstraction** over Anthropic Claude, OpenAI, Google Gemini, Azure OpenAI, and local self-hosted **Ollama** — plus **`ai_observability`** for token, cost, and payload auditing.
- **`drupal/ai_automators`** binds structured LLM extraction directly to Drupal fields (including taxonomy term matching) synchronously or via Drupal Queue.
- **`drupal/eca`** (Event-Condition-Action) + **`ai_integration_eca`** connects Drupal Content Moderation transitions directly to AI evaluation and conditional routing (e.g., auto-flagging missing rights or low confidence to `Needs Review`).
- **Architectural Alignment:** Following Shape Policy's modular principle (`AGENTS.md`), our ingest & cataloguing business logic stays in **plain Drupal services** (`src/Service/Ingest/`) with a clean `EvidenceAiClientInterface` adapter so `drupal/ai` (or a direct HTTP client / n8n webhook) can be swapped without touching domain logic.

---

## 2. Detailed Design Specification — The Three Workflow Steps

### Step 1: Adding a Source

**Goal:** Give humans an effortless, 30-second way to submit a single document *and* give site admins a clean way to register multi-document collections/feeds — feeding everything into one standard **Ingest Submission** entity/envelope.

#### User Interface (Human Paths)
A tabbed Drupal form at `/evidence/add` (accessible to permitted contributors & editors; also reachable from Admin Content):
1. **Tab A — Single Resource (Default, APO-style low friction):**
   - **Drop PDF file** (drag-and-drop, up to configured MB limit) **and/or paste Source URL / DOI / Handle** (`https://...` or `10.xxxx/...` or `hdl:1885/...`).
   - **Optional quick hints** (collapsible / non-blocking): Title override, Collection selector, Resource Type, Submitter note ("Why this matters / licence note").
   - **Live pre-flight check (instant AJAX):** As soon as a URL, DOI, or PDF is provided, Drupal checks for **existing duplicates** (by DOI/Handle, canonical URL, or file SHA-256) and shows a clear banner *"Already in catalogue: Node #42 — Open record or submit as updated version?"*
2. **Tab B — Collection / Repository Feed (Admin / Curator role):**
   - Register or trigger a **Source Connector**:
     - **OAI-PMH Feed** (Base URL, Set Spec e.g. `col_1885_275548`, metadata prefix `xoai`/`oai_dc`, incremental sync schedule, max items per run).
     - **DSpace 7 REST Collection** (Base URL, Collection UUID, batch size).
     - **Bulk CSV/JSON + PDF ZIP Drop** (upload manifest + PDFs for partner collections without an API).
3. **Tab C — AI Discovery / Intake Assist (Optional, only shown when Step 1 is Assisted or Automated):**
   - Paste a **landing page URL** (e.g., a government media release or think-tank page with multiple links) or upload a **raw email/reading list** → AI identifies the primary policy PDF(s) and canonical source link, presenting a checklist for the human to tick before queuing Step 2.

#### Autonomy Behaviour (Step 1)
- **Manual:** Human submits Tab A or triggers Tab B manually. Nothing fetches until submitted.
- **Assisted:** Instant URL/DOI pre-fetch (Crossref/Handle/OpenGraph) previews title + PDF link + duplicate match on the form before the human clicks **Submit to Processing**.
- **Automated:** Scheduled cron / webhook (or optional n8n trigger) harvests configured feeds (`OAI-PMH` / `DSpace` / watch folder / intake mailbox) and creates queued **Ingest Job** items automatically, bounded by a configurable per-run item cap.

#### Technical Implementation (Step 1)
- **Plain Drupal Service:** `IngestSubmissionService` + pluggable `IngestSourceAdapterInterface` (`SingleUploadSource`, `OaiPmhSource`, `DspaceRestSource`, `CsvBundleSource`).
- **Storage:** Lightweight custom content/config entity `evidence_ingest_job` (tracks `source_type`, `source_id`, `source_url`, `file_fid`, `checksum`, `status` [`queued`, `processing`, `draft_ready`, `failed`, `duplicate`], `submitted_by`, `raw_payload`, `error_log`).
- **Queue:** Enqueues job ID into Drupal Queue `policy_evidence_ingest_process` (resumable, polite rate limiting for remote downloads, idempotent upsert via `field_ingest_source_id`).

---

### Step 2: Processing into a Draft & Saving

**Goal:** Turn raw files, URLs, and feed records into a **complete, structured, unpublished Drupal `publication` Draft** with explicit Dublin Core metadata, controlled taxonomy terms, provenance, and transparent AI confidence/audit metadata — **never publishing directly** without passing Step 3.

#### Processing Pipeline (Deterministic First, AI Second)
To keep costs low, accuracy high, and behaviour predictable, deterministic extraction always runs **before** any LLM call:
1. **Acquire & Verify File:** Download PDF (if URL/feed) with size/MIME check and SHA-256/MD5 checksum verification. Skip re-download if checksum matches existing file.
2. **Extract Text & Signals:**
   - Run our existing **`PdfReaderService`** (already built in Step 3!) on pages 1–3 + last page (or use DSpace `TEXT` bundle as fallback if scanned) and record extractability ratio (flag scanned/OCR-needed PDFs!).
   - Parse embedded PDF metadata (`Title`, `Author`, `CreationDate`) and structured source metadata (OAI-PMH `xoai`/`oai_dc`, Crossref/DOI, HTML `<meta name="DC.*">`).
3. **Optional AI Cataloguing (when Step 2 is Assisted or Automated):**
   - Send **only** the extracted front-matter text (e.g., first ~4,000 tokens + existing structured metadata + the site's controlled vocabulary term list) to the configured AI provider (`drupal/ai` or configured provider adapter) with a **strict JSON Schema output**:
     - Standardized `dc.title` (sentence case), `dc.creator[]`, `dc.publisher`, `dc.date` (ISO), `dc.description` (2–3 sentence neutral policy summary), `dc.language` (ISO 639-1), `dc.type`, `dc.coverage` (jurisdiction), `dc.subject[]` (matched strictly to existing vocabulary terms + separate `suggested_new_terms[]` so AI never pollutes taxonomies!), and **`dc.rights` detection** (extracts any explicit CC/Crown copyright statement found in the PDF — returning `null` + `"No explicit licence found"` rather than ever guessing!).
   - Every AI-populated field includes a **`confidence` (`high` / `medium` / `low`)** and **`evidence_quote`** (short excerpt from the PDF showing *why* the AI chose that value).
4. **Save as Drupal Draft Revision:**
   - Uses our existing **`DublinCoreMetadataWriter`** service (Step 3!) to create/update a `publication` node in Content Moderation state **`draft`** (or **`needs_review`** once automated processing finishes).
   - Appends a tamper-evident **`dc.provenance`** line: e.g. `Ingested via OAI-PMH (col_1885_275548); metadata drafted by Claude Sonnet 4 on 2026-12-22 (job #1084)`.
   - Stores field-level AI provenance/confidence JSON in an internal non-MCP field (`field_ingest_ai_report`, hidden via `ContentAccessPolicy::hidden_fields`).

#### Autonomy Behaviour (Step 2)
- **Manual:** Creates a bare `publication` Draft with the uploaded PDF/source metadata only; human editor fills the Dublin Core fields manually in Drupal's node edit form.
- **Assisted:** Opens the `publication` Draft edit form with a **"Draft Metadata with AI"** button (and per-field **"Regenerate"** icons). AI populates fields as preview suggestions with green/amber/red confidence pills; human edits and clicks **Save & Send to Review**.
- **Automated:** Queue worker runs steps 1–4 in the background and automatically moves completed items to **`Needs Review`** (or **`Processing Failed`** with retry button on error). Respects configured daily token/cost cap and pauses gracefully if budget is reached.

#### Technical Implementation (Step 2)
- **Plain Drupal Services (zero MCP imports):**
  - `IngestPipelineService` — orchestrates acquire → extract → normalize → optional AI enrich → save Draft.
  - `EvidenceAiCataloguerInterface` — clean interface with two implementations: `DrupalAiCataloguer` (backed by `drupal/ai`, supporting Claude/OpenAI/Gemini/Ollama) and `NullAiCataloguer` (used in Manual mode and offline tests!).
  - `PdfReaderService` + `DublinCoreNormalizer` + `DublinCoreMetadataWriter` (already built and tested in Step 3!).
- **Observability:** Logs provider, model, token count, latency, and job ID per processed item (visible in Admin Reports alongside `McpActivityLogger`).

---

### Step 3: Reviewing & Publishing

**Goal:** Give human editors a **high-speed, trustworthy review workspace** — where source PDF, drafted Dublin Core metadata, licence/rights checks, and optional AI QA checks sit side-by-side — so reviewing a record takes 30–60 seconds instead of 15 minutes, while keeping strict governance over what AI clients can see.

#### User Interface (Editorial Review Queue & Side-by-Side Inspector)
1. **Review Queue View (`/admin/content/evidence-review`):**
   - Filterable by Collection, Moderation State (`Draft`, `Needs Review`, `Flagged — Rights Missing`, `Published`, `Metadata-Only`, `Archived`), Source Type, Language, and AI Readiness Score (`Ready` / `Needs Attention` / `Blocked`).
   - Supports **batch actions** (e.g., *Approve & Publish Selected*, *Publish as Metadata-Only*, *Run AI Pre-Review*, *Archive*) so vetted bulk harvests like ANU Atlas don't require 1,000 individual clicks.
2. **Side-by-Side Review Workspace (`/admin/content/evidence-review/{node}`):**
   - **Left Pane:** Embedded PDF viewer / extracted Page 1–3 text preview + original Source URL link + provenance timeline.
   - **Right Pane:** Editable Dublin Core metadata cards showing:
     - Origin pill on each field (`Source Feed`, `AI Draft — 94%`, or `Human Edited`) + hoverable evidence quote.
     - **Mandatory Licence & Rights Gate Box:** Highlights `dc.rights` status in green (verified open licence), amber (missing/unverified — warns whether PDF will be exposed or held back under site policy), or red (restricted pattern matched by `ContentAccessPolicy`).
     - **Optional AI Pre-Review / QA Panel:** Automated checklist evaluating:
       1. *Metadata completeness* (title, creator, publisher, date, subjects present?)
       2. *Content–title match* (does the PDF text match the title — catching broken/wrong PDFs!)
       3. *Policy scope & relevance* (matches site's configured collection policy?)
       4. *Licence / rights clarity* (is an explicit reuse licence present?)
       5. *Duplicate / near-duplicate warning*
   - **Action Bar:**
     - **Approve & Publish (Full + PDF)** → transitions to `published` (immediately live in MCP!).
     - **Publish Metadata-Only** → transitions to `published` with `dc.rights` / PDF-restriction flag set so MCP clients can discover, cite, and link to the original source without extracting PDF text.
     - **Return to Draft** (with reviewer note) or **Reject / Archive**.

#### Autonomy Behaviour (Step 3)
- **Manual:** Standard human review in the side-by-side workspace; no AI QA checklist.
- **Assisted (Recommended Default):** AI runs the 5-point QA checklist automatically when a Draft enters `Needs Review` and sorts the queue (`Ready` on top, `Needs Attention` flagged with exact reasons). Human clicks **Approve & Publish** (single or batch).
- **Automated (Opt-in Guardrailed Autopilot):** Items that pass **every** configured policy gate automatically transition to `Published` (or `Published Metadata-Only`), logging the exact gate scorecard in the revision log:
  - *Hard non-bypassable guardrails:* Auto-publish **only** triggers when:
    1. Source is on the admin's **Trusted Source Allow-list** (e.g., vetted OAI-PMH feed),
    2. Required Dublin Core fields are populated above the configured confidence threshold (e.g., ≥ 0.85),
    3. PDF extraction succeeded (or record is intentionally metadata-only), AND
    4. **Licence gate passes** (explicit permitted licence in `dc.rights`, OR admin explicitly opted into `auto_publish_missing_rights_as_metadata_only`).
  - Any item failing any guardrail automatically drops into the human **`Needs Review`** queue!

#### Technical Implementation (Step 3)
- **Drupal Core `content_moderation` + `workflows`:** Workflow `policy_evidence_editorial` with states `draft`, `needs_review`, `published`, `archived` (revisions enabled on `publication` bundle).
- **Plain Drupal Service:** `EvidenceReviewGateService` (evaluates deterministic completeness, PDF health, duplicate, and `ContentAccessPolicy` rights rules, plus optional `EvidenceAiReviewerInterface` QA check).
- **MCP Integration:** Zero changes needed to `ContentAccessPolicy` or our Tool API tools — unpublished drafts remain 100% invisible to Claude/ChatGPT, and the moment an item transitions to `published`, `search_evidence`, `get_dublin_core_metadata`, and `read_node_pdf` serve it immediately!

---

## 3. Module Settings & Configuration UI Design

Harry specifically asked us to design how the **module's settings and configuration** are presented in Drupal Admin so administrators can cleanly turn workflow automation, AI providers, sources, and MCP tools on or off.

### Proposed Unified Admin Area: `/admin/config/policy-evidence`

Organized into **5 clear vertical/horizontal tabs** (matching Drupal 11 Claro conventions and replacing the single crowded settings page):

| Tab | Route | What Administrators Control |
| --- | --- | --- |
| **1. Workflow & Automation** | `/admin/config/policy-evidence/workflow` | **Global "Manual Override" Emergency Kill-Switch**; the **3-step Autonomy Dial** (Manual / Assisted / Automated per step); auto-publish safety guardrails (trusted sources, confidence threshold, mandatory rights check); queue batch size & schedule. |
| **2. AI Integration** | `/admin/config/policy-evidence/ai` | **Provider backend** (`drupal/ai` default provider — Claude / OpenAI / Gemini / Ollama — or External Webhook / n8n); per-step model selection (e.g., fast/cheap model for Step 2 extraction, stronger model for Step 3 QA); editable **system prompts** (stored in config, not code); **daily token & spend cap**; link to AI audit log. |
| **3. Ingest Sources** | `/admin/config/policy-evidence/sources` | Toggle **Contributor Web Form** on/off + allowed roles + max PDF upload MB; manage configured **OAI-PMH / DSpace REST / CSV** feeds (enable/disable, setSpec, schedule, "Run Test Batch (10)" button, last sync status & error counts). |
| **4. MCP Tools, Scopes & Limits** | `/admin/config/policy-evidence/tools` | **One-screen control matrix** for every bridged Tool API & Tool Belt tool (`search_evidence`, `get_dublin_core_metadata`, `read_node_pdf`, `write_dublin_core_metadata`, `entity_list`, `entity_metadata`): **On/Off toggle** (directly updates `mcp_tool_config` status!), **Read/Write badge**, required **OAuth scopes**, **per-tool rate limit**, plus **Global Rate Limit**, **Organisation Tiers**, and link to Activity Log. |
| **5. Metadata & Licence Policy** | `/admin/config/policy-evidence/metadata` | **Repository citation name**; explicit 1-to-1 **Dublin Core (`dc.*`) field mappings**; **Controlled vocabularies** (`subjects`, `jurisdictions`, `resource_types`, `collections`); **Rights & Access Policy** (`require_explicit_rights_for_pdf` toggle, full-record blocked `dc.rights` patterns, PDF-only blocked patterns, disallowed tag IDs, hidden fields). |

> [!TIP]
> Putting the **MCP Tool On/Off switches** (Tab 4) directly over `mcp_server_tool_bridge`'s `McpToolConfig` entities gives site admins one clear Shape Policy dashboard instead of having to hunt across 4 separate Drupal admin menus (`mcp_server_ui`, `mcp_server_tool_bridge`, `simple_oauth`, and `policy_evidence_interface`)!

---

## 4. Implementation Options: All-in-Drupal vs n8n vs Hybrid

| Dimension | Option A: All-in-Drupal (`drupal/ai` + Queue/ECA + Content Moderation) | Option B: n8n-Led External Pipeline | Option C: Hybrid ("Drupal Core + Optional n8n On-Ramp") |
| --- | --- | --- | --- |
| **Core Workflow Steps 1–3** | Built in plain Drupal services (`src/Service/Ingest/`), Drupal Queue API, Content Moderation, and optional `drupal/ai` | Built in external n8n visual flows calling Drupal JSON:API / MCP Tool API | Core Steps 1–3 live in Drupal (same as Option A); n8n connects optionally via authenticated Drupal webhook / Tool API |
| **AI Integration** | Provider-agnostic via **`drupal/ai`** (Claude, OpenAI, Gemini, Ollama) with `ai_observability` logging inside Drupal | n8n AI Agent nodes (Claude, OpenAI, Gemini, Ollama) inside n8n | Drupal handles in-UI Assisted/Automated AI via `drupal/ai`; n8n can optionally run external multi-app AI agents upstream |
| **Human-in-the-Loop UI** | **Best:** Single login, single Drupal Claro UI for submit → AI draft → side-by-side review → publish | **Fragmented:** Editors must jump between Drupal and n8n (or rely on email/Slack approvals) | **Best:** Editors stay 100% in Drupal; n8n only adds external triggers (email inbox, Slack bot, RSS) |
| **Security & Dependency Surface** | **Smallest:** Zero extra server or exposed webhook; PHP dependencies audited by `composer audit` in CI | **Largest:** Separate n8n server to host, patch, back up, and secure with long-lived Drupal OAuth/API credentials | **Zero extra infra until needed** — n8n added only when an organisation wants external multi-app automations |
| **Automated Testing & Modularity** | **Highest:** Plain Drupal services unit-tested with PHPUnit + fixture XML/JSON in CI (matches `AGENTS.md`) | **Lowest:** n8n workflow JSON is difficult to test in PHPUnit/CI and drifts from Drupal schema | **Highest:** All domain logic stays unit-tested in Drupal |
| **Contrib Module Security Note** | `drupal/ai` 1.2.x is **covered by Drupal Security Advisories** (stable 1.x release!); `drupal/eca` 2.x is also **covered**! | n8n is Node.js (separate CVE tracking outside Composer) | Same stable Drupal core security posture as Option A |

### Recommendation for Harry
**Adopt Option C (built as Option A first in Step 5):**
1. Build all three workflow steps, the autonomy dial, and the settings UI **inside Drupal** using plain Drupal services + Drupal core `content_moderation` + Drupal Queue API + **`drupal/ai`** (stable, security-advisory-covered, provider-agnostic so we can plug in Anthropic Claude, Gemini, OpenAI, or local Ollama via config).
2. Expose clean internal Tool API / REST endpoints for Step 1 intake (`submit_evidence_source`) and Step 3 events, so **n8n can be connected as an optional external trigger later** (for example: watching a shared email inbox, Slack channel, or Google Drive folder and dropping items into Step 1) without duplicating any Drupal cataloguing, deduplication, or moderation logic!

---

## 5. How We Will Test This in Step 5 (ANU Tech Policy Atlas Test Routine)

Once this design is approved, Step 5 will validate **both** the human UI and the automated path using the **ANU Global Tech Policy Atlas**:
1. **Exportable `publication` Content Model:** Package the `publication` content type, 15 explicit `field_dc_*` fields, 4 vocabularies, and `policy_evidence_editorial` workflow as reusable config/recipe so both local DDEV and `development.shapepolicy.au` rebuild identically.
2. **Test Run A — Single Human Submission (Manual + Assisted modes):**
   - Upload 1 PDF and submit 1 URL via `/evidence/add` → verify duplicate check → click **Draft with AI** → inspect confidence badges + `dc.rights` flag → approve in the side-by-side Review Workspace → confirm Claude immediately finds & cites it via `/mcp`.
3. **Test Run B — ANU Atlas Smoke Batch (25 records, Automated Step 1 & 2 → Assisted Step 3):**
   - Harvest 25 Atlas items (including English + non-English `ja`/`es`/`zh`) via OAI-PMH `xoai` → verify all 25 land in `Needs Review` (hidden from Claude!) → re-run the same 25 items to prove **0 duplicates & 0 redundant PDF downloads** → test batch approval in the Review Queue → verify Claude finds, cites, and reads PDFs from the approved items.
4. **Test Run C — Larger Atlas Batch (200–500 records, or full 1,367 OAI-PMH / 2,126 REST set)** after checking `drupal-dev` disk space (`df -h`), giving Step 6 a rich multilingual corpus for full-text search & demo.

---

## 6. Amogh's Recommendations & Open Decisions for Harry's Review

After reviewing the APO benchmark, live ANU Open Research data, and Drupal 11 AI / n8n trade-offs, here are **Amogh's proposed recommendations** for Harry's sign-off before Step 5 begins:

1. **Architecture — Hybrid (Option C: Drupal-native core + optional n8n on-ramp):** Build Steps 1–3 inside Drupal using plain services + Queue + Content Moderation + `drupal/ai`, exposing a clean Step 1 intake endpoint so n8n can plug in later for external triggers — unless Harry anticipates non-programmers needing to edit the internal processing logic visually, in which case n8n could take a larger role.
2. **Default AI Provider (via provider-agnostic `drupal/ai`) — Anthropic Claude first, Google Gemini a close second:** Start with **Claude** (consistent with our Step 3 live client testing and strong at careful licence/metadata extraction), with **Google Gemini** (fast/low-cost multilingual PDF extraction) as a close second; `drupal/ai` lets us switch or mix models per step in config without code changes.
3. **Default Autonomy Level — Conservative (Assisted / Co-pilot, between Step 1 & Step 2 levels):** Keep humans firmly in the loop by default (**Step 1 = Assisted**, **Step 2 = Assisted or Automated-into-Draft only**, **Step 3 = Assisted** — never auto-publishing without explicit human sign-off), while keeping all 3 dials + Emergency Manual Override configurable in Settings.
4. **Missing `dc.rights` Policy (ANU Atlas = 100% blank) — Fail-safe Metadata-Only (Preference for Option 2, with Option 3 policy toggle):** Prefer **strict metadata-only** whenever `dc.rights` is blank so unverified third-party PDFs are never extracted by default; expose a clearly labelled `require_explicit_rights_for_pdf` toggle (defaulting **ON**) so PDF extraction only unlocks once a reviewer records an open licence (or explicitly opts in for vetted test records).
5. **ANU Atlas Source & Full Collection Coverage — Ingest the full collection (`2,126` records) rather than a partial subset:** Build the general **OAI-PMH `xoai`** source adapter (universal standard, `1,367` Atlas records) **plus** a **DSpace 7 REST** adapter so all `2,126` Atlas records are captured in the database (after verifying disk space on `drupal-dev` for ~3.0 GB of PDFs, running a 25-record smoke batch first to verify dedup/multilingual handling before queuing the full collection).
6. **Public Repo Note:** Verified `shapepolicy/policy-evidence-interface-generic` is already **Public** (`isPrivate: false`). Composer prompted for a token on `drupal-dev` because `type: vcs` hit GitHub's anonymous REST API rate limit (60 req/hr on shared AWS IPs). Switching `drupal-dev`'s Composer repo entry from `vcs` → `git` removes the temporary GitHub token completely.
