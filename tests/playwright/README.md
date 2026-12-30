# Playwright Persona Test Suite (7 Personas: 4 External + 3 Internal)

Runnable Playwright E2E + WCAG 2.2 AA (`@axe-core/playwright`) scripts covering both **public/external** users and **internal editorial** staff on the Policy Evidence Interface Drupal site.

| # | Persona | Group | Role | Spec File |
|---|---|---|---|---|
| 1 | **Dr. Priya Subramanian** | External | Academic Tech Policy Researcher | `specs/persona-1-researcher.spec.ts` |
| 2 | **Liam Gallagher** | External | EL1 Senior Policy Officer, Australian Public Service (APS) | `specs/persona-2-policy-analyst.spec.ts` |
| 3 | **Chloe Tan** | External | Honours Public Policy & Law Student | `specs/persona-3-student.spec.ts` |
| 4 | **Samira Al-Mansoor** | External | Investigative Tech & Policy Journalist | `specs/persona-4-journalist.spec.ts` |
| 5 | **Maya Brooks** | Internal | Editor's Assistant (Ingest & Cataloguing) | `specs/persona-5-editors-assistant.spec.ts` |
| 6 | **Dr. Owen Reid** | Internal | Editorial Reviewer (QA, Licensing & Fact-Checking) | `specs/persona-6-reviewer.spec.ts` |
| 7 | **Tessa Kowalski** | Internal | Managing Editor (Bulk Governance & Site Settings) | `specs/persona-7-editor.spec.ts` |

## Latest Live Verification (Local DDEV, 2026-12-30)

- **18 passed**, **19 skipped (`test.fixme` planned feature specs)**, **0 failed** in `37.3s` (Chromium + `@axe-core/playwright` WCAG 2.2 AA).
- External specs (`persona-1..4`) run anonymously against the live site.
- Internal specs (`persona-5..7`) log in using `PEI_ADMIN_USER` / `PEI_ADMIN_PASS` (or automatically skip cleanly if not provided).

## Run Locally (DDEV)

```bash
npm install
npx playwright install chromium

# External personas only (anonymous)
PEI_BASE_URL="https://drupal-mcp-dev.ddev.site" npm run test:external

# All 7 personas (external + internal)
PEI_BASE_URL="https://drupal-mcp-dev.ddev.site" \
PEI_ADMIN_USER="<drupal_user>" \
PEI_ADMIN_PASS="<drupal_pass>" \
npm test
```

## Run Against `development.shapepolicy.au`

```bash
PEI_BASE_URL="https://development.shapepolicy.au" \
PEI_BASIC_AUTH_USER="<http_user>" \
PEI_BASIC_AUTH_PASS="<http_pass>" \
PEI_ADMIN_USER="<drupal_user>" \
PEI_ADMIN_PASS="<drupal_pass>" \
npm test
```
