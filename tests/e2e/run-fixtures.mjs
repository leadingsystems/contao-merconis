import fs from 'node:fs/promises';
import path from 'node:path';
import { execFile } from 'node:child_process';
import { promisify } from 'node:util';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);
const execFileAsync = promisify(execFile);
const workspaceRoot = path.resolve(__dirname, '../../../../../../');
const ddevProjectRoot = path.resolve(__dirname, '../../../../');
const fixturesRoot = path.join(
  workspaceRoot,
  'project-control-contao-merconis/meta/reference/e-rechnung/fixtures'
);
const artifactRoot = path.join(__dirname, '.cache');
const baseUrl = 'https://m51-c53-erechnung.ddev.site';

const fixtures = [
  { id: 'S1-EINV-001' },
  { id: 'S1-EINV-002' },
  { id: 'S1-EINV-003' },
  { id: 'S2-EINV-006' },
  { id: 'S2-EINV-010' },
  { id: 'S3-EINV-001' },
  { id: 'S3-EINV-002' },
  { id: 'S4-EINV-001' },
  { id: 'S4-EINV-002' },
  { id: 'S4-EINV-003' },
  { id: 'S4-EINV-004' },
  { id: 'S4-EINV-005' },
  { id: 'S4-EINV-006' },
  { id: 'S6-EINV-001' },
  { id: 'S6-EINV-002' },
  { id: 'S6-EINV-003' },
  { id: 'S7-EINV-001' },
  { id: 'S7-EINV-002' },
  { id: 'S7-EINV-003' },
  { id: 'S7-EINV-004' },
  { id: 'S7-EINV-005' },
  { id: 'S8-EINV-001' },
];
const fixtureFilter = process.argv[2] ?? null;

async function main() {
  await fs.mkdir(artifactRoot, { recursive: true });

  const browser = await chromium.launch({ headless: true });

  try {
    const fixturesToRun = fixtureFilter === null
      ? fixtures
      : fixtures.filter((fixture) => fixture.id === fixtureFilter);

    if (fixturesToRun.length === 0) {
      throw new Error(`Unknown fixture filter: ${fixtureFilter}`);
    }

    for (const fixture of fixturesToRun) {
      await runFixture(browser, fixture);
    }
  } finally {
    await browser.close();
  }
}

async function runFixture(browser, fixture) {
  const fixtureRoot = path.join(fixturesRoot, fixture.id);
  const configuration = JSON.parse(
    await fs.readFile(path.join(fixtureRoot, 'konfiguration.json'), 'utf8')
  );

  const context = await browser.newContext({
    baseURL: baseUrl,
    ignoreHTTPSErrors: true,
  });
  const page = await context.newPage();

  try {
    await applyFixtureConfiguration(fixture.id);

    const expectedCartItems = configuration._frontend.cart;
    const expectedCustomerData = configuration._frontend.customerData;
    const productLinksByCode = await collectProductLinksOfAllFixtures();

    for (const cartItem of expectedCartItems) {
      const productUrl = productLinksByCode.get(cartItem.product) ?? await resolveProductUrlFromDatabase(cartItem.product);

      if (productUrl === null) {
        throw new Error(`No product URL could be resolved for ${cartItem.product} (${fixture.id}).`);
      }

      await page.goto(productUrl, { waitUntil: 'domcontentloaded' });
      await page.locator('input[name^="quantity_"]').first().fill(String(cartItem.quantity));
      await page.getByRole('button', { name: 'In den Warenkorb' }).click();
      await page.waitForLoadState('networkidle');
    }

    await page.goto('/de/warenkorb/', { waitUntil: 'domcontentloaded' });

    if (configuration._frontend.loginState === 'logged-in') {
      const member = Object.values(configuration.tl_member ?? {})[0] ?? null;

      if (member === null) {
        throw new Error(`${fixture.id} orders as a logged-in member but has no tl_member record.`);
      }

      await page.locator('#tl_login_57 input[name="username"]').fill(member.username);
      await page.locator('#tl_login_57 input[name="password"]').fill(member.password);
      await page.locator('#tl_login_57 button[type="submit"]').click();
      await page.waitForLoadState('networkidle');
      await page.goto('/de/warenkorb/', { waitUntil: 'networkidle' });
    } else {
      const guestOrderButton = page.getByRole('button', { name: 'Als Gast bestellen' });
      if (await guestOrderButton.isVisible()) {
        await guestOrderButton.click();
      }
    }

    await page.locator('input[name="firstname"]').fill(expectedCustomerData.firstname);
    await page.locator('input[name="lastname"]').fill(expectedCustomerData.lastname);
    await page.locator('input[name="street"]').fill(expectedCustomerData.street);
    await page.locator('input[name="postal"]').fill(expectedCustomerData.postal);
    await page.locator('input[name="city"]').fill(expectedCustomerData.city);
    await page.locator('select[name="country"]').selectOption(expectedCustomerData.country);
    await page.locator('input[name="email"]').fill(expectedCustomerData.email);
    await fillIfVisible(page, 'input[name="company"]', expectedCustomerData.company);
    await fillIfVisible(page, 'input[name="VATID"]', expectedCustomerData.VATID);
    await fillIfVisible(page, 'input[name="phone"]', expectedCustomerData.phone);

    if (expectedCustomerData.useDeviantShippingAddress) {
      const deviatingShippingCheckbox = page.locator('input[type="checkbox"][name="useDeviantShippingAddress"]');

      if (await deviatingShippingCheckbox.count() > 0) {
        await deviatingShippingCheckbox.check();
      }

      await fillIfVisible(page, 'input[name="firstname_alternative"]', expectedCustomerData.firstname_alternative);
      await fillIfVisible(page, 'input[name="lastname_alternative"]', expectedCustomerData.lastname_alternative);
      await fillIfVisible(page, 'input[name="company_alternative"]', expectedCustomerData.company_alternative);
      await fillIfVisible(page, 'input[name="street_alternative"]', expectedCustomerData.street_alternative);
      await fillIfVisible(page, 'input[name="postal_alternative"]', expectedCustomerData.postal_alternative);
      await fillIfVisible(page, 'input[name="city_alternative"]', expectedCustomerData.city_alternative);
      await selectIfVisible(page, 'select[name="country_alternative"]', expectedCustomerData.country_alternative);
    }

    await page.getByRole('button', { name: 'Bestätigen' }).click();
    await page.waitForLoadState('networkidle');

    await selectPaymentMethod(page, configuration._frontend.paymentMethod);

    await page.getByRole('link', { name: 'Weiter zur Zusammenfassung Ihrer Bestellung' }).click();
    await page.waitForLoadState('networkidle');

    await page.locator('input[name="datenschutzAkzeptiert"][value="accepted"]').check();
    await page.locator('input[name="agbAkzeptiert"][value="agbaccepted"]').check();
    await page.getByRole('button', { name: 'Kaufen' }).click();
    await page.waitForLoadState('networkidle');

    const title = await page.title();
    const url = page.url();
    const content = await page.content();
    const bodyText = await page.locator('body').innerText();

    await fs.writeFile(
      path.join(artifactRoot, `${fixture.id}.summary.json`),
      JSON.stringify(
        {
          fixture: fixture.id,
          title,
          url,
          bodyTextPreview: bodyText.slice(0, 2000),
        },
        null,
        2
      ) + '\n',
      'utf8'
    );
    await fs.writeFile(path.join(artifactRoot, `${fixture.id}.final.html`), content, 'utf8');
    await page.screenshot({
      path: path.join(artifactRoot, `${fixture.id}.final.png`),
      fullPage: true,
    });

    const orderIdentificationHash = new URL(url).searchParams.get('oih');

    if (orderIdentificationHash === null || orderIdentificationHash === '') {
      throw new Error(`Checkout for ${fixture.id} did not expose an order identification hash.`);
    }

    if (title.includes('An Error Occurred') || bodyText.includes('Something is broken')) {
      throw new Error(`Checkout for ${fixture.id} ended on an error page: ${title}`);
    }

    await applyOrderStatusBeforeExport(orderIdentificationHash, configuration._meta?.orderStatusBeforeExport ?? null);

    const exportedOrder = await exportOrder(orderIdentificationHash);
    await fs.writeFile(path.join(artifactRoot, `${fixture.id}.order.json`), exportedOrder, 'utf8');

    console.log(`${fixture.id}: ${title} -> ${url}`);
  } finally {
    await context.close();
  }
}

// Produkt-URLs aus den Snapshots aller Fixtures; neue Fixtures haben noch keinen eigenen Snapshot.
async function collectProductLinksOfAllFixtures() {
  const productLinksByCode = new Map();

  for (const entry of await fs.readdir(fixturesRoot, { withFileTypes: true })) {
    if (!entry.isDirectory()) {
      continue;
    }

    let orderSnapshot;

    try {
      orderSnapshot = JSON.parse(
        await fs.readFile(path.join(fixturesRoot, entry.name, 'order-snapshot.json'), 'utf8')
      );
    } catch (error) {
      if (error.code === 'ENOENT') {
        continue;
      }

      throw error;
    }

    for (const item of Object.values(orderSnapshot.items ?? {})) {
      const code = item?.extendedInfo?._code;
      const link = item?.extendedInfo?._linkToProduct;

      if (typeof code === 'string' && typeof link === 'string' && link !== '') {
        productLinksByCode.set(code, link);
      }
    }
  }

  return productLinksByCode;
}

// Produkt einer neuen Fixture ohne Snapshot: URL aus dem deutschen Alias und der ersten zugeordneten Seite.
async function resolveProductUrlFromDatabase(productCode) {
  if (!/^[A-Za-z0-9_-]+$/.test(productCode ?? '')) {
    throw new Error(`Invalid product code: ${productCode}`);
  }

  const { stdout: productOutput } = await execFileAsync(
    'ddev',
    ['mysql', '-N', '-e', `SELECT alias_de, pages FROM tl_ls_shop_product WHERE lsShopProductCode = '${productCode}' AND published = '1'`],
    { cwd: ddevProjectRoot }
  );
  const [productAlias = '', serializedPages = ''] = productOutput.trim().split('\t');
  const pageId = /s:\d+:"(\d+)"/.exec(serializedPages)?.[1] ?? null;

  if (!/^[A-Za-z0-9_-]+$/.test(productAlias) || pageId === null) {
    return null;
  }

  const { stdout: pageOutput } = await execFileAsync(
    'ddev',
    ['mysql', '-N', '-e', `SELECT alias FROM tl_page WHERE id = ${pageId}`],
    { cwd: ddevProjectRoot }
  );
  const pageAlias = pageOutput.trim();

  if (!/^[A-Za-z0-9_-]+$/.test(pageAlias)) {
    return null;
  }

  return `/de/${pageAlias}/product/${productAlias}/`;
}

// Die Standard-Zahlungsart der Gruppe greift nicht in jedem Fall (z. B. Mitglied mit
// hinterlegtem SEPA-Mandat); die Zahlungsart der Fixture wird deshalb ausdrücklich gewählt.
async function selectPaymentMethod(page, paymentMethodAlias) {
  if (!/^[a-z0-9-]+$/.test(paymentMethodAlias ?? '')) {
    throw new Error(`Invalid payment method alias: ${paymentMethodAlias}`);
  }

  const { stdout } = await execFileAsync(
    'ddev',
    ['mysql', '-N', '-e', `SELECT cssID FROM tl_ls_shop_payment_methods WHERE alias = '${paymentMethodAlias}'`],
    { cwd: ddevProjectRoot }
  );
  const paymentOptionId = stdout.trim();

  if (!/^[A-Za-z0-9_-]+$/.test(paymentOptionId)) {
    throw new Error(`No CSS ID found for payment method ${paymentMethodAlias}.`);
  }

  const paymentOption = page.locator(`#${paymentOptionId}`);

  if ((await paymentOption.count()) === 0) {
    throw new Error(`Payment option #${paymentOptionId} (${paymentMethodAlias}) is not offered.`);
  }

  if (!/(^|\s)selected(\s|$)/.test((await paymentOption.getAttribute('class')) ?? '')) {
    await paymentOption.locator('a').first().click();
    await page.waitForLoadState('networkidle');
    await page.locator(`#${paymentOptionId}.selected`).waitFor({ timeout: 30000 });
  }
}

// Bestellstatus, den die Fixture vor dem Export verlangt (z. B. "bezahlt", Spec 27, Abschnitt 6.12).
async function applyOrderStatusBeforeExport(orderIdentificationHash, orderStatus) {
  if (orderStatus === null) {
    return;
  }

  const assignments = Object.entries(orderStatus).map(([statusField, statusValue]) => {
    if (!/^status0[1-5]$/.test(statusField) || !/^[A-Za-z0-9_-]*$/.test(String(statusValue))) {
      throw new Error(`Invalid order status ${statusField}=${statusValue}.`);
    }

    return `${statusField} = '${statusValue}'`;
  });

  if (!/^[a-f0-9]+$/.test(orderIdentificationHash)) {
    throw new Error(`Unexpected order identification hash: ${orderIdentificationHash}`);
  }

  await execFileAsync(
    'ddev',
    [
      'mysql',
      '-e',
      `UPDATE tl_ls_shop_orders SET ${assignments.join(', ')} WHERE orderIdentificationHash = '${orderIdentificationHash}'`,
    ],
    { cwd: ddevProjectRoot }
  );
}

async function fillIfVisible(page, selector, value) {
  if (typeof value !== 'string' || value === '') {
    return;
  }

  const field = page.locator(selector);

  if (await field.count() > 0) {
    await field.fill(value);
  }
}

async function selectIfVisible(page, selector, value) {
  if (typeof value !== 'string' || value === '') {
    return;
  }

  const field = page.locator(selector);

  if (await field.count() > 0) {
    await field.selectOption(value);
  }
}

async function exportOrder(orderIdentificationHash) {
  const { stdout } = await execFileAsync(
    'ddev',
    [
      'exec',
      'bash',
      '-c',
      `cd /var/www/html/vendor/leadingsystems/contao-merconis && php tests/e2e/read-order.php '${orderIdentificationHash}'`,
    ],
    { cwd: ddevProjectRoot, maxBuffer: 32 * 1024 * 1024 }
  );

  return stdout;
}

async function applyFixtureConfiguration(fixtureId) {
  await execFileAsync(
    'ddev',
    [
      'exec',
      'bash',
      '-c',
      `cd /var/www/html/vendor/leadingsystems/contao-merconis && php tests/e2e/apply-fixture-config.php '${fixtureId}'`,
    ],
    { cwd: ddevProjectRoot }
  );
}

main().catch((error) => {
  console.error(error);
  process.exitCode = 1;
});
