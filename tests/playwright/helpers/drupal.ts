import AxeBuilder from '@axe-core/playwright';
import { expect, type Page, type TestInfo } from '@playwright/test';

/**
 * Returns true if editor credentials or a one-time login URL were supplied.
 */
export function hasEditorAuth(): boolean {
  return Boolean(
    process.env.PEI_LOGIN_URL ||
      (process.env.PEI_USER && process.env.PEI_PASS),
  );
}

/**
 * Signs into Drupal using either PEI_LOGIN_URL (drush uli) or PEI_USER/PEI_PASS.
 */
export async function loginAsEditor(page: Page): Promise<void> {
  const loginUrl = process.env.PEI_LOGIN_URL;
  if (loginUrl) {
    await page.goto(loginUrl, { waitUntil: 'domcontentloaded' });
    // Drupal one-time login link presents a "Log in" button before redirecting.
    const uliButton = page.getByRole('button', { name: /log in/i });
    if (await uliButton.isVisible({ timeout: 3000 }).catch(() => false)) {
      await Promise.all([
        page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
        uliButton.click(),
      ]);
    }
    return;
  }

  const user = process.env.PEI_USER;
  const pass = process.env.PEI_PASS;
  if (!user || !pass) {
    throw new Error(
      'Set PEI_USER & PEI_PASS (or PEI_LOGIN_URL from drush uli) to run authenticated persona tests.',
    );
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
 * Fails on critical or serious violations; records moderate/minor findings in test annotations.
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
  const minor = results.violations.filter(
    (v) => v.impact !== 'critical' && v.impact !== 'serious',
  );

  if (minor.length > 0) {
    testInfo.annotations.push({
      type: `a11y-advisory (${label})`,
      description: minor
        .map((v) => `${v.impact}: ${v.id} (${v.nodes.length} node(s)) — ${v.help}`)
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
 * Verifies the page does not force horizontal scrolling (WCAG 1.4.10 Reflow).
 */
export async function assertNoHorizontalOverflow(page: Page): Promise<void> {
  const metrics = await page.evaluate(() => ({
    scrollWidth: document.documentElement.scrollWidth,
    innerWidth: window.innerWidth,
  }));
  expect(
    metrics.scrollWidth,
    `Horizontal overflow detected: scrollWidth=${metrics.scrollWidth} > innerWidth=${metrics.innerWidth}`,
  ).toBeLessThanOrEqual(metrics.innerWidth + 2);
}
