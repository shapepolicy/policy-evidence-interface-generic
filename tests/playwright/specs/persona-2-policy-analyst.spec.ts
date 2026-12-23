import { expect, test } from '@playwright/test';
import { assertNoHorizontalOverflow, runWcagAudit } from '../helpers/drupal';

/**
 * Persona 2: Marcus Chen — Senior Government Policy Analyst
 *
 * Job-to-be-Done:
 * Rapidly find trustworthy, published policy evidence under ministerial
 * briefing deadlines using keyboard-efficient navigation, scannable summaries,
 * and verifiable MCP discovery boundaries.
 */
test.describe('Persona 2: Marcus Chen (Senior Government Policy Analyst)', () => {
  const briefingKeyword = process.env.PEI_ANALYST_QUERY || 'Cyber';

  test('2.1 Keyboard-only navigation & skip-to-main-content support', async ({
    page,
  }) => {
    await page.goto('/', { waitUntil: 'domcontentloaded' });

    // First Tab should land on a focusable element (typically Drupal's "Skip to main content").
    await page.keyboard.press('Tab');
    const firstFocused = await page.evaluate(() => {
      const el = document.activeElement as HTMLElement | null;
      return el ? { tag: el.tagName, text: (el.innerText || el.textContent || '').trim() } : null;
    });
    expect(firstFocused).not.toBeNull();
    expect(['A', 'BUTTON', 'INPUT']).toContain(firstFocused?.tag);

    // Tab 5 more times to confirm focus moves without getting trapped.
    const visited = new Set<string>();
    for (let i = 0; i < 6; i++) {
      await page.keyboard.press('Tab');
      const sig = await page.evaluate(() => {
        const el = document.activeElement as HTMLElement | null;
        return el ? `${el.tagName}:${(el.textContent || '').trim().slice(0, 30)}` : 'NONE';
      });
      visited.add(sig);
    }
    expect(visited.size, 'Keyboard focus appears trapped on a single element').toBeGreaterThan(2);
  });

  test('2.2 Rapid briefing search via keyboard Enter completes cleanly and quickly', async ({
    page,
  }, testInfo) => {
    const serverErrors: string[] = [];
    page.on('response', (resp) => {
      if (resp.status() >= 500) {
        serverErrors.push(`${resp.status()} ${resp.url()}`);
      }
    });

    await page.goto('/search/node', { waitUntil: 'domcontentloaded' });

    const startMs = Date.now();
    // Scope to <main> using semantic role 'searchbox' so keyboard focus targets the visible /search/node input.
    const input = page.locator('main').getByRole('searchbox');
    await expect(input).toBeVisible();
    await input.focus();
    await page.keyboard.type(briefingKeyword);
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
      page.keyboard.press('Enter'),
    ]);
    const elapsedMs = Date.now() - startMs;

    testInfo.annotations.push({
      type: 'performance',
      description: `Keyword search ("${briefingKeyword}") completed in ${elapsedMs}ms`,
    });
    expect(elapsedMs, 'Search took longer than 5 seconds').toBeLessThan(5000);
    expect(serverErrors, 'Unexpected 5xx responses during search').toEqual([]);

    await runWcagAudit(page, testInfo, 'Search Results (Policy Analyst)');
    await assertNoHorizontalOverflow(page);

    // If matching results exist, open the first one and verify scannable heading + metadata.
    const firstResult = page.locator('ol.search-results li a, .search-results a').first();
    if (await firstResult.isVisible().catch(() => false)) {
      await Promise.all([
        page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
        firstResult.click(),
      ]);
      await expect(page.locator('h1').first()).toBeVisible();
      await assertNoHorizontalOverflow(page);
    }
  });

  test('2.3 MCP OAuth discovery works cleanly while unauthenticated /mcp calls are blocked', async ({
    request,
  }) => {
    // Public RFC 9728 protected-resource metadata endpoint must advertise OAuth servers & scopes.
    const metaResp = await request.get('/.well-known/oauth-protected-resource/mcp');
    expect(metaResp.status()).toBe(200);
    const meta = await metaResp.json();
    expect(Array.isArray(meta.authorization_servers)).toBe(true);
    expect(Array.isArray(meta.scopes_supported)).toBe(true);
    expect(meta.scopes_supported).toContain('policy_evidence:read');

    // Direct JSON-RPC call to /mcp without Bearer token must return 401.
    const mcpResp = await request.post('/mcp', {
      data: {
        jsonrpc: '2.0',
        id: 1,
        method: 'tools/call',
        params: { name: 'tool_api__search_evidence', arguments: { query: 'policy' } },
      },
    });
    expect(mcpResp.status()).toBe(401);
  });
});
