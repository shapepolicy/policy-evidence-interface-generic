import { expect, test } from '@playwright/test';
import {
  assertNoHorizontalOverflow,
  assertPublicRecordDetails,
  runWcagAudit,
} from '../helpers/site';

/**
 * Persona 2: Liam Gallagher — EL1 Senior Policy Officer (Australian Public Service)
 *
 * Live tests (US-2.1, US-2.5) verify rapid keyboard search, publisher/metadata
 * discovery, complete copyright-safe public record details, and governed MCP
 * OAuth / 401 boundaries.
 * Proposed-feature acceptance tests (US-2.2, US-2.3, US-2.4) capture PDF
 * translation, compliance-standard filtering, and bulk briefing-pack export.
 */
test.describe('Persona 2: Liam Gallagher (APS Senior Policy Analyst)', () => {
  const briefingTopic = process.env.PEI_ANALYST_QUERY || 'Cyber';
  const publisherQuery = process.env.PEI_ANALYST_PUBLISHER_QUERY || 'Monetary Authority of Singapore';

  test('US-2.1: Keyboard-only Tab traversal & rapid Enter-key briefing search', async ({
    page,
  }, testInfo) => {
    const serverErrors: string[] = [];
    page.on('response', (resp) => {
      if (resp.status() >= 500) {
        serverErrors.push(`${resp.status()} ${resp.url()}`);
      }
    });

    await page.goto('/', { waitUntil: 'domcontentloaded' });

    const focusedElements = new Set<string>();
    for (let i = 0; i < 6; i++) {
      await page.keyboard.press('Tab');
      const sig = await page.evaluate(() => {
        const el = document.activeElement as HTMLElement | null;
        return el ? `${el.tagName}:${(el.textContent || '').trim().slice(0, 25)}` : 'NONE';
      });
      focusedElements.add(sig);
    }
    expect(focusedElements.size, 'Keyboard focus appears trapped').toBeGreaterThan(2);

    await page.goto('/search/node', { waitUntil: 'domcontentloaded' });
    const startMs = Date.now();
    const searchbox = page.locator('main').getByRole('searchbox');
    await expect(searchbox).toBeVisible();
    await searchbox.focus();
    await page.keyboard.type(briefingTopic);
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
      page.keyboard.press('Enter'),
    ]);
    const elapsedMs = Date.now() - startMs;

    testInfo.annotations.push({
      type: 'performance',
      description: `APS analyst keyboard search ("${briefingTopic}") completed in ${elapsedMs}ms`,
    });
    expect(elapsedMs, 'Search exceeded 5-second QTB threshold').toBeLessThan(5000);
    expect(serverErrors, 'Unexpected 5xx errors during search').toEqual([]);
    await assertNoHorizontalOverflow(page);
    await runWcagAudit(page, testInfo, 'APS Policy Analyst — Search Results');
  });

  test('US-2.5a: Search by publisher and verify authoritative, copyright-safe record details', async ({
    page,
  }) => {
    await page.goto(`/search/node?keys=${encodeURIComponent(publisherQuery)}`, {
      waitUntil: 'domcontentloaded',
    });

    const firstLink = page.locator('ol.search-results li a, .search-results a').first();
    await expect(
      firstLink,
      `Expected publisher search "${publisherQuery}" to return a published record`,
    ).toBeVisible();

    await Promise.all([
      page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
      firstLink.click(),
    ]);

    await assertPublicRecordDetails(page, { requirePrimarySourceLink: true });
    await expect(page.locator('main')).toContainText(publisherQuery);
    await assertNoHorizontalOverflow(page);
  });

  test('US-2.5b: MCP OAuth discovery advertises scopes while unauthenticated /mcp returns 401', async ({
    request,
  }) => {
    const wellKnown = await request.get('/.well-known/oauth-protected-resource/mcp');
    expect(wellKnown.status()).toBe(200);
    const body = await wellKnown.json();
    expect(Array.isArray(body.authorization_servers)).toBe(true);
    expect(body.scopes_supported).toContain('policy_evidence:read');

    const unauthMcp = await request.post('/mcp', {
      data: {
        jsonrpc: '2.0',
        id: 1,
        method: 'tools/call',
        params: { name: 'tool_api__search_evidence', arguments: { query: 'cyber' } },
      },
    });
    expect(unauthMcp.status()).toBe(401);
  });

  test.fixme(
    'US-2.2 (Proposed): Non-English policy PDF/document offers on-demand translation (respecting dc.rights)',
    async ({ page }) => {
      await page.goto('/search/node?keys=Portuguese', { waitUntil: 'domcontentloaded' });
      await page.locator('ol.search-results li a, .search-results a').first().click();
      await expect(page.getByRole('button', { name: /translate/i })).toBeVisible();
    },
  );

  test.fixme(
    'US-2.3 (Proposed): Supplying compliance standards (ACSC ISM, PSPF, Privacy Act) tailors and ranks results',
    async ({ page }) => {
      await page.goto('/search/node', { waitUntil: 'domcontentloaded' });
      const standardsField = page.getByLabel(/compliance standards/i);
      await expect(standardsField).toBeVisible();
      await standardsField.fill('ACSC ISM, Privacy Act, ISO 27001');
      await page.locator('main').getByRole('button', { name: /^search$/i }).click();
      await expect(page.locator('ol.search-results, .search-results')).toBeVisible();
    },
  );

  test('US-2.4: APS analyst can filter /evidence and bulk-export a UTF-8 CSV briefing table', async ({
    page,
    request,
  }) => {
    await page.goto('/evidence?subject=Cybersecurity', { waitUntil: 'domcontentloaded' });
    const csvLink = page.getByRole('link', { name: /Export CSV/i });
    await expect(csvLink).toBeVisible();
    const href = await csvLink.getAttribute('href');
    expect(href).toBeTruthy();
    const resp = await request.get(href!);
    expect(resp.status()).toBe(200);
    const body = await resp.text();
    expect(body).toContain('NID,Title,Creators,Publisher');
    expect(body).toContain('Licence / Rights');
    expect(body).not.toContain('[Draft]');
  });
});
