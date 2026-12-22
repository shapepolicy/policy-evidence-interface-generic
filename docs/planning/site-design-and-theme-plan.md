# Policy Evidence Interface — Drupal Site Design & Theme Plan

**Project:** Policy Evidence Interface (`shapepolicy/policy-evidence-interface-generic`)  
**Prepared by:** Amogh Agarwal (with Gemini / Antigravity) for Harry Rolf (Shape Policy)  
**Date:** 2026-12-22  
**Status:** **Planning & Mockup Only** (no theme installed or site layout changed yet)  
**Companion Visual Mockup:** [homepage-mockup.html](homepage-mockup.html) (interactive homepage with 3 switchable Drupal theme previews: CivicTheme, Olivero Subtheme, and Shape Policy Editorial)

---

## 1. How to Present the Project on the Drupal Site

Right now `development.shapepolicy.au` is a blank stock Drupal install. When policymakers, researchers, prospective partners, or reviewers visit the site, it should immediately communicate **what the Policy Evidence Interface is**, let them **search real curated evidence**, and show them **how to connect their own AI assistant (Claude, ChatGPT, Claude Code)** in under two minutes.

### Two Primary Audiences (One Cohesive Site)
1. **Policy Researchers, Editors & Contributors (Humans browsing the web):**
   - Need a clean, authoritative evidence catalogue (similar in clarity to **APO** and **Australian government evidence portals**) to search publications, inspect Dublin Core citations, check licence status, and submit new resources (`/evidence/add`).
2. **AI Users & Partner Technical Teams (Connecting MCP clients):**
   - Need a clear, trustworthy **/connect** page explaining the `/mcp` endpoint, OAuth 2.1 sign-in, read-only vs write scopes, rate limits, and transparent licence/attribution guarantees.

> [!TIP]
> **Built-in `mcp_server` UX win:** The contributed `drupal/mcp_server` module includes a `browser_redirect` setting! If we set `browser_redirect: /connect`, anyone who clicks or pastes `https://development.shapepolicy.au/mcp` into a regular web browser is automatically redirected to our human-friendly **Connect Your AI Client** guide instead of seeing a raw JSON-RPC error!

---

## 2. Proposed Site Map & Information Architecture

```mermaid
flowchart TD
    Home["/  Home Page\nProject intro, live search, Connect AI card,\nFeatured Collections, Recent Evidence, Contribute CTA"]
    Evidence["/evidence  Browse & Search\nStep 6 full-text search + facets\n(Subject, Jurisdiction, Type, Year, Language, Licence)"]
    Collections["/collections  Collections\nCollection landing pages\n(ANU Global Tech Policy Atlas + future repos)"]
    Connect["/connect  Connect via MCP\nEndpoint URL (/mcp), Claude/ChatGPT/Claude Code guides,\nOAuth scopes, available tools & rate limits"]
    Contribute["/evidence/add  Contribute\nStep 1 APO-style single PDF/URL submission\n(plus Feed Connector tab for curators)"]
    About["/about  About & Governance\nOpen standards (MCP, OAuth 2.1, Dublin Core),\nhuman-in-the-loop AI policy, licence rules, GitHub repo"]
    Admin["/admin/content/evidence-review\n& /admin/config/policy-evidence\nEditorial Review Queue & Module Control Panel (Gin 5.x)"]

    Home --> Evidence
    Home --> Collections
    Home --> Connect
    Home --> Contribute
    Home --> About
    Home -. "Curators & Admins" .-> Admin
```

### Home Page Section Breakdown (Visualised in `homepage-mockup.html`)
1. **Top Utility & Navigation Bar:** Site title (*Policy Evidence Interface* · *by Shape Policy*), clean 5-link menu (`Browse Evidence`, `Collections`, `Connect AI`, `Contribute`, `About`), plus `Sign in` / `Admin` link.
2. **Hero + Instant Search Band:**
   - Plain-English headline: *"Structured policy evidence — ready for researchers and AI assistants."*
   - One-sentence explanation of open standards (Dublin Core metadata, verifiable citations, licence-aware PDF access over MCP + OAuth 2.1).
   - Prominent **Search bar** (keyword search + quick topic chips like *Cybersecurity*, *AI Governance*, *Critical Infrastructure*, *Australia*) + secondary button **Connect Claude / ChatGPT →**.
   - Live repository stats strip (e.g., *Records*, *Collections*, *Languages*, *Open MCP Tools*).
3. **Featured Collections Strip:**
   - Card for **ANU Global Tech Policy Atlas** (with provenance, scope, multilingual note, and *Browse Collection →* button) + a second card *"Add Your Organisation's Collection"* explaining OAI-PMH / DSpace / CSV onboarding for partner demos!
4. **"Connect Your AI Client in 60 Seconds" Band:**
   - Shows the live `/mcp` URL with a **Copy URL** button, OAuth 2.1 Dynamic Client Registration badge, and 3 compact cards for **Claude**, **ChatGPT**, and **Claude Code (stdio)** — plus a clear list of enabled read-only tools (`search_evidence`, `get_dublin_core_metadata`, `read_node_pdf`, `entity_list`, `entity_metadata`).
5. **Recent Published Evidence Grid:**
   - Clean editorial cards showing Title, Publisher & Year, Subject pills, Language tag, **Licence badge** (`CC-BY-4.0` vs `Metadata-Only`), and quick actions (*View Record & Citation*, *Read PDF* when permitted).
6. **Transparent Governance & "How It Works" Band:**
   - 3 concise cards mirroring Shape Policy's trust-first positioning (*Human-in-the-Loop Curation*, *Standard Dublin Core & Citations*, *Licence & Access Guardrails*) + **Contribute a Resource** call-to-action.
7. **Footer:** Shape Policy attribution, open-source GitHub repo link, OAuth discovery links (`/.well-known/oauth-protected-resource/mcp`), accessibility & licence notice.

---

## 3. Drupal 11 Theme Comparison & Recommendation

Per `AGENTS.md` dependency rules, **every candidate below is verified compatible with Drupal 11 and covered by the Drupal Security Advisory Policy** (when using stable releases).

### Front-End Themes (Public / Researcher Site)

| Theme | Drupal 11 Status | Security Advisory Coverage | Accessibility | Setup & Maintenance | Best Fit For |
| --- | --- | --- | --- | --- | --- |
| **1. Olivero Subtheme** *(Drupal 11 Core)* | Native in Drupal 11 core | **Covered** (Drupal Core Security Policy) | **WCAG 2.1 AA/AAA** | **Lowest effort:** zero extra Composer package, no Node/Sass build needed — override CSS variables & Twig templates cleanly. | **Fastest MVP & Steps 5–6 demo.** Zero extra dependency surface. |
| **2. CivicTheme** (`drupal/civictheme`) | Full D11 support (`^10.2 \|\| ^11`, SDC-based) | **Covered** (stable 1.x releases, actively monitored) | **WCAG 2.2 AA** audited out of the box | **Medium–High:** rich Australian GovCMS component library; requires Composer install + Node/build step to customise subtheme. | **Production / Australian government & peak-body showcase.** Instant GovCMS/AGDS credibility. |
| **3. Solo** (`drupal/solo`) | Full D11 support | **Covered** (stable releases) | **WCAG 2.1 AA** | **Low:** no-code colour, typography, and multi-region layout settings inside Drupal Admin UI (zero Node build). | **Non-programmer site tuning** without touching CSS/Twig. |
| **4. Radix** (`drupal/radix`) | Full D11 support (Bootstrap 5 + SDC) | **Covered** (stable releases) | Good (Bootstrap 5 baseline) | **Medium:** developer-first starter theme requiring Node/Vite compilation. | Custom bespoke agency front-ends (heavier than needed here). |

### Admin / Editorial Theme (Review Queue & Module Settings)

| Theme | Drupal 11 Status | Security Advisory Coverage | Why Pair It |
| --- | --- | --- | --- |
| **Gin** (`drupal/gin` `^5.0` for Drupal 11.2+) | Full D11 support | **Covered** (stable 5.x releases) | Dramatically upgrades Drupal's editorial workspace (cleaner side-by-side review forms, sticky action bar for Approve/Publish, light/dark mode, matches Drupal CMS standard). |
| **Claro** *(Drupal 11 Core)* | Native in Drupal 11 core | **Covered** (Drupal Core) | Already installed; solid fallback if we want zero contrib admin themes. |

### Recommended Theme Strategy (Two-Stage Path)

1. **Recommended for Immediate Demo (Steps 5–6): Lightweight Olivero Subtheme + Gin `^5.0` Admin Theme**
   - **Front-end:** Create a clean, lightweight custom subtheme of **Olivero** (e.g., `pei_theme` with ~200 lines of CSS custom properties for Shape Policy colours/cards + clean homepage/search Twig layouts). Adds **zero** third-party front-end theme dependencies, zero npm build pipeline, inherits Drupal Core's security coverage, and looks polished immediately.
   - **Admin UI:** Install **Gin `^5.0`** (stable, security-advisory covered) so editors get a crisp modern workspace for our Step 4/5 Editorial Review Queue and Module Settings Control Panel.
2. **Optional Upgrade Path for Public Launch / Gov Demos: CivicTheme**
   - Because **CivicTheme** is rooted in the **Australian Government Design System (AGDS / GovCMS)** and audited to **WCAG 2.2 AA**, it is an outstanding fit if Shape Policy wants the public portal to feel immediately familiar to Australian federal/state departments and peak bodies — and switching to it later is purely a theme-layer change since all our content types and services remain decoupled!

---

## 4. Visual Direction & Palette Options (Testable in Mockup)

The companion [homepage-mockup.html](homepage-mockup.html) lets you preview the exact same homepage structure in **three distinct Drupal theme aesthetics** with one click:
1. **CivicTheme (Australian Gov Editorial):** Deep navy (`#00334e`), crisp teal accent (`#00698f`), high-contrast bordered cards, generous spacing, strong institutional trust.
2. **Olivero Subtheme (Drupal Core Modern):** Clean slate-white canvas, Drupal royal/cobalt accents (`#005a9c`), airy editorial typography, ultra-lightweight feel.
3. **Shape Policy Editorial (Minimal Research Hub):** Deep charcoal-slate (`#14252c`), warm policy teal (`#0f766e`), subtle warm stone background (`#f6f5f1`) — modern policy think-tank / research consultancy vibe.

---

## 5. Questions for Harry & Amogh to Decide (Whenever Ready)

1. **Theme preference:** Start lean with an **Olivero subtheme + Gin 5.x** for the Step 6 demo, or invest early in **CivicTheme** for Australian government / WCAG 2.2 AA polish?
2. **Public framing on the Home Page:** Should the site headline position it primarily as a **generic open-source "Policy Evidence Interface" reference hub** (by Shape Policy), or branded directly as a **Shape Policy Evidence Hub** featuring the ANU Tech Policy Atlas as its first partner collection?
3. **MCP Browser Redirect:** Happy to enable `mcp_server`'s `browser_redirect: /connect` so humans visiting `/mcp` in a browser land cleanly on the Connect AI guide?
