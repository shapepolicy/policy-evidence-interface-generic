import { expect, test } from '@playwright/test';
import {
  assertNoHorizontalOverflow,
  runMainSearch,
  runWcagAudit,
} from '../helpers/site';

/**
 * Persona 1: Dr. Priya Subramanian — Academic Tech Policy Researcher
 *
 * Live tests (US-1.1, US-1.5) run against the current Drupal 11 site.
 * Proposed-feature acceptance tests (US-1.2, US-1.3, US-1.4) are encoded with
 * test.fixme() so they serve as executable specifications once built.
 */
test.describe('Persona 1: Dr. Priya Subramanian (Academic Tech Policy Researcher)', () => {
  const query = process.env.PEI_RESEARCHER_QUERY || 'Policy';

  test('US-1.1: Search published evidence and inspect record metadata & citation cues', async ({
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

    await expect(page.locator('h1').first()).toBeVisible();
    const mainText = (await page.locator('main').innerText()).trim();
    expect(mainText.length, 'Record page should show meaningful metadata/details').toBeGreaterThan(40);
    if (hitTitle) {
      expect(mainText.toLowerCase()).toContain(hitTitle.slice(0, 18).toLowerCase());
    }

    await runWcagAudit(page, testInfo, 'Researcher — Published Record');
  });

  test('US-1.5a: Copyright & draft safety — unpublished drafts and internal editorial pages are isolated', async ({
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

  test('US-1.5b: Readable modern layout at 200% zoom (640px viewport) with WCAG 2.2 AA baseline', async ({
    page,
  }, testInfo) => {
    await page.setViewportSize({ width: 640, height: 800 });
    await page.goto('/search/node', { waitUntil: 'domcontentloaded' });
    await assertNoHorizontalOverflow(page);
    await runWcagAudit(page, testInfo, 'Researcher — Search Page at 200% Zoom');
  });

  test.fixme(
    'US-1.2 (Proposed): Highlighting text on a record offers one-click automatic citation',
    async ({ page }) => {
      // Planned feature: selecting text inside <main> opens a floating "Cite selection"
      // action that outputs a formatted citation with title, date, source link & dc.rights.
      await runMainSearch(page, query);
      await page.locator('ol.search-results li a, .search-results a').first().click();
      await expect(page.getByRole('button', { name: /cite selection|auto-cite/i })).toBeVisible();
    },
  );

  test.fixme(
    'US-1.3 (Proposed): Record page suggests related documents by topic/keywords strictly within access level',
    async ({ page }) => {
      // Planned feature: "Related Policy Documents" block recommends published records
      // matching similar subjects/keywords and never surfaces unpublished/restricted items.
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
      // Planned feature: /research-board provides a tablet/touchscreen-friendly workspace
      // (target sizes >= 44px) to pin records and organise research notes/conversations.
      await page.setViewportSize({ width: 820, height: 1180 });
      await page.goto('/research-board', { waitUntil: 'domcontentloaded' });
      await expect(page.getByRole('heading', { name: /research board/i })).toBeVisible();
      await assertNoHorizontalOverflow(page);
    },
  );
});
