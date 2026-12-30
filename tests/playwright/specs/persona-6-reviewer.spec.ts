import { expect, test } from '@playwright/test';
import {
  hasInternalAuth,
  loginAsInternalUser,
  runWcagAudit,
} from '../helpers/site';

/**
 * Internal Persona 2: Dr. Owen Reid — Editorial Reviewer / Metadata & Copyright QA
 *
 * Built from Amogh's hands-on dev-site testing notes (30 Dec 2026):
 * - Live tests verify queue state separation (draft vs. needs_review), side-by-side
 *   review screen, 5-point QA scorecard, citation, dc.rights override, and transitions.
 * - Planned specs (test.fixme) capture neat source/DC cards, copyright-vs-publisher
 *   clarity, and inline summary editing directly inside the review form.
 */
test.describe('Internal Persona 2: Dr. Owen Reid (Editorial Reviewer)', () => {
  test.skip(
    !hasInternalAuth(),
    'Set PEI_USER and PEI_PASS to run authenticated Reviewer tests.',
  );

  test('IUS-2.1a: Review queue clearly separates draft vs. needs_review and surfaces QA & dc.rights columns', async ({
    page,
  }, testInfo) => {
    await loginAsInternalUser(page);
    await page.goto('/admin/content/evidence-review', { waitUntil: 'domcontentloaded' });

    for (const filterLabel of [
      'Pending review (Draft + Needs review)',
      'Needs review',
      'Draft',
      'Published',
      'Archived',
      'All records',
    ]) {
      await expect(page.getByRole('link', { name: filterLabel, exact: true })).toBeVisible();
    }

    const headers = (await page.locator('table thead th').allInnerTexts()).join(' ');
    expect(headers).toContain('State');
    expect(headers).toContain('QA Score');
    expect(headers).toContain('dc.rights');

    await runWcagAudit(page, testInfo, 'Reviewer — /admin/content/evidence-review');
  });

  test('IUS-2.1b: Side-by-side review verifies scorecard, citation, dc.rights update, and state transitions', async ({
    page,
  }, testInfo) => {
    await loginAsInternalUser(page);

    // Create a clean synthetic draft so real editorial drafts stay untouched.
    await page.goto('/evidence/add', { waitUntil: 'domcontentloaded' });
    const title = `Playwright Reviewer Draft (${Date.now()})`;
    await page.getByLabel(/^Title$/i).fill(title);
    await page.getByLabel(/Initial editorial state/i).selectOption('draft');
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
      page.getByRole('button', { name: /Ingest into Draft/i }).click(),
    ]);

    await expect(page.getByText(/Source & Extracted Text/i)).toBeVisible();
    await expect(page.getByText(/Dublin Core Metadata & 5-Point QA Scorecard/i)).toBeVisible();
    await expect(page.getByText(/Formatted citation:/i)).toBeVisible();
    await runWcagAudit(page, testInfo, 'Reviewer — Side-by-Side Draft Form');

    // Update dc.rights and transition draft -> needs_review.
    const reviewUrl = page.url();
    await page.getByLabel(/Verify or update dc\.rights licence/i).fill('CC-BY-4.0');
    await page.getByLabel(/Editorial review note/i).fill('Checked date, language & rights (Owen Reid Playwright test).');
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
      page.getByRole('button', { name: /Mark Needs Review/i }).click(),
    ]);
    await expect(page.getByText(/moved to "needs_review"/i)).toBeVisible();

    // Confirm licence recorded on reload, then archive to clean up.
    await page.goto(reviewUrl, { waitUntil: 'domcontentloaded' });
    await expect(page.locator('main')).toContainText('Explicit licence recorded: CC-BY-4.0');
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
      page.getByRole('button', { name: /^Archive$/i }).click(),
    ]);
    await expect(page.getByText(/moved to "archived"/i)).toBeVisible();
  });

  test.fixme(
    'IUS-2.2 (Proposed): Review page presents formatted source text and grouped Dublin Core cards',
    async ({ page }) => {
      await loginAsInternalUser(page);
      await page.goto('/admin/content/evidence-review', { waitUntil: 'domcontentloaded' });
      await expect(page.locator('.dc-group-summary, .dc-group-rights')).toBeVisible();
    },
  );

  test.fixme(
    'IUS-2.3 (Proposed): Review form clearly distinguishes Publisher attribution from Copyright reuse licence',
    async ({ page }) => {
      await loginAsInternalUser(page);
      await page.goto('/admin/content/evidence-review', { waitUntil: 'domcontentloaded' });
      await expect(page.getByText(/publisher attribution is not an open reuse licence/i)).toBeVisible();
    },
  );

  test.fixme(
    'IUS-2.4 (Proposed): Reviewer can edit dc.description (summary) inline inside the side-by-side review screen',
    async ({ page }) => {
      await loginAsInternalUser(page);
      await page.goto('/admin/content/evidence-review', { waitUntil: 'domcontentloaded' });
      await expect(page.getByLabel(/Edit summary \(dc\.description\)/i)).toBeVisible();
    },
  );
});
