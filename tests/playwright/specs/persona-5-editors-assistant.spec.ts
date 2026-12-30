import { expect, test } from '@playwright/test';
import {
  hasInternalAuth,
  loginAsInternalUser,
  runWcagAudit,
} from '../helpers/site';

/**
 * Internal Persona 1: Maya Brooks — Editor's Assistant / Cataloguing Coordinator
 *
 * Built directly from Amogh's hands-on dev-site testing notes (30 Dec 2026):
 * - Live tests verify /evidence/add (PDF retention banner, validation, draft creation),
 *   /evidence/bulk (OAI-PMH, DSpace 7 REST, CSV mode switching + duplicate skipping),
 *   plain-English HTTP 403 / WAF blocked-PDF guidance & draft-enrichment link,
 *   and WCAG 2.2 AA baseline.
 * - Planned specs (test.fixme) encode auto-filling DC fields from uploaded docs
 *   and the dc.rights preset selector.
 */
test.describe('Internal Persona 1: Maya Brooks (Editor\'s Assistant)', () => {
  test.skip(
    !hasInternalAuth(),
    'Set PEI_USER and PEI_PASS to run authenticated Editor\'s Assistant tests.',
  );

  test('IUS-1.1a: /evidence/add displays active PDF retention policy & validates empty submit', async ({
    page,
  }, testInfo) => {
    await loginAsInternalUser(page);
    await page.goto('/evidence/add', { waitUntil: 'domcontentloaded' });

    await expect(page.getByText(/Active PDF retention policy/i)).toBeVisible();
    await expect(page.getByLabel(/Source URL, Handle, or PDF link/i)).toBeVisible();
    await expect(page.getByLabel(/Upload a PDF document/i)).toBeVisible();
    await runWcagAudit(page, testInfo, 'Editor\'s Assistant — /evidence/add');

    await page.getByLabel(/^Title$/i).fill('');
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
      page.getByRole('button', { name: /Ingest into Draft/i }).click(),
    ]);
    await expect(
      page.getByText(/Provide a Source URL, upload a PDF, or enter a Title/i),
    ).toBeVisible();
  });

  test('IUS-1.1b: Submit single draft into unpublished queue (extract_and_delete), then clean up', async ({
    page,
  }) => {
    await loginAsInternalUser(page);
    await page.goto('/evidence/add', { waitUntil: 'domcontentloaded' });

    const title = `Playwright Assistant Draft (${Date.now()})`;
    await page.getByLabel(/^Title$/i).fill(title);
    await page.getByLabel(/Collection \/ Source Group/i).fill('ANU Global Tech Policy Atlas');
    await page.getByLabel(/Initial editorial state/i).selectOption('draft');
    await page.getByLabel(/Submitter note/i).fill('Added by Maya Brooks (Playwright check).');

    await Promise.all([
      page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
      page.getByRole('button', { name: /Ingest into Draft/i }).click(),
    ]);

    await expect(page).toHaveURL(/\/admin\/content\/evidence-review\/\d+/);
    await expect(page.getByText(/Created unpublished draft #\d+/i)).toBeVisible();
    await expect(page.getByText(/PDF stored: no/i)).toBeVisible();

    // Archive synthetic test draft to keep queue clean.
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
      page.getByRole('button', { name: /^Archive$/i }).click(),
    ]);
    await expect(page.getByText(/moved to "archived"/i)).toBeVisible();
  });

  test('IUS-1.1c: /evidence/bulk switches OAI-PMH, DSpace & CSV modes and deduplicates CSV batches', async ({
    page,
  }, testInfo) => {
    await loginAsInternalUser(page);
    await page.goto('/evidence/bulk', { waitUntil: 'domcontentloaded' });
    await runWcagAudit(page, testInfo, 'Editor\'s Assistant — /evidence/bulk');

    await expect(page.getByLabel(/OAI-PMH endpoint URL/i)).toBeVisible();
    await page.getByLabel(/DSpace 7 REST API Collection/i).check();
    await expect(page.getByLabel(/Collection UUID/i)).toBeVisible();

    await page.getByLabel(/CSV Bulk Upload/i).check();
    const csvBox = page.getByLabel(/Or paste CSV rows directly/i);
    await expect(csvBox).toBeVisible();

    const batchId = Date.now();
    const csv = [
      'title,creator,date,publisher,rights,description',
      `Playwright Assistant CSV A (${batchId}),Maya Brooks,2026,Shape Policy,CC-BY-4.0,Batch test A`,
      `Playwright Assistant CSV B (${batchId}),Maya Brooks,2026,Shape Policy,,Blank rights test B`,
    ].join('\n');

    await csvBox.fill(csv);
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
      page.getByRole('button', { name: /Run Bulk Ingest into Drafts/i }).click(),
    ]);
    await expect(page.getByText(/CSV bulk ingest finished: 2 processed, 2 created/i)).toBeVisible();

    // Re-running identical CSV must skip duplicates.
    await page.goto('/evidence/bulk', { waitUntil: 'domcontentloaded' });
    await page.getByLabel(/CSV Bulk Upload/i).check();
    await page.getByLabel(/Or paste CSV rows directly/i).fill(csv);
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
      page.getByRole('button', { name: /Run Bulk Ingest into Drafts/i }).click(),
    ]);
    await expect(page.getByText(/0 created, 0 updated, 2 duplicates skipped/i)).toBeVisible();
  });

  test('IUS-1.3: Blocked PDF / HTTP 403 URL shows plain-English guidance (no raw HTML) and enrich-draft link', async ({
    page,
  }) => {
    await loginAsInternalUser(page);
    await page.goto('/evidence/add', { waitUntil: 'domcontentloaded' });

    // Submit a URL that deterministically returns HTTP 403 HTML to anonymous Guzzle requests
    // (the site's own protected admin route with a unique query param to avoid collisions).
    const blockedUrl = new URL(`/admin/content/evidence-review?waf_test=${Date.now()}`, page.url()).toString();
    const title = `Playwright Blocked PDF Test (${Date.now()})`;
    await page.getByLabel(/Source URL, Handle, or PDF link/i).fill(blockedUrl);
    await page.getByLabel(/^Title$/i).fill(title);
    await page.getByLabel(/Initial editorial state/i).selectOption('draft');

    await Promise.all([
      page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
      page.getByRole('button', { name: /Ingest into Draft/i }).click(),
    ]);

    await expect(page).toHaveURL(/\/admin\/content\/evidence-review\/\d+/);
    const reviewUrl = page.url();
    const mainText = await page.locator('main').innerText();

    // Plain-English guidance must tell Maya what happened and what to do next — zero raw HTML!
    expect(mainText).toMatch(/Could not download this document automatically/i);
    expect(mainText).toMatch(/download the PDF/i);
    expect(mainText).toMatch(/without creating a duplicate/i);
    expect(mainText).not.toMatch(/<html|<head|<title/i);

    // One-click enrich link must pre-fill Source URL on /evidence/add.
    const enrichLink = page.getByRole('link', { name: /upload the downloaded pdf to enrich this draft/i });
    await expect(enrichLink).toBeVisible();
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
      enrichLink.click(),
    ]);
    await expect(page.getByLabel(/Source URL, Handle, or PDF link/i)).toHaveValue(blockedUrl);
    await expect(page.getByText(/update the existing unpublished draft without creating a duplicate/i)).toBeVisible();

    // Clean up synthetic draft.
    await page.goto(reviewUrl, { waitUntil: 'domcontentloaded' });
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
      page.getByRole('button', { name: /^Archive$/i }).click(),
    ]);
    await expect(page.getByText(/moved to "archived"/i)).toBeVisible();
  });

  test.fixme(
    'IUS-1.2 (Proposed): Uploading a PDF automatically extracts and pre-fills Dublin Core fields',
    async ({ page }) => {
      await loginAsInternalUser(page);
      await page.goto('/evidence/add', { waitUntil: 'domcontentloaded' });
      await expect(page.getByRole('button', { name: /auto-fill fields from document/i })).toBeVisible();
    },
  );

  test.fixme(
    'IUS-1.4 (Proposed): /evidence/add provides standard dc.rights presets and plain-English distinction from Collection Group',
    async ({ page }) => {
      await loginAsInternalUser(page);
      await page.goto('/evidence/add', { waitUntil: 'domcontentloaded' });
      await expect(page.getByLabel(/licence preset|standard licence/i)).toBeVisible();
    },
  );
});
