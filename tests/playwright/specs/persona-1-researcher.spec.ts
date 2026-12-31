import { expect, test } from '@playwright/test';
import {
  assertNoHorizontalOverflow,
  assertPublicRecordDetails,
  runMainSearch,
  runWcagAudit,
} from '../helpers/site';

/**
 * Persona 1: Dr. Priya Subramanian — Academic Tech Policy Researcher
 *
 * Live tests (US-1.1, US-1.6) run against the current Drupal 11 site and fail
 * immediately if public record metadata goes missing, "By admin" reappears, or
 * search stops matching non-title metadata (descriptions, subjects, publishers).
 * Proposed-feature acceptance tests (US-1.2, US-1.3, US-1.4, US-1.5) are encoded
 * with test.fixme() so they serve as executable specifications once built.
 */
test.describe('Persona 1: Dr. Priya Subramanian (Academic Tech Policy Researcher)', () => {
  const query = process.env.PEI_RESEARCHER_QUERY || 'Policy';
  const metadataQuery = process.env.PEI_RESEARCHER_METADATA_QUERY || 'China Law Translation';

  test('US-1.1a: Search published evidence and inspect full citation metadata without "By admin"', async ({
    page,
  }, testInfo) => {
    await runMainSearch(page, query);

    const firstHit = page.locator('ol.search-results li a, .search-results a').first();
    await expect(
      firstHit,
      `Expected at least one published record matching "${query}"`,
    ).toBeVisible();

    const hitTitle = (await firstHit.textContent())?.trim() || '';
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
      firstHit.click(),
    ]);

    await assertPublicRecordDetails(page, { requirePrimarySourceLink: true });
    if (hitTitle) {
      const heading = (await page.locator('h1').first().innerText()).trim();
      expect(heading.toLowerCase()).toContain(hitTitle.slice(0, 18).toLowerCase());
    }

    await runWcagAudit(page, testInfo, 'Researcher — Published Record');
  });

  test('US-1.1b: Search matches publishers, subjects & descriptions (not just exact titles)', async ({
    page,
  }) => {
    await runMainSearch(page, metadataQuery);

    const firstHit = page.locator('ol.search-results li a, .search-results a').first();
    await expect(
      firstHit,
      `Expected metadata search for "${metadataQuery}" to return a published record`,
    ).toBeVisible();

    await Promise.all([
      page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
      firstHit.click(),
    ]);

    await assertPublicRecordDetails(page);
    await expect(page.locator('main')).toContainText(metadataQuery);
  });

  test('US-1.6a: Copyright & draft safety — unpublished drafts and internal editorial pages are isolated', async ({
    page,
  }) => {
    await page.goto('/search/node?keys=%5BDraft%5D', { waitUntil: 'domcontentloaded' });
    const searchBody = await page.locator('main').innerText();
    expect(searchBody).not.toContain('[Draft] Unpublished Internal Tech Policy Note');

    for (const privatePath of ['/evidence/add', '/admin/content/evidence-review']) {
      const resp = await page.goto(privatePath, { waitUntil: 'domcontentloaded' });
      expect([401, 403], `Expected ${privatePath} to block anonymous access`).toContain(
        resp?.status(),
      );
    }
  });

  test('US-1.6b: Readable modern layout at 200% zoom (640px viewport) with WCAG 2.2 AA baseline', async ({
    page,
  }, testInfo) => {
    await page.setViewportSize({ width: 640, height: 800 });
    await page.goto('/search/node', { waitUntil: 'domcontentloaded' });
    await assertNoHorizontalOverflow(page);
    await runWcagAudit(page, testInfo, 'Researcher — Search Page at 200% Zoom');

    // Also verify a published record page reflows cleanly at 200% zoom (640px).
    await runMainSearch(page, query);
    const firstHit = page.locator('ol.search-results li a, .search-results a').first();
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
      firstHit.click(),
    ]);
    await assertPublicRecordDetails(page);
    await assertNoHorizontalOverflow(page);
  });

  test.fixme(
    'US-1.2 (Proposed): Highlighting text on a record offers one-click automatic citation',
    async ({ page }) => {
      await runMainSearch(page, query);
      await page.locator('ol.search-results li a, .search-results a').first().click();
      await expect(page.getByRole('button', { name: /cite selection|auto-cite/i })).toBeVisible();
    },
  );

  test.fixme(
    'US-1.3 (Proposed): Record page suggests related documents by topic/keywords strictly within access level',
    async ({ page }) => {
      await runMainSearch(page, query);
      await page.locator('ol.search-results li a, .search-results a').first().click();
      const related = page.getByRole('region', { name: /related documents|similar topics/i });
      await expect(related).toBeVisible();
      await expect(related).not.toContainText('[Draft]');
    },
  );

  test.fixme(
    'US-1.4 (Proposed): Touch-friendly on-site research board organises saved records & conversations',
    async ({ page }) => {
      await page.setViewportSize({ width: 820, height: 1180 });
      await page.goto('/research-board', { waitUntil: 'domcontentloaded' });
      await expect(page.getByRole('heading', { name: /research board/i })).toBeVisible();
      await assertNoHorizontalOverflow(page);
    },
  );

  test('US-1.5: Researcher can bulk-export filtered records as CSV, BibTeX, or RIS into Zotero/NVivo', async ({
    page,
    request,
  }, testInfo) => {
    await page.goto('/evidence?subject=Cybersecurity', { waitUntil: 'domcontentloaded' });
    await expect(page.getByRole('link', { name: /Export CSV/i })).toBeVisible();
    await expect(page.getByRole('link', { name: /Export BibTeX/i })).toBeVisible();
    await expect(page.getByRole('link', { name: /Export RIS/i })).toBeVisible();
    await runWcagAudit(page, testInfo, 'Researcher — Filtered /evidence Catalogue');

    const bibHref = await page.getByRole('link', { name: /Export BibTeX/i }).getAttribute('href');
    expect(bibHref).toBeTruthy();
    const bibResp = await request.get(bibHref!);
    expect(bibResp.status()).toBe(200);
    const bibText = await bibResp.text();
    expect(bibText).toContain('@techreport{');
    expect(bibText).not.toContain('[Draft]');

    const risHref = await page.getByRole('link', { name: /Export RIS/i }).getAttribute('href');
    const risResp = await request.get(risHref!);
    expect(risResp.status()).toBe(200);
    const risText = await risResp.text();
    expect(risText).toContain('TY  - RPRT');
    expect(risText).toContain('ER  - ');
  });
});
