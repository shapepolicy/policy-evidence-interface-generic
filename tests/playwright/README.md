# Playwright Persona E2E & Accessibility Tests

Persona-driven Playwright end-to-end and WCAG 2.2 Level AA (`@axe-core/playwright`) tests for the **Policy Evidence Interface** Drupal 11 site.

## Persona Test Suites

| Spec File | Persona | Focus |
|---|---|---|
| `specs/persona-1-researcher.spec.ts` | **Dr. Hannah Patel** (Academic Policy Researcher) | Public discovery, record metadata/citations, 200% zoom reflow, WCAG 2.2 AA, unpublished draft isolation |
| `specs/persona-2-policy-analyst.spec.ts` | **Marcus Chen** (Senior Government Policy Analyst) | Keyboard-only navigation, rapid briefing search latency, MCP OAuth discovery & 401 enforcement |
| `specs/persona-3-librarian.spec.ts` | **Claire O'Sullivan** (Repository Librarian) | `/evidence/add` PDF retention banner & validation, draft creation, `/evidence/bulk` mode switching & CSV deduplication |
| `specs/persona-4-editor-admin.spec.ts` | **David Nguyen** (Editorial Reviewer & Site Admin) | `/admin/content/evidence-review` triage, side-by-side QA scorecard & `dc.rights` transition, Emergency Manual Override kill-switch |

## Setup

```bash
npm install
npx playwright install chromium
```

## Running Against Local DDEV

Personas 1 and 2 run anonymously out of the box:

```bash
PEI_BASE_URL="https://drupal-mcp-dev.ddev.site" npm test
```

To run all 4 personas (including authenticated Librarian & Editor/Admin journeys), supply either `PEI_LOGIN_URL` (from `ddev drush uli`) or `PEI_USER` + `PEI_PASS`:

```bash
PEI_BASE_URL="https://drupal-mcp-dev.ddev.site" \
PEI_LOGIN_URL="$(ddev drush uli --uri=https://drupal-mcp-dev.ddev.site)" \
npm test
```

## Running Against `development.shapepolicy.au`

Because `development.shapepolicy.au` uses Apache HTTP Basic Auth in front of non-MCP pages, pass `PEI_BASIC_AUTH_USER` / `PEI_BASIC_AUTH_PASS` alongside your Drupal login:

```bash
PEI_BASE_URL="https://development.shapepolicy.au" \
PEI_BASIC_AUTH_USER="<http_user>" \
PEI_BASIC_AUTH_PASS="<http_pass>" \
PEI_USER="admin" \
PEI_PASS="<drupal_pass>" \
npm test
```

## Next Stage: AI-Agent Persona Testing with Microsoft Playwright MCP

To let an AI agent (e.g., Claude Code or Claude Desktop) explore the site *as* each persona using accessibility-tree snapshots (`browser_snapshot`) rather than brittle coordinates, register [`microsoft/playwright-mcp`](https://github.com/microsoft/playwright-mcp):

```bash
claude mcp add playwright -- npx @playwright/mcp@latest
```

Then give the agent a persona card from `docs/user-research/03-personas.md` and benchmark task completion, step count, accessibility friction, and error recovery against the rubric in `docs/user-research/01-research-and-testing-plan.md`.
