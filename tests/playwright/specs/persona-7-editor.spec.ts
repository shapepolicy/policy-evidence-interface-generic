import { expect, test } from '@playwright/test';
import {
  hasInternalAuth,
  loginAsInternalUser,
  runWcagAudit,
} from '../helpers/site';

/**
 * Internal Persona 3: Tessa Kowalski — Managing Editor & Platform Steward
 *
 * Built from Amogh's hands-on dev-site testing notes (30 Dec 2026):
 * - Live tests verify the unified Settings control panel (autonomy modes, PDF
 *   retention policy, explicit dc.rights toggle, Emergency Manual Override kill-switch
 *   & warning banner) and WCAG 2.2 AA baseline.
 * - Planned specs (test.fixme) encode Amogh's real editor findings: plain-English
 *   inline guide on Settings, per-row missing-field badges + sortable queue columns,
 *   and dedicated Bulk Data settings controls.
 */
test.describe('Internal Persona 3: Tessa Kowalski (Managing Editor)', () => {
  test.skip(
    !hasInternalAuth(),
    'Set PEI_USER and PEI_PASS to run authenticated Managing Editor tests.',
  );

  test('IUS-3.1: Settings control panel manages autonomy, PDF retention & Emergency Manual Override kill-switch', async ({
    page,
  }, testInfo) => {
    await loginAsInternalUser(page);
    await page.goto('/admin/config/system/policy-evidence-interface-settings', {
      waitUntil: 'domcontentloaded',
    });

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

    await runWcagAudit(page, testInfo, 'Managing Editor — Settings Control Panel');

    const wasChecked = await killSwitch.isChecked();
    if (!wasChecked) {
      await killSwitch.check();
      await Promise.all([
        page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
        page.getByRole('button', { name: /Save configuration/i }).click(),
      ]);
      await expect(page.getByText(/The configuration options have been saved/i)).toBeVisible();
    }

    // Confirm warning banner appears prominently in the editorial review queue.
    await page.goto('/admin/content/evidence-review', { waitUntil: 'domcontentloaded' });
    await expect(page.getByText(/Emergency Manual Override is ACTIVE/i)).toBeVisible();

    // Restore original kill-switch state cleanly.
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

  test.fixme(
    'IUS-3.2 (Proposed): Settings page includes a plain-English inline guide explaining technical terms',
    async ({ page }) => {
      await loginAsInternalUser(page);
      await page.goto('/admin/config/system/policy-evidence-interface-settings', {
        waitUntil: 'domcontentloaded',
      });
      await expect(page.getByRole('group', { name: /plain-english guide|how these settings work/i })).toBeVisible();
    },
  );

  test.fixme(
    'IUS-3.3 (Proposed): Review queue shows exact missing-field pills per row and sortable columns for bulk batches',
    async ({ page }) => {
      await loginAsInternalUser(page);
      await page.goto('/admin/content/evidence-review', { waitUntil: 'domcontentloaded' });
      await expect(page.getByRole('columnheader', { name: /Missing fields/i })).toBeVisible();
      await expect(page.getByRole('link', { name: /Sort by QA Score/i })).toBeVisible();
    },
  );

  test.fixme(
    'IUS-3.4 (Proposed): Settings page includes a dedicated Bulk Data & Harvest Controls section with direct link to /evidence/bulk',
    async ({ page }) => {
      await loginAsInternalUser(page);
      await page.goto('/admin/config/system/policy-evidence-interface-settings', {
        waitUntil: 'domcontentloaded',
      });
      await expect(page.getByText(/Bulk Data & Harvest Controls/i)).toBeVisible();
      await expect(page.getByRole('link', { name: /Open Bulk Ingest/i })).toBeVisible();
    },
  );
});
