import fs from 'node:fs/promises';
import path from 'node:path';
import { execFile } from 'node:child_process';
import { promisify } from 'node:util';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright';

// Erzeugt eine frische Bestellung über den echten Frontend-Checkout
// (Impl 0006) für die Produktionspfad-Nachweise der Stage 008.
// Szenarien:
// - guest-online: Gast, Online-Zahlung (Standard der Gruppe 2, wie S3-EINV-002)
// - member-sepa: eingeloggtes Mitglied s3einv001, SEPA-Lastschrift mit Zusatzdatenformular

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const execFileAsync = promisify(execFile);
const ddevProjectRoot = path.resolve(__dirname, '../../../../');
const artifactRoot = path.join(__dirname, '.cache', 'stage-008');
const baseUrl = 'https://m51-c53-erechnung.ddev.site';
const productUrl = '/de/kategorie-1-1/product/S1-EINV-001_Produkt_1_19pp/';

const scenario = process.argv[2] ?? '';

if (!['guest-online', 'member-sepa'].includes(scenario)) {
  throw new Error(`Unknown scenario: ${scenario}`);
}

await fs.mkdir(artifactRoot, { recursive: true });

const browser = await chromium.launch({ headless: true });
const context = await browser.newContext({ baseURL: baseUrl, ignoreHTTPSErrors: true });
const page = await context.newPage();

try {
  await page.goto(productUrl, { waitUntil: 'domcontentloaded' });
  await page.locator('input[name^="quantity_"]').first().fill('1');
  await page.getByRole('button', { name: 'In den Warenkorb' }).click();
  await page.waitForLoadState('networkidle');

  await page.goto('/de/warenkorb/', { waitUntil: 'domcontentloaded' });

  if (scenario === 'member-sepa') {
    await page.locator('#tl_login_57 input[name="username"]').fill('s3einv001');
    await page.locator('#tl_login_57 input[name="password"]').fill('s3einv001');
    await page.locator('#tl_login_57 button[type="submit"]').click();
    await page.waitForLoadState('networkidle');
    await page.goto('/de/warenkorb/', { waitUntil: 'networkidle' });
  } else {
    const guestOrderButton = page.getByRole('button', { name: 'Als Gast bestellen' });
    if (await guestOrderButton.isVisible()) {
      await guestOrderButton.click();
      await page.waitForLoadState('networkidle');
    }
  }

  await page.locator('input[name="firstname"]').fill('LS-Vorname');
  await page.locator('input[name="lastname"]').fill('LS-Nachname');
  await page.locator('input[name="street"]').fill('LS-Strasse 123');
  await page.locator('input[name="postal"]').fill('12345');
  await page.locator('input[name="city"]').fill('LS-Stadt');
  await page.locator('select[name="country"]').selectOption('de');
  await page.locator('input[name="email"]').fill(
    scenario === 'member-sepa' ? 's3einv001@leadingsystems.de' : 'bitsch@leadingsystems.de'
  );
  await page.getByRole('button', { name: 'Bestätigen' }).click();
  await page.waitForLoadState('networkidle');

  if (scenario === 'member-sepa') {
    const sepaOption = page.locator('#sepadirectpayment');
    const sepaOptionClass = (await sepaOption.getAttribute('class')) ?? '';

    if (!/(^|\s)selected(\s|$)/.test(sepaOptionClass)) {
      await sepaOption.locator('a').first().click();
      await page.waitForLoadState('networkidle');
      await page.locator('#sepadirectpayment.selected').waitFor({ timeout: 30000 });
    }

    await page.locator('#sepadirectpayment input[name="kontoinhaber"]').fill('LS-Vorname LS-Nachname');
    await page.locator('#sepadirectpayment input[name="iban"]').fill('DE89370400440532013000');
    await page.locator('#sepadirectpayment [type="submit"]').first().click();
    await page.waitForLoadState('networkidle');
  }

  await page.getByRole('link', { name: 'Weiter zur Zusammenfassung Ihrer Bestellung' }).click();
  await page.waitForLoadState('networkidle');

  await page.locator('input[name="datenschutzAkzeptiert"][value="accepted"]').check();
  await page.locator('input[name="agbAkzeptiert"][value="agbaccepted"]').check();
  await page.getByRole('button', { name: 'Kaufen' }).click();
  await page.waitForLoadState('networkidle');

  const url = page.url();
  const title = await page.title();
  await page.screenshot({ path: path.join(artifactRoot, `${scenario}.final.png`), fullPage: true });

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
  await fs.writeFile(path.join(artifactRoot, `${scenario}-${order.orderNr}.order.json`), stdout, 'utf8');

  console.log(JSON.stringify({
    scenario,
    orderId: order.id,
    orderNr: order.orderNr,
    paymentMethodId: order.paymentMethod_id,
    paymentMeansCode: order.paymentMethod_einvoicingPaymentMeansCode,
    mandateReference: order.einvoicingMandateReference ?? null,
    debtorIban: order.einvoicingDebtorIban ?? null,
    customerNr: order.customerNr,
  }));
} finally {
  await browser.close();
}
