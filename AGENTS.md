# Agent Working Rules — Policy Evidence Interface (Generic)

This repository (`shapepolicy/policy-evidence-interface-generic`) holds Shape Policy's generic, collection-agnostic Drupal MCP connector. It is a separate product from `shapepolicy/policy-evidence-interface` and will not be merged back into the original repository.

## 1. Git, Commits & Releases
- **Remotes:** Push to `origin` (`shapepolicy/policy-evidence-interface-generic`) **only**. `upstream` points to the original repository with push disabled (`no-push`) and `--no-tags`.
- **Authorship & Attribution:** Commit under Amogh's git identity (`Amogh Agarwal <224719692+Amogh1181@users.noreply.github.com>`). Every commit an AI agent helped write MUST end with a trailer crediting the agent:
  ```text
  Assisted-by: Gemini (Google Antigravity)
  ```
- **Commit cadence:** Make small, frequent, atomic commits with clear messages explaining **what changed and why**. Push to `origin` at least daily.
- **No agent GitHub tokens:** Pushes use Amogh's own git credentials on the workstation. Do not store a GitHub token for the agent or connect GitHub in Composio.
- **Tags:** Tag `main` at the end of each completed workplan step (starting with `v0.1.0`) with a short summary of what changed.

## 2. Workplan Order
Follow the Shape Team master workplan in strict order:
1. **Step 1:** Repository setup (`policy-evidence-interface-generic`), `AGENTS.md`, dev site switchover, `v0.1.0` tag.
2. **Step 2:** Upgrade to **Drupal 11.4** and **Drush 13.7** (local DDEV first, then dev server after a DB backup; CI covering Drupal 10 & 11).
3. **Step 3:** Move onto the contributed **`mcp_server`** stack (`mcp_server`, `mcp_server_oauth`, `simple_oauth_21`, `tool`, `tool_belt`, `mcp_server_tool_bridge`, starting from the Agent Access recipe) and test in real AI clients (Claude, ChatGPT, MCP Inspector over HTTP; Claude Code over stdio).
4. **Step 4:** Pause with Harry Rolf to design the general ingest workflow (source harvesting e.g. OAI-PMH, PDFs, licences, upload, cataloguing, review/approval, tooling choice).
5. **Step 5:** Build the ingest workflow and test it by importing the ANU Global Tech Policy Atlas collection.
6. **Step 6:** Full-text catalogue search with Dublin Core facets, subject/collection resources, and demo.

**Deferred until after the demo:**
- Passage search / RAG stays out of `main` (on a separate branch if explored) until after the Step 6 demo.
- General ingest workflow implementation waits for the Step 4 design pause.

## 3. Modular Architecture Rules (Standing Principle)
- **Plain Drupal evidence services:** All domain logic (PDF text extraction, Dublin Core metadata normalization & citations, evidence search, licence/access policy, rate limiting, activity logging) lives in plain Drupal services with **no MCP SDK or Tool API imports**.
- **Thin adapters:** Each Tool API adapter maps inputs and outputs to one service call and holds no content/business logic. Replacing `mcp_server` with another MCP server must require zero changes to the evidence services.
- **Independent service tests:** Every evidence service has its own unit/kernel tests that run without an MCP server. Access-control tests must be written from the access rules (unpublished items, disallowed tags, each licence rule, each scope), not from implementation assumptions.
- **Shared reuse:** `mcp_server` ResourceProvider plugins and transport middleware (`mcp_server.transport_middleware`) call the same evidence services as the Tool API adapters.
- **Dublin Core consistency:** Use consistent Dublin Core / DCMI Terms output. Once a field mapping is explicitly configured in Drupal Admin, follow that mapping without guessing fallback fields.

## 4. Dependency Security (Standing Principle)
- Pin exact versions (`composer.lock` committed on site builds; exact constraints reviewed deliberately for pre-1.0 packages like `mcp/sdk` and alpha/beta Drupal modules).
- Run `composer audit` in CI and check Drupal.org security advisories before every dependency update.
- Review release notes, run automated tests, and log each dependency update before deploying to the development site.
- Maintain a list of modules in use, their versions, and whether they have Drupal security advisory coverage.
- Offer general improvements (such as full-text search or PDF/file reading) upstream to Tool Belt where appropriate.

## 5. Logging, Slack & Secret Hygiene
- **Never** commit or post passwords, private keys, OAuth secrets, API tokens, or server IP addresses in git, Slack, or Google Drive logs.
- **Slack updates:** Link directly to commits in `shapepolicy/policy-evidence-interface-generic`, state clearly what changed, what was checked by hand, what comes next, and any blockers.
- **Shared Drive `LOG.md`:** Any update to files in the Shape Team MCP connector folder must be recorded at the bottom of `LOG.md` using the folder's entry format (`Done`, `Why`, `Links`, and optional `Decided`/`Next`).
