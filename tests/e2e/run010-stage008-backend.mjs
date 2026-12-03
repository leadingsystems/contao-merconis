import fs from 'node:fs/promises';
import path from 'node:path';
import { chromium } from 'playwright';

// Rückmeldung im Backend (Run 010, Stage 008; spec/product/27-e-invoicing.md, Abschnitt 3.9):
// Schaltfläche nach fehlgeschlagenem Versand, Fehlermeldung nach manuellem Versand über
// URL-Parameter und nach dem Speichern einer Bestellung mit zurückgehaltener Rechnungsnachricht.
// Aufruf: node run010-stage008-backend.mjs <evidence-dir> <buttonOrderId> <urlOrderId> <saveOrderId>

const baseUrl = 'https://m51-c53-erechnung.ddev.site';
const viewport = { width: 1440, height: 1000 };
const [evidenceDir, buttonOrderId, urlOrderId, saveOrderId] = process.argv.slice(2);

if (!evidenceDir || !buttonOrderId || !urlOrderId || !saveOrderId) {
  throw new Error('Usage: node run010-stage008-backend.mjs <evidence-dir> <buttonOrderId> <urlOrderId> <saveOrderId>');
}

await fs.mkdir(evidenceDir, { recursive: true });

const browser = await chromium.launch({ headless: true });
const context = await browser.newContext({ baseURL: baseUrl, ignoreHTTPSErrors: true, viewport });
const page = await context.newPage();
const checks = [];

function check(description, passed, detail = '') {
  checks.push({ description, passed, detail });
}

function invoiceButtonLink(orderId) {
  return page.locator(`a[onclick*="sendOrderMessage(this.getParent('.messageIconContainer'), 4, ${orderId})"]`);
}

function invoiceButtonContainer(orderId) {
  return page.locator('.messageIconContainer', { has: page.locator(`a[onclick*=", 4, ${orderId})"]`) });
}

async function errorMessages() {
  return page.locator('.tl_error').allInnerTexts();
}

try {
  await page.goto('/contao/login', { waitUntil: 'domcontentloaded' });
  await page.locator('input[name=username]').fill('admin');
  await page.locator('input[name=password]').fill('admin123');
  await Promise.all([page.waitForNavigation({ waitUntil: 'networkidle' }), page.locator('button[type=submit]').click()]);

  // 1. Schaltfläche in der Bestellübersicht (Ajax-Versand)
  await page.goto('/contao?do=ls_shop_orders', { waitUntil: 'networkidle' });
  const buttonContainer = invoiceButtonContainer(buttonOrderId);
  await buttonContainer.scrollIntoViewIfNeeded();
  await buttonContainer.screenshot({ path: path.join(evidenceDir, 'p2-schaltflaeche-vorher.png') });
  await Promise.all([
    page.waitForResponse((response) => response.request().method() === 'POST' && response.request().postData()?.includes('action=sendOrderMessage')),
    invoiceButtonLink(buttonOrderId).click(),
  ]);
  await buttonContainer.locator('.messageIcon.sendingFailed').waitFor({ timeout: 30000 });
  const failureDescriptions = await buttonContainer.locator('ul.messageSendingFailures li').allInnerTexts();
  check('Schaltfläche zeigt Fehlerzustand (Klasse sendingFailed)', (await buttonContainer.locator('.messageIcon.sendingFailed').count()) === 1);
  check(
    'Fehlerbeschreibung unter der Schaltfläche im Format [<CODE>] <Beschreibung> (de)',
    failureDescriptions.length === 1 && failureDescriptions[0].startsWith('[EINVOICING_MISSING_BT_84] Für den Zahlungsart-Code 58'),
    JSON.stringify(failureDescriptions)
  );
  check('Schaltfläche bleibt aktiv (Link vorhanden)', (await invoiceButtonLink(buttonOrderId).count()) === 1);
  await buttonContainer.screenshot({ path: path.join(evidenceDir, 'p2-schaltflaeche-fehlerzustand.png') });
  await page.screenshot({ path: path.join(evidenceDir, 'p2-bestelluebersicht-fehlerzustand.png') });

  await page.reload({ waitUntil: 'networkidle' });
  check(
    'Nach dem Neuladen kein Fehlerzustand mehr, Schaltfläche weiter aktiv',
    (await invoiceButtonContainer(buttonOrderId).locator('.sendingFailed').count()) === 0 && (await invoiceButtonLink(buttonOrderId).count()) === 1
  );

  // 2. Manueller Versand über URL-Parameter
  await page.goto(`/contao?do=ls_shop_orders&messageTypeID=4&orderID=${urlOrderId}`, { waitUntil: 'networkidle' });
  const urlErrors = await errorMessages();
  check('Weiterleitung nach dem Versand (URL ohne messageTypeID)', !page.url().includes('messageTypeID='), page.url());
  check(
    'Fehlermeldung nach der Weiterleitung mit Überschrift und Fehlerbeschreibung',
    urlErrors.some((message) => message.includes('Der Nachrichtentyp Rechnung (4) wurde zurückgehalten und nicht versendet.'))
      && urlErrors.some((message) => message.startsWith('[EINVOICING_MISSING_BT_84] Für den Zahlungsart-Code 58')),
    JSON.stringify(urlErrors)
  );
  await page.locator('.tl_message').first().screenshot({ path: path.join(evidenceDir, 'p3-url-parameter-fehlermeldung.png') });
  await page.screenshot({ path: path.join(evidenceDir, 'p3-url-parameter-seite.png') });

  // 3. Speichern einer Bestellung (Auslöser "bei Statusänderung sofort")
  await page.goto(`/contao?do=ls_shop_orders&act=edit&id=${saveOrderId}`, { waitUntil: 'networkidle' });
  await page.locator('select[name="status01"]').selectOption('shipped');
  await Promise.all([page.waitForNavigation({ waitUntil: 'networkidle' }), page.locator('#save').click()]);
  const saveErrors = await errorMessages();
  check(
    'Fehlermeldung nach dem Speichern mit Überschrift und Fehlerbeschreibung',
    saveErrors.some((message) => message.includes('Der Nachrichtentyp Versandbestätigung (3) wurde zurückgehalten und nicht versendet.'))
      && saveErrors.some((message) => message.startsWith('[EINVOICING_MISSING_BT_84] Für den Zahlungsart-Code 58')),
    JSON.stringify(saveErrors)
  );
  await page.locator('.tl_message').first().screenshot({ path: path.join(evidenceDir, 'p4-speichern-fehlermeldung.png') });
  await page.screenshot({ path: path.join(evidenceDir, 'p4-speichern-seite.png') });
} finally {
  await browser.close();
}

console.log(JSON.stringify(checks, null, 2));

if (checks.some((entry) => !entry.passed)) {
  process.exitCode = 1;
}
