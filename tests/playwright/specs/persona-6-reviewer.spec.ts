import { expect, test } from '@playwright/test';
import {
  hasInternalAuth,
  loginAsInternalUser,
  runWcagAudit,
} from '../helpers/site';

/**
 * Internal Persona 2: Dr. Owen Reid — Editorial Reviewer / Metadata & Copyright QA
 *
 * Verifies queue state separation, missing-field flags, grouped DC cards,
 * copyright-vs-publisher clarity, inline summary editing, and transitions.
 */
test.describe('Internal Persona 2: Dr. Owen Reid (Editorial Reviewer)', () => {
  test.skip(
    !hasInternalAuth(),
    'Set PEI_USER and PEI_PASS to run authenticated Reviewer tests.',
  );

  test('IUS-2.1a: Review queue clearly separates draft vs. needs_review and surfaces QA, Missing fields & dc.rights columns', async ({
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
    expect(headers).toContain('Missing fields');
    expect(headers).toContain('dc.rights');

    await runWcagAudit(page, testInfo, 'Reviewer — /admin/content/evidence-review');
  });

  test('IUS-2.1b & IUS-2.2–2.4: Side-by-side review shows grouped DC cards, copyright-vs-publisher helper, inline summary edit & transitions', async ({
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

    // Grouped Summary & Rights cards + plain-English copyright-vs-publisher clarity (IUS-2.2 & IUS-2.3).
    await expect(page.locator('.dc-group-summary')).toBeVisible();
    await expect(page.locator('.dc-group-rights')).toBeVisible();
    await expect(page.getByText(/Publisher attribution is not an open reuse licence/i).first()).toBeVisible();
    await runWcagAudit(page, testInfo, 'Reviewer — Side-by-Side Draft Form');

    // Inline summary edit + dc.rights update + transition draft -> needs_review (IUS-2.4).
    const reviewUrl = page.url();
    await page.getByLabel(/Edit summary \(dc\.description\)/i).fill('Verified summary added inline by Dr. Owen Reid.');
    await page.getByLabel(/Verify or update dc\.rights licence/i).fill('CC-BY-4.0');
    await page.getByLabel(/Editorial review note/i).fill('Checked summary, date, language & rights (Owen Reid Playwright test).');
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
      page.getByRole('button', { name: /Mark Needs Review/i }).click(),
    ]);
    await expect(page.getByText(/moved to "needs_review"/i)).toBeVisible();

    // Confirm inline summary & licence persisted on reload, then archive to clean up.
    await page.goto(reviewUrl, { waitUntil: 'domcontentloaded' });
    await expect(page.locator('main')).toContainText('Explicit licence recorded: CC-BY-4.0');
    await expect(page.locator('.dc-group-summary')).toContainText('Verified summary added inline by Dr. Owen Reid.');
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
      page.getByRole('button', { name: /^Archive$/i }).click(),
    ]);
    await expect(page.getByText(/moved to "archived"/i)).toBeVisible();
  });
});
