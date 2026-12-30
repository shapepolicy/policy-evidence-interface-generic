import { expect, test } from '@playwright/test';
import {
  assertNoHorizontalOverflow,
  assertPublicRecordDetails,
  runMainSearch,
  runWcagAudit,
} from '../helpers/site';

/**
 * Persona 3: Chloe Tan — Honours Public Policy & Law Student
 *
 * Live tests (US-3.3, US-3.4) verify approachable homepage, subject-based search
 * discovery, zero-results recovery, 390px mobile reflow on search and record
 * pages, and read-only boundaries.
 * Proposed-feature acceptance tests (US-3.1, US-3.2) specify the Strict vs.
 * Permissive search toggle (access-scoped) and curated external videos/articles.
 */
test.describe('Persona 3: Chloe Tan (Honours Public Policy & Law Student)', () => {
  const subjectQuery = process.env.PEI_STUDENT_SUBJECT_QUERY || 'Online Harms';

  test('US-3.3a: Homepage loads cleanly without JS errors and provides clear landmarks', async ({
    page,
  }, testInfo) => {
    const consoleErrors: string[] = [];
    page.on('console', (msg) => {
      if (msg.type() === 'error') {
        consoleErrors.push(msg.text());
      }
    });

    const resp = await page.goto('/', { waitUntil: 'domcontentloaded' });
    expect(resp?.status()).toBe(200);
    await expect(page.locator('main')).toBeVisible();
    await expect(page.locator('header, [role="banner"]').first()).toBeVisible();
    expect(consoleErrors, 'Console errors on homepage').toEqual([]);

    await runWcagAudit(page, testInfo, 'Student — Homepage', {
      excludeSelectors: ['.feed-icons'],
    });
  });

  test('US-3.3b: Unknown/non-exact keyword gives clear zero-results feedback and search help', async ({
    page,
  }, testInfo) => {
    await runMainSearch(page, 'unmatchedstudentthesisphrase999');

    await expect(page.getByText(/no results/i)).toBeVisible();

    const helpLink = page.locator('main').getByRole('link', { name: /about searching/i });
    await expect(helpLink).toBeVisible();
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
      helpLink.click(),
    ]);
    await expect(page.locator('h1').first()).toBeVisible();
    await runWcagAudit(page, testInfo, 'Student — Search Help Page');
  });

  test('US-3.3c: Search by topic/subject (not exact title) and view subjects & licence status', async ({
    page,
  }) => {
    await runMainSearch(page, subjectQuery);
    const firstHit = page.locator('ol.search-results li a, .search-results a').first();
    await expect(
      firstHit,
      `Expected subject search "${subjectQuery}" to return a matching published record`,
    ).toBeVisible();

    await Promise.all([
      page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
      firstHit.click(),
    ]);

    await assertPublicRecordDetails(page);
    await expect(page.locator('.pei-record')).toContainText('Subjects');
    await expect(page.locator('.pei-record')).toContainText(subjectQuery);
  });

  test('US-3.4a: Mobile viewport (390px) reflows cleanly across home, search & record pages', async ({
    page,
  }) => {
    await page.setViewportSize({ width: 390, height: 844 });

    await page.goto('/', { waitUntil: 'domcontentloaded' });
    await assertNoHorizontalOverflow(page);

    await runMainSearch(page, subjectQuery);
    await assertNoHorizontalOverflow(page);
    await expect(page.locator('main').getByRole('searchbox')).toBeVisible();

    const firstHit = page.locator('ol.search-results li a, .search-results a').first();
    await expect(firstHit).toBeVisible();
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
      firstHit.click(),
    ]);
    await assertPublicRecordDetails(page);
    await assertNoHorizontalOverflow(page);
  });

  test('US-3.4b: Student cannot access site administration or bulk ingest controls', async ({
    page,
  }) => {
    for (const adminPath of [
      '/evidence/bulk',
      '/admin/config/system/policy-evidence-interface-settings',
    ]) {
      const resp = await page.goto(adminPath, { waitUntil: 'domcontentloaded' });
      expect([401, 403], `Expected ${adminPath} to be blocked for students`).toContain(
        resp?.status(),
      );
    }
  });

  test.fixme(
    'US-3.1 (Proposed): Strict vs. Permissive search toggle broadens matches within student access level',
    async ({ page }) => {
      await page.goto('/search/node', { waitUntil: 'domcontentloaded' });
      await page.getByRole('radio', { name: /permissive/i }).check();
      await page.locator('main').getByRole('searchbox').fill('Policy NonExistentTagXYZ');
      await page.locator('main').getByRole('button', { name: /^search$/i }).click();
      await expect(page.locator('ol.search-results li, .search-results li').first()).toBeVisible();
      await expect(page.locator('main')).not.toContainText('[Draft]');
    },
  );

  test.fixme(
    'US-3.2 (Proposed): Curated external learning sources (videos & web/Google articles) appear alongside results',
    async ({ page }) => {
      await runMainSearch(page, 'Policy');
      const externalPanel = page.getByRole('region', { name: /external sources|further learning/i });
      await expect(externalPanel).toBeVisible();
      await expect(externalPanel.locator('a[href^="https://"]').first()).toBeVisible();
    },
  );
});
