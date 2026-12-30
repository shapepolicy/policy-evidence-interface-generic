import AxeBuilder from '@axe-core/playwright';
import { expect, type Page, type TestInfo } from '@playwright/test';

/**
 * Returns true if editor/internal credentials were provided via env vars.
 */
export function hasInternalAuth(): boolean {
  return Boolean(process.env.PEI_USER && process.env.PEI_PASS);
}

/**
 * Signs into Drupal via /user/login for internal persona tests.
 */
export async function loginAsInternalUser(page: Page): Promise<void> {
  const user = process.env.PEI_USER;
  const pass = process.env.PEI_PASS;
  if (!user || !pass) {
    throw new Error('Set PEI_USER and PEI_PASS to run internal persona tests.');
  }
  await page.goto('/user/login', { waitUntil: 'domcontentloaded' });
  await page.getByLabel(/username/i).fill(user);
  await page.getByLabel(/password/i).fill(pass);
  await Promise.all([
    page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
    page.getByRole('button', { name: /log in/i }).click(),
  ]);
  await expect(page).not.toHaveURL(/\/user\/login$/);
}

/**
 * Runs an axe-core WCAG 2.0 / 2.1 / 2.2 Level AA audit.
 * Fails on critical/serious violations and logs moderate/minor advisories.
 */
export async function runWcagAudit(
  page: Page,
  testInfo: TestInfo,
  label: string,
  options?: { excludeSelectors?: string[] },
): Promise<void> {
  let builder = new AxeBuilder({ page }).withTags([
    'wcag2a',
    'wcag2aa',
    'wcag21a',
    'wcag21aa',
    'wcag22aa',
  ]);
  for (const selector of options?.excludeSelectors ?? []) {
    builder = builder.exclude(selector);
  }
  const results = await builder.analyze();

  const severe = results.violations.filter(
    (v) => v.impact === 'critical' || v.impact === 'serious',
  );
  const advisory = results.violations.filter(
    (v) => v.impact !== 'critical' && v.impact !== 'serious',
  );

  if (advisory.length > 0) {
    testInfo.annotations.push({
      type: `a11y-advisory (${label})`,
      description: advisory
        .map((v) => `${v.impact}: ${v.id} (${v.nodes.length}) — ${v.help}`)
        .join(' | '),
    });
  }

  expect(
    severe,
    `Critical/serious WCAG 2.2 AA violations on ${label}:\n${severe
      .map((v) => `- [${v.impact}] ${v.id}: ${v.help} (${v.nodes.length} nodes)`)
      .join('\n')}`,
  ).toEqual([]);
}

/**
 * Asserts the current viewport has no unintended horizontal scroll overflow.
 */
export async function assertNoHorizontalOverflow(page: Page): Promise<void> {
  const { scrollWidth, innerWidth } = await page.evaluate(() => ({
    scrollWidth: document.documentElement.scrollWidth,
    innerWidth: window.innerWidth,
  }));
  expect(
    scrollWidth,
    `Horizontal overflow: scrollWidth=${scrollWidth} > innerWidth=${innerWidth}`,
  ).toBeLessThanOrEqual(innerWidth + 2);
}

/**
 * Runs a keyword search on Drupal's /search/node page using the main searchbox.
 */
export async function runMainSearch(page: Page, query: string): Promise<void> {
  await page.goto('/search/node', { waitUntil: 'domcontentloaded' });
  const main = page.locator('main');
  const searchbox = main.getByRole('searchbox');
  await expect(searchbox).toBeVisible();
  await searchbox.fill(query);
  await Promise.all([
    page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
    main.getByRole('button', { name: /^search$/i }).click(),
  ]);
}
