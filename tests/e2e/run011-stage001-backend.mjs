import fs from 'node:fs/promises';
import path from 'node:path';
import { chromium } from 'playwright';

// Speichert Lieferantennummer (BT-29) und Vorlage für den Verwendungszweck (BT-83)
// mit Sonderzeichen über das Backend, damit die Speicherform von Contao entsteht,
// und protokolliert die Zeilen aus `localconfig.php`.

const baseUrl = 'https://m51-c53-erechnung.ddev.site';
const viewport = { width: 1440, height: 1000 };
const evidenceDir = process.argv[2];
const sellerIdentifier = process.argv[3];
const remittanceTemplate = process.argv[4];
const localconfigPath = path.resolve('../../../../../system/config/localconfig.php');

if (!evidenceDir || sellerIdentifier === undefined || remittanceTemplate === undefined) {
  throw new Error('Usage: node run011-stage001-backend.mjs <evidence-dir> <seller-identifier> <remittance-template>');
}

await fs.mkdir(evidenceDir, { recursive: true });

const browser = await chromium.launch({ headless: true });
const context = await browser.newContext({ baseURL: baseUrl, ignoreHTTPSErrors: true, viewport });
const page = await context.newPage();
const checks = [];

function check(description, passed, detail = '') {
  checks.push({ description, passed, detail });
}

async function storedConfigLine(configKey) {
  const localconfig = await fs.readFile(localconfigPath, 'utf8');
  const line = localconfig.split('\n').find((configLine) => configLine.includes(`['${configKey}']`));
  return line ?? '(nicht gesetzt)';
}

// Contao schreibt `localconfig.php` erst im Destruktor von `Config`, nach der 303-Antwort.
async function waitForChangedConfig(configKey, previousLine) {
  for (let attempt = 0; attempt < 50; attempt++) {
    const line = await storedConfigLine(configKey);
    if (line !== previousLine) {
      return line;
    }
    await page.waitForTimeout(200);
  }
  return storedConfigLine(configKey);
}

try {
  await page.goto('/contao/login', { waitUntil: 'domcontentloaded' });
  await page.locator('input[name=username]').fill('admin');
  await page.locator('input[name=password]').fill('admin123');
  await page.locator('button[type=submit]').click();
  await page.waitForLoadState('networkidle');

  const identifierBefore = await storedConfigLine('ls_shop_einvoicingSellerIdentifier');
  const templateBefore = await storedConfigLine('ls_shop_einvoicingRemittanceTemplate');

  await page.goto('/contao?do=ls_shop_settings', { waitUntil: 'networkidle' });
  await page.locator('#ctrl_ls_shop_einvoicingSellerIdentifier').fill(sellerIdentifier);
  await page.locator('#ctrl_ls_shop_einvoicingRemittanceTemplate').fill(remittanceTemplate);
  await Promise.all([page.waitForNavigation({ waitUntil: 'networkidle' }), page.locator('#save').click()]);
  const errorTexts = await page.locator('p.tl_error').allInnerTexts();
  check('Speichern ohne Fehlermeldung', errorTexts.length === 0, JSON.stringify(errorTexts));

  const identifierAfter = await waitForChangedConfig('ls_shop_einvoicingSellerIdentifier', identifierBefore);
  const templateAfter = await waitForChangedConfig('ls_shop_einvoicingRemittanceTemplate', templateBefore);
  check('Lieferantennummer gespeichert', identifierAfter !== identifierBefore, `vorher: ${identifierBefore}\n    nachher: ${identifierAfter}`);
  check('Vorlage gespeichert', templateAfter !== templateBefore, `vorher: ${templateBefore}\n    nachher: ${templateAfter}`);

  await page.reload({ waitUntil: 'networkidle' });
  const displayedIdentifier = await page.locator('#ctrl_ls_shop_einvoicingSellerIdentifier').inputValue();
  const displayedTemplate = await page.locator('#ctrl_ls_shop_einvoicingRemittanceTemplate').inputValue();
  check('Backend zeigt die eingegebene Lieferantennummer', displayedIdentifier === sellerIdentifier, displayedIdentifier);
  check('Backend zeigt die eingegebene Vorlage', displayedTemplate === remittanceTemplate, displayedTemplate);

  const einvoicingFieldset = page.locator('#pal_lsShopEinvoicing_legend');
  await einvoicingFieldset.scrollIntoViewIfNeeded();
  await einvoicingFieldset.screenshot({ path: path.join(evidenceDir, 'backend-einvoicing-palette.png') });
} finally {
  await browser.close();
}

const protocolLines = checks.map(
  (singleCheck) => `${singleCheck.passed ? 'BESTANDEN' : 'NICHT BESTANDEN'} | ${singleCheck.description}${singleCheck.detail ? `\n    ${singleCheck.detail}` : ''}`
);
const protocol = `Viewport ${viewport.width}x${viewport.height}, Backend-Benutzer admin\nEingabe Lieferantennummer: ${sellerIdentifier}\nEingabe Vorlage: ${remittanceTemplate}\n\n${protocolLines.join('\n')}\n`;
await fs.writeFile(path.join(evidenceDir, 'playwright-backend.txt'), protocol);
console.log(protocol);

if (checks.some((singleCheck) => !singleCheck.passed)) {
  process.exitCode = 1;
}
