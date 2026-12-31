import { expect, test } from '@playwright/test';
import {
  assertNoHorizontalOverflow,
  assertPublicRecordDetails,
  runMainSearch,
  runWcagAudit,
} from '../helpers/site';

/**
 * Persona 4: Samira Al-Mansoor — Investigative Tech & Policy Journalist
 *
 * Tests US-4.1 through US-4.5:
 * - Fast, reliable primary-source lookup under newsroom filing deadlines.
 * - Clear primary-source attribution (Publisher, Date, Primary Source link,
 *   Licence/Rights, Suggested Citation) with "By admin" removed.
 * - Proposed bulk CSV timeline export for investigative fact-checking.
 * - Strict draft & internal editorial-note confidentiality (unpublished material never leaks).
 */
test.describe('Persona 4: Samira Al-Mansoor (Investigative Tech & Policy Journalist)', () => {
  const storyQuery = process.env.PEI_JOURNALIST_QUERY || 'Data';

  test('US-4.1 & US-4.2: Rapid deadline fact-check verifies primary-source details & provenance', async ({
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

    const h1 = page.locator('h1').first();
    await expect(h1).toBeVisible();
    const headingText = (await h1.innerText()).trim();
    expect(headingText.length).toBeGreaterThan(5);

    // Fail loudly if provenance, publisher, date, source link, or rights go missing
    // or if "By admin" returns on the record page.
    await assertPublicRecordDetails(page, { requirePrimarySourceLink: true });

    await assertNoHorizontalOverflow(page);
    await runWcagAudit(page, testInfo, 'Journalist — Primary Source Record');
    expect(errors, 'Unexpected console or 5xx errors during fact-check').toEqual([]);
  });

  test('US-4.4 & US-4.5: Unpublished drafts & internal review queue stay strictly confidential', async ({
    page,
  }) => {
    const queueResp = await page.goto('/admin/content/evidence-review', {
      waitUntil: 'domcontentloaded',
    });
    expect([401, 403]).toContain(queueResp?.status());

    const logResp = await page.goto(
      '/admin/reports/policy-evidence-interface/activity-log',
      { waitUntil: 'domcontentloaded' },
    );
    expect([401, 403]).toContain(logResp?.status());

    await page.goto('/search/node?keys=Unpublished+Internal', {
      waitUntil: 'domcontentloaded',
    });
    const text = await page.locator('main').innerText();
    expect(text).not.toContain('[Draft] Unpublished Internal Tech Policy Note');
  });

  test('US-4.3: Journalist can bulk-export filtered primary records as CSV for a fact-check timeline', async ({
    page,
    request,
  }) => {
    await page.goto(`/evidence?q=${encodeURIComponent(storyQuery)}`, { waitUntil: 'domcontentloaded' });
    const csvLink = page.getByRole('link', { name: /Export CSV/i });
    await expect(csvLink).toBeVisible();
    const href = await csvLink.getAttribute('href');
    const resp = await request.get(href!);
    expect(resp.status()).toBe(200);
    const csv = await resp.text();
    expect(csv).toContain('Primary Source URL');
    expect(csv).toContain('Suggested Citation');
    expect(csv).not.toContain('[Draft]');
  });
});
