import fs from 'node:fs/promises';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const artifactRoot = path.join(__dirname, '.cache', 'stage-006');
const baseUrl = 'https://m51-c53-erechnung.ddev.site';
const viewport = { width: 1280, height: 900 };
const overrideMarker = 'STAGE-006-THEME-OVERRIDE';
const cssClasses = [
  'lsShopStoredSepaMandate',
  'lsShopStoredSepaMandate__headline',
  'lsShopStoredSepaMandate__row',
  'lsShopStoredSepaMandate__label',
  'lsShopStoredSepaMandate__value',
  'lsShopStoredSepaMandate__hint',
];

const scenario = process.argv[2] ?? '';
const scenarios = {
  'with-mandate': { expectMandateUi: true, expectOverrideMarker: false },
  'without-mandate': { expectMandateUi: false, expectOverrideMarker: false },
  'override': { expectMandateUi: true, expectOverrideMarker: true },
  'override-removed': { expectMandateUi: true, expectOverrideMarker: false },
};

if (!(scenario in scenarios)) {
  throw new Error(`Unknown scenario: ${scenario}`);
}

const expectation = scenarios[scenario];
await fs.mkdir(artifactRoot, { recursive: true });

const browser = await chromium.launch({ headless: true });
const context = await browser.newContext({ baseURL: baseUrl, ignoreHTTPSErrors: true, viewport });
const page = await context.newPage();
const checks = [];

function check(description, passed, detail = '') {
  checks.push({ description, passed, detail });
}

try {
  await page.goto('/de/kategorie-1-1/product/S1-EINV-001_Produkt_1_19pp/', { waitUntil: 'domcontentloaded' });
  await page.locator('input[name^="quantity_"]').first().fill('1');
  await page.getByRole('button', { name: 'In den Warenkorb' }).click();
  await page.waitForLoadState('networkidle');

  await page.goto('/de/warenkorb/', { waitUntil: 'domcontentloaded' });
  await page.locator('#tl_login_57 input[name="username"]').fill('s3einv001');
  await page.locator('#tl_login_57 input[name="password"]').fill('s3einv001');
  await page.locator('#tl_login_57 button[type="submit"]').click();
  await page.waitForLoadState('networkidle');

  await page.goto('/de/warenkorb/', { waitUntil: 'networkidle' });
  await page.locator('input[name="firstname"]').fill('LS-Vorname');
  await page.locator('input[name="lastname"]').fill('LS-Nachname');
  await page.locator('input[name="street"]').fill('LS-Strasse 123');
  await page.locator('input[name="postal"]').fill('12345');
  await page.locator('input[name="city"]').fill('LS-Stadt');
  await page.locator('select[name="country"]').selectOption('de');
  await page.locator('input[name="email"]').fill('s3einv001@leadingsystems.de');
  await page.getByRole('button', { name: 'Bestätigen' }).click();
  await page.getByText('Bitte vervollständigen Sie zunächst Ihre Kundendaten.').first().waitFor({ state: 'detached', timeout: 30000 });
  await page.waitForLoadState('networkidle');

  const sepaOption = page.locator('#sepadirectpayment');

  if (!(await sepaOption.getAttribute('class') ?? '').includes(' selected') && !(await sepaOption.getAttribute('class') ?? '').startsWith('selected')) {
    await sepaOption.locator('a').first().click();
    await page.waitForLoadState('networkidle');
    await page.locator('#sepadirectpayment.selected').waitFor({ timeout: 30000 });
  }

  check('SEPA-Lastschrift ist ausgewählt', (await page.locator('#sepadirectpayment.selected').count()) === 1);

  const paymentSection = page.locator('#checkoutStepPayment');
  const sepaOptionHtml = await page.locator('#sepadirectpayment').innerHTML();
  const mandateUi = page.locator('#sepadirectpayment .lsShopStoredSepaMandate');
  const additionalDataIbanField = page.locator('#sepadirectpayment input[name="iban"]');

  if (expectation.expectMandateUi) {
    check('Custom UI `.lsShopStoredSepaMandate` vorhanden', (await mandateUi.count()) === 1);
    check('Zusatzdatenformular (Feld `iban`) unterdrückt', (await additionalDataIbanField.count()) === 0);

    for (const cssClass of cssClasses) {
      check(`Markup enthält CSS-Klasse \`${cssClass}\``, sepaOptionHtml.includes(`class="${cssClass}"`));
    }

    const mandateText = await mandateUi.innerText();
    check('Überschrift sichtbar', mandateText.includes('Hinterlegtes SEPA-Mandat'));
    check('Kontoinhaber sichtbar', mandateText.includes('Kontoinhaber: LS-Vorname LS-Nachname'));
    check('Maskierte IBAN sichtbar', mandateText.includes('IBAN: DE89 **** **** **** **** 3000'));
    check('Volle IBAN nicht sichtbar', !sepaOptionHtml.includes('DE89370400440532013000'));
    check('Mandatsreferenz sichtbar', mandateText.includes('Mandatsreferenz: MANDATE-2026-0001'));
    check(
      'Änderungshinweis sichtbar',
      mandateText.includes('Wenn Sie ein anderes Konto verwenden möchten, wählen Sie bitte eine andere Zahlungsmethode')
    );
  } else {
    check('Keine Custom UI `.lsShopStoredSepaMandate`', (await mandateUi.count()) === 0);
    check('Zusatzdatenformular (Feld `iban`) sichtbar', (await additionalDataIbanField.count()) === 1 && (await additionalDataIbanField.isVisible()));
  }

  const overrideMarkerCount = await page.locator(`[data-stage006-override="${overrideMarker}"]`).count();
  check(
    expectation.expectOverrideMarker ? 'Override-Markierung sichtbar' : 'Keine Override-Markierung',
    expectation.expectOverrideMarker ? overrideMarkerCount === 1 : overrideMarkerCount === 0
  );

  if (expectation.expectOverrideMarker) {
    check('Override-Markierungstext sichtbar', (await page.getByText(overrideMarker).count()) === 1);
  }

  await paymentSection.scrollIntoViewIfNeeded();
  await paymentSection.screenshot({ path: path.join(artifactRoot, `${scenario}.payment-section.png`) });
  await fs.writeFile(path.join(artifactRoot, `${scenario}.sepa-option.html`), sepaOptionHtml.trim() + '\n', 'utf8');
} finally {
  await browser.close();
}

const allPassed = checks.length > 0 && checks.every((entry) => entry.passed);
const report = { scenario, viewport: `${viewport.width}x${viewport.height}`, allPassed, checks };
await fs.writeFile(path.join(artifactRoot, `${scenario}.report.json`), JSON.stringify(report, null, 2) + '\n', 'utf8');

for (const entry of checks) {
  console.log(`${entry.passed ? 'PASS' : 'FAIL'} ${entry.description}${entry.detail ? ` (${entry.detail})` : ''}`);
}

console.log(`${scenario}: ${allPassed ? 'PASSED' : 'FAILED'}`);
process.exitCode = allPassed ? 0 : 1;
