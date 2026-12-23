import { expect, test } from '@playwright/test';
import {
  hasEditorAuth,
  loginAsEditor,
  runWcagAudit,
} from '../helpers/drupal';

/**
 * Persona 3: Claire O'Sullivan — Research & Repository Librarian
 *
 * Job-to-be-Done:
 * Ingest single reports (/evidence/add) and bulk collections (/evidence/bulk)
 * into unpublished Draft/Needs Review with visible PDF retention policy,
 * automatic duplicate detection, and clean Dublin Core structure.
 */
test.describe('Persona 3: Claire O\'Sullivan (Research & Repository Librarian)', () => {
  test.skip(
    !hasEditorAuth(),
    'Set PEI_USER/PEI_PASS or PEI_LOGIN_URL to run authenticated Librarian journeys.',
  );

  test('3.1 Single submission form displays active PDF retention policy & validates empty submit', async ({
    page,
  }, testInfo) => {
    await loginAsEditor(page);
    await page.goto('/evidence/add', { waitUntil: 'domcontentloaded' });

    await expect(page.getByText(/Active PDF retention policy/i)).toBeVisible();
    await expect(page.getByLabel(/Source URL, Handle, or PDF link/i)).toBeVisible();
    await expect(page.getByLabel(/Upload a PDF document/i)).toBeVisible();

    await runWcagAudit(page, testInfo, 'Add Evidence Source (/evidence/add)');

    // Submitting with no URL, PDF, or title must show a clear inline validation error.
    await page.getByLabel(/^Title$/i).fill('');
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
      page.getByRole('button', { name: /Ingest into Draft/i }).click(),
    ]);
    await expect(
      page.getByText(/Provide a Source URL, upload a PDF, or enter a Title/i),
    ).toBeVisible();
  });

  test('3.2 Submit a new evidence draft, verify unpublished state & PDF policy, then archive', async ({
    page,
  }) => {
    await loginAsEditor(page);
    await page.goto('/evidence/add', { waitUntil: 'domcontentloaded' });

    const uniqueTag = `PW-LIB-${Date.now()}`;
    const testTitle = `Playwright Librarian Test Brief (${uniqueTag})`;

    await page.getByLabel(/^Title$/i).fill(testTitle);
    await page.getByLabel(/Collection \/ Source Group/i).fill('Playwright QA Verification');
    await page.getByLabel(/Initial editorial state/i).selectOption('draft');
    await page.getByLabel(/Submitter note/i).fill('Created by Persona 3 Playwright test.');

    await Promise.all([
      page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
      page.getByRole('button', { name: /Ingest into Draft/i }).click(),
    ]);

    // Redirects to side-by-side review screen with status confirming unpublished draft.
    await expect(page).toHaveURL(/\/admin\/content\/evidence-review\/\d+/);
    await expect(page.getByText(/Created unpublished draft #\d+/i)).toBeVisible();
    await expect(page.getByText(/PDF stored: no/i)).toBeVisible();
    await expect(page.locator('main')).toContainText(testTitle);

    // Clean up: archive the synthetic test draft so the queue stays tidy.
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
      page.getByRole('button', { name: /^Archive$/i }).click(),
    ]);
    await expect(page.getByText(/moved to "archived"/i)).toBeVisible();
  });

  test('3.3 Bulk ingest form switches cleanly between OAI-PMH, DSpace 7 REST & CSV and deduplicates CSV batches', async ({
    page,
  }, testInfo) => {
    await loginAsEditor(page);
    await page.goto('/evidence/bulk', { waitUntil: 'domcontentloaded' });

    await expect(page.getByText(/Active PDF retention policy/i)).toBeVisible();

    // 1. OAI-PMH is visible by default.
    await expect(page.getByLabel(/OAI-PMH endpoint URL/i)).toBeVisible();

    // 2. Switching to DSpace 7 REST reveals UUID & API URL fields.
    await page.getByLabel(/DSpace 7 REST API Collection/i).check();
    await expect(page.getByLabel(/Collection UUID/i)).toBeVisible();

    // 3. Switching to CSV Bulk Upload reveals CSV textarea.
    await page.getByLabel(/CSV Bulk Upload/i).check();
    const csvBox = page.getByLabel(/Or paste CSV rows directly/i);
    await expect(csvBox).toBeVisible();

    await runWcagAudit(page, testInfo, 'Bulk Ingest (/evidence/bulk)');

    // 4. Submit a 2-row offline CSV batch (no remote URLs -> fast & deterministic).
    const batchId = Date.now();
    const csvPayload = [
      'title,creator,date,publisher,rights,description',
      `Playwright CSV Record A (${batchId}),Claire O'Sullivan,2026,Shape Policy Library,CC-BY-4.0,Offline CSV ingest test A`,
      `Playwright CSV Record B (${batchId}),Claire O'Sullivan,2026,Shape Policy Library,,Blank rights test B`,
    ].join('\n');

    await csvBox.fill(csvPayload);
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
      page.getByRole('button', { name: /Run Bulk Ingest into Drafts/i }).click(),
    ]);

    await expect(page).toHaveURL(/\/admin\/content\/evidence-review/);
    await expect(page.getByText(/CSV bulk ingest finished: 2 processed, 2 created/i)).toBeVisible();

    // 5. Re-running the exact same CSV batch must detect duplicates rather than duplicating nodes.
    await page.goto('/evidence/bulk', { waitUntil: 'domcontentloaded' });
    await page.getByLabel(/CSV Bulk Upload/i).check();
    await page.getByLabel(/Or paste CSV rows directly/i).fill(csvPayload);
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
      page.getByRole('button', { name: /Run Bulk Ingest into Drafts/i }).click(),
    ]);
    await expect(page.getByText(/0 created, 0 updated, 2 duplicates skipped/i)).toBeVisible();
  });
});
