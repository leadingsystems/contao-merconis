import fs from 'node:fs/promises';
import path from 'node:path';
import { execFile } from 'node:child_process';
import { promisify } from 'node:util';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright';

// Erzeugt eine frische Gastbestellung über den echten Frontend-Checkout
// (Impl 0006) mit der Zahlungsart "vorauskasse" (Payment Means Code 58)
// für die Verifikation von Migration 003 in Run 010, Stage 010.

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const execFileAsync = promisify(execFile);
const ddevProjectRoot = path.resolve(__dirname, '../../../../');
const artifactRoot = path.join(__dirname, '.cache', 'run010-stage010');
const baseUrl = 'https://m51-c53-erechnung.ddev.site';
const productUrl = '/de/kategorie-1-1/product/S1-EINV-001_Produkt_1_19pp/';
const label = process.argv[2] ?? 'order';

await fs.mkdir(artifactRoot, { recursive: true });

const browser = await chromium.launch({ headless: true });
const context = await browser.newContext({ baseURL: baseUrl, ignoreHTTPSErrors: true });
const page = await context.newPage();

try {
  await page.goto(productUrl, { waitUntil: 'domcontentloaded' });
  await page.locator('input[name^="quantity_"]').first().fill('2');
  await page.getByRole('button', { name: 'In den Warenkorb' }).click();
  await page.waitForLoadState('networkidle');

  await page.goto('/de/warenkorb/', { waitUntil: 'domcontentloaded' });

  const guestOrderButton = page.getByRole('button', { name: 'Als Gast bestellen' });
  if (await guestOrderButton.isVisible()) {
    await guestOrderButton.click();
    await page.waitForLoadState('networkidle');
  }

  await page.locator('input[name="firstname"]').fill('LS-Vorname');
  await page.locator('input[name="lastname"]').fill('LS-Nachname');
  await page.locator('input[name="street"]').fill('LS-Strasse 123');
  await page.locator('input[name="postal"]').fill('12345');
  await page.locator('input[name="city"]').fill('LS-Stadt');
  await page.locator('select[name="country"]').selectOption('de');
  await page.locator('input[name="email"]').fill('bitsch@leadingsystems.de');
  await page.getByRole('button', { name: 'Bestätigen' }).click();
  await page.waitForLoadState('networkidle');

  const { stdout: cssIdOutput } = await execFileAsync(
    'ddev',
    ['mysql', '-N', '-e', "SELECT cssID FROM tl_ls_shop_payment_methods WHERE alias = 'vorauskasse'"],
    { cwd: ddevProjectRoot }
  );
  const paymentOptionId = cssIdOutput.trim();

  if (!/^[A-Za-z0-9_-]+$/.test(paymentOptionId)) {
    throw new Error('No CSS ID found for payment method vorauskasse.');
  }

  const paymentOption = page.locator(`#${paymentOptionId}`);

  if (!/(^|\s)selected(\s|$)/.test((await paymentOption.getAttribute('class')) ?? '')) {
    await paymentOption.locator('a').first().click();
    await page.waitForLoadState('networkidle');
    await page.locator(`#${paymentOptionId}.selected`).waitFor({ timeout: 30000 });
  }

  await page.getByRole('link', { name: 'Weiter zur Zusammenfassung Ihrer Bestellung' }).click();
  await page.waitForLoadState('networkidle');

  await page.locator('input[name="datenschutzAkzeptiert"][value="accepted"]').check();
  await page.locator('input[name="agbAkzeptiert"][value="agbaccepted"]').check();
  await page.getByRole('button', { name: 'Kaufen' }).click();
  await page.waitForLoadState('networkidle');

  const url = page.url();
  const title = await page.title();
  await page.screenshot({ path: path.join(artifactRoot, `${label}.final.png`), fullPage: true });

  const orderIdentificationHash = new URL(url).searchParams.get('oih');

  if (orderIdentificationHash === null || orderIdentificationHash === '') {
    throw new Error(`Checkout did not expose an order identification hash (${title} -> ${url}).`);
  }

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
  const order = JSON.parse(stdout);
  await fs.writeFile(path.join(artifactRoot, `${label}-${order.orderNr}.order.json`), stdout, 'utf8');

  console.log(JSON.stringify({
    label,
    orderId: order.id,
    orderNr: order.orderNr,
    paymentMethodId: order.paymentMethod_id,
    paymentMeansCode: order.paymentMethod_einvoicingPaymentMeansCode,
    customerNr: order.customerNr,
    total: order.total,
    invoicedAmount: order.invoicedAmount,
  }));
} finally {
  await browser.close();
}
