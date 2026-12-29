# Playwright Persona Test Suite (Draft for Review)

Runnable Playwright E2E + WCAG 2.2 AA (`@axe-core/playwright`) scripts written from scratch for our four personas:

| Persona | Role | Spec File |
|---|---|---|
| **Dr. Priya Subramanian** | Academic Tech Policy Researcher | `specs/persona-1-researcher.spec.ts` |
| **Liam Gallagher** | Senior Government Policy Analyst | `specs/persona-2-policy-analyst.spec.ts` |
| **Chloe Tan** | Honours Public Policy & Law Student | `specs/persona-3-student.spec.ts` |
| **Samira Al-Mansoor** | Investigative Tech & Policy Journalist | `specs/persona-4-journalist.spec.ts` |

## Run Locally (DDEV)

```bash
npm install
npx playwright install chromium
PEI_BASE_URL="https://drupal-mcp-dev.ddev.site" npm test
```

## Run Against `development.shapepolicy.au`

```bash
PEI_BASE_URL="https://development.shapepolicy.au" \
PEI_BASIC_AUTH_USER="<http_user>" \
PEI_BASIC_AUTH_PASS="<http_pass>" \
npm test
```
