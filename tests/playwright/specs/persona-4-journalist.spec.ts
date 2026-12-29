import { expect, test } from '@playwright/test';
import {
  assertNoHorizontalOverflow,
  runMainSearch,
  runWcagAudit,
} from '../helpers/site';

/**
 * Persona 4: Samira Al-Mansoor — Investigative Tech & Policy Journalist
 *
 * Tests US-4.1 through US-4.4:
 * - Fast, reliable primary-source lookup under newsroom filing deadlines.
 * - Clear primary-source attribution & readable record layout without console/5xx errors.
 * - Strict draft & internal editorial-note confidentiality (unpublished material never leaks).
 * - Copyright-compliant presentation (no unauthenticated access to internal review/files).
 */
test.describe('Persona 4: Samira Al-Mansoor (Investigative Tech & Policy Journalist)', () => {
  const storyQuery = process.env.PEI_JOURNALIST_QUERY || 'Data';

  test('US-4.1 & US-4.2: Rapid deadline fact-check finds published primary record cleanly', async ({
    page,
  }, testInfo) => {
    const errors: string[] = [];
    page.on('console', (msg) => {
      if (msg.type() === 'error') errors.push(`console: ${msg.text()}`);
    });
    page.on('response', (resp) => {
      if (resp.status() >= 500) errors.push(`http ${resp.status()}: ${resp.url()}`);
    });

    const startMs = Date.now();
    await runMainSearch(page, storyQuery);
    const searchMs = Date.now() - startMs;

    testInfo.annotations.push({
      type: 'performance',
      description: `Journalist fact-check search ("${storyQuery}") took ${searchMs}ms`,
    });
    expect(searchMs).toBeLessThan(5000);

    const firstHit = page.locator('ol.search-results li a, .search-results a').first();
    await expect(
      firstHit,
      `Expected at least one published policy record for "${storyQuery}"`,
    ).toBeVisible();

    await Promise.all([
      page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
      firstHit.click(),
    ]);

    // Verify clean attribution structure: visible heading + non-empty text + no overflow.
    const h1 = page.locator('h1').first();
    await expect(h1).toBeVisible();
    const headingText = (await h1.innerText()).trim();
    expect(headingText.length).toBeGreaterThan(5);

    const recordText = (await page.locator('main').innerText()).trim();
    expect(recordText.length).toBeGreaterThan(40);
    // Internal editorial/ingest-only markers must never leak on public pages.
    expect(recordText).not.toContain('Emergency Manual Override');
    expect(recordText).not.toContain('field_ingest_notes');

    await assertNoHorizontalOverflow(page);
    await runWcagAudit(page, testInfo, 'Journalist — Primary Source Record');
    expect(errors, 'Unexpected console or 5xx errors during fact-check').toEqual([]);
  });

  test('US-4.3 & US-4.4: Unpublished drafts & internal review queue stay strictly confidential', async ({
    page,
  }) => {
    // Direct access to the editorial review queue must be denied for public journalists.
    const queueResp = await page.goto('/admin/content/evidence-review', {
      waitUntil: 'domcontentloaded',
    });
    expect([401, 403]).toContain(queueResp?.status());

    // Direct access to an internal activity log must be denied.
    const logResp = await page.goto(
      '/admin/reports/policy-evidence-interface/activity-log',
      { waitUntil: 'domcontentloaded' },
    );
    expect([401, 403]).toContain(logResp?.status());

    // Public search must not expose unpublished internal test drafts.
    await page.goto('/search/node?keys=Unpublished+Internal', {
      waitUntil: 'domcontentloaded',
    });
    const text = await page.locator('main').innerText();
    expect(text).not.toContain('[Draft] Unpublished Internal Tech Policy Note');
  });
});
