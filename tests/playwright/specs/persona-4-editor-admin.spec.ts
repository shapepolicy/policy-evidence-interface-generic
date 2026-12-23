import { expect, test } from '@playwright/test';
import {
  hasEditorAuth,
  loginAsEditor,
  runWcagAudit,
} from '../helpers/drupal';

/**
 * Persona 4: David Nguyen — Editorial Reviewer & AI-Assisted Site Administrator
 *
 * Job-to-be-Done:
 * Triage pending drafts in /admin/content/evidence-review, inspect extracted
 * front-matter text alongside Dublin Core metadata & the 5-point QA scorecard,
 * enforce licence/rights checks before publishing, and govern MCP autonomy
 * modes, PDF retention policy, and the Emergency Manual Override kill-switch.
 */
test.describe('Persona 4: David Nguyen (Editorial Reviewer & AI-Assisted Admin)', () => {
  test.skip(
    !hasEditorAuth(),
    'Set PEI_USER/PEI_PASS or PEI_LOGIN_URL to run authenticated Editor/Admin journeys.',
  );

  test('4.1 Editorial review queue exposes filters, QA scores, and dc.rights badges', async ({
    page,
  }, testInfo) => {
    await loginAsEditor(page);
    await page.goto('/admin/content/evidence-review', {
      waitUntil: 'domcontentloaded',
    });

    await expect(page.getByRole('link', { name: /\+ Add evidence source/i })).toBeVisible();
    await expect(page.getByRole('link', { name: /Bulk ingest/i })).toBeVisible();
    await expect(page.getByRole('link', { name: /Workflow & MCP settings/i })).toBeVisible();

    for (const filterName of [
      'Pending review (Draft + Needs review)',
      'Needs review',
      'Draft',
      'Published',
      'Archived',
      'All records',
    ]) {
      await expect(page.getByRole('link', { name: filterName, exact: true })).toBeVisible();
    }

    // Table headers must surface QA Score and dc.rights prominently.
    const tableHeaders = await page.locator('table thead th').allInnerTexts();
    expect(tableHeaders.join(' ')).toContain('QA Score');
    expect(tableHeaders.join(' ')).toContain('dc.rights');

    await runWcagAudit(page, testInfo, 'Editorial Review Queue (/admin/content/evidence-review)');
  });

  test('4.2 Side-by-side draft review verifies scorecard, citation, rights override, and transitions', async ({
    page,
  }, testInfo) => {
    await loginAsEditor(page);

    // Create a clean synthetic draft first so we never modify real editorial records.
    await page.goto('/evidence/add', { waitUntil: 'domcontentloaded' });
    const title = `Playwright Review Lifecycle Draft (${Date.now()})`;
    await page.getByLabel(/^Title$/i).fill(title);
    await page.getByLabel(/Initial editorial state/i).selectOption('draft');
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
      page.getByRole('button', { name: /Ingest into Draft/i }).click(),
    ]);

    // Verify side-by-side panels: Source & Extracted Text + Dublin Core & 5-Point QA Scorecard.
    await expect(page.getByText(/Source & Extracted Text/i)).toBeVisible();
    await expect(page.getByText(/Dublin Core Metadata & 5-Point QA Scorecard/i)).toBeVisible();
    await expect(page.getByText(/Formatted citation:/i)).toBeVisible();
    await expect(page.getByText(/rights_gate/i)).toBeVisible();

    await runWcagAudit(page, testInfo, 'Side-by-Side Draft Review Form');

    // Step A: Record verified dc.rights and move draft -> needs_review.
    const reviewUrl = page.url();
    await page.getByLabel(/Verify or update dc\.rights licence/i).fill('CC-BY-4.0');
    await page.getByLabel(/Editorial review note/i).fill('Verified licence during Persona 4 Playwright check.');
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
      page.getByRole('button', { name: /Mark Needs Review/i }).click(),
    ]);
    await expect(page.getByText(/moved to "needs_review"/i)).toBeVisible();

    // Step B: Re-open the draft and confirm rights_gate now shows PASS, then archive to clean up.
    await page.goto(reviewUrl, { waitUntil: 'domcontentloaded' });
    await expect(page.locator('main')).toContainText('Explicit licence recorded: CC-BY-4.0');

    await Promise.all([
      page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
      page.getByRole('button', { name: /^Archive$/i }).click(),
    ]);
    await expect(page.getByText(/moved to "archived"/i)).toBeVisible();
  });

  test('4.3 Settings control panel toggles Emergency Manual Override kill-switch and restores state cleanly', async ({
    page,
  }, testInfo) => {
    await loginAsEditor(page);
    await page.goto('/admin/config/system/policy-evidence-interface-settings', {
      waitUntil: 'domcontentloaded',
    });

    // Verify all governance controls are present.
    const killSwitch = page.getByLabel(/Emergency Manual Override/i);
    await expect(killSwitch).toBeVisible();
    await expect(page.getByLabel(/Step 1 — Adding a source/i)).toBeVisible();
    await expect(page.getByLabel(/Step 2 — Processing & cataloguing/i)).toBeVisible();
    await expect(page.getByLabel(/Step 3 — Reviewing & publishing/i)).toBeVisible();
    await expect(
      page.getByLabel(/Extract metadata & text, then delete PDF/i),
    ).toBeVisible();
    await expect(
      page.getByLabel(/Require explicit dc\.rights licence before allowing MCP PDF/i),
    ).toBeVisible();

    await runWcagAudit(page, testInfo, 'PEI Settings Control Panel');

    const wasChecked = await killSwitch.isChecked();

    // Enable Emergency Manual Override and confirm warning banner appears on the review queue.
    if (!wasChecked) {
      await killSwitch.check();
      await Promise.all([
        page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
        page.getByRole('button', { name: /Save configuration/i }).click(),
      ]);
      await expect(page.getByText(/The configuration options have been saved/i)).toBeVisible();
    }

    await page.goto('/admin/content/evidence-review', { waitUntil: 'domcontentloaded' });
    await expect(page.getByText(/Emergency Manual Override is ACTIVE/i)).toBeVisible();

    // Restore original kill-switch state so we leave the site clean.
    await page.goto('/admin/config/system/policy-evidence-interface-settings', {
      waitUntil: 'domcontentloaded',
    });
    if (!wasChecked) {
      await page.getByLabel(/Emergency Manual Override/i).uncheck();
      await Promise.all([
        page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
        page.getByRole('button', { name: /Save configuration/i }).click(),
      ]);
      await expect(page.getByText(/The configuration options have been saved/i)).toBeVisible();
    }
  });
});
