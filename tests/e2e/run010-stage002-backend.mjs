import fs from 'node:fs/promises';
import path from 'node:path';
import { chromium } from 'playwright';

const baseUrl = 'https://m51-c53-erechnung.ddev.site';
const viewport = { width: 1440, height: 1000 };
const evidenceDir = process.argv[2];
const localconfigPath = path.resolve('../../../../../system/config/localconfig.php');

if (!evidenceDir) {
  throw new Error('Usage: node run010-stage002-backend.mjs <evidence-dir>');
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

function accountsWidget() {
  return page.locator('.widget:has(input[name="ls_shop_einvoicingSellerAccounts"])');
}

async function fillAccountCell(rowNumber, fieldNumber, value) {
  const cell = accountsWidget().locator(
    `[data-lsjs-element="assignmentInput"][data-misc-row-number="${rowNumber}"][data-misc-field-number="${fieldNumber}"]`
  );
  await cell.fill(value);
  await cell.press('Tab');
}

async function addAccountRow() {
  await accountsWidget().locator('button[data-lsjs-element="btn_addRow"]').click();
}

async function openSettings() {
  await page.goto('/contao?do=ls_shop_settings', { waitUntil: 'networkidle' });
}

async function saveSettings() {
  await Promise.all([page.waitForNavigation({ waitUntil: 'networkidle' }), page.locator('#save').click()]);
}

// Contao schreibt `localconfig.php` erst im Destruktor von `Config`, nach der 303-Antwort.
async function waitForStoredConfig(configKey, expectedFragment) {
  for (let attempt = 0; attempt < 50; attempt++) {
    const line = await storedConfigLine(configKey);
    if (line.includes(expectedFragment)) {
      return line;
    }
    await page.waitForTimeout(200);
  }
  return storedConfigLine(configKey);
}

async function reloadSettingsAfterWrite(configKey, expectedFragment) {
  const line = await waitForStoredConfig(configKey, expectedFragment);
  await page.reload({ waitUntil: 'networkidle' });
  return line;
}

async function screenshotOf(locator, fileName) {
  await locator.scrollIntoViewIfNeeded();
  await locator.screenshot({ path: path.join(evidenceDir, fileName) });
}

try {
  await page.goto('/contao/login', { waitUntil: 'domcontentloaded' });
  await page.locator('input[name=username]').fill('admin');
  await page.locator('input[name=password]').fill('admin123');
  await page.locator('button[type=submit]').click();
  await page.waitForLoadState('networkidle');

  // 1. Erklärungstexte und Vorgabewert der Vorlage
  await openSettings();
  const einvoicingFieldset = page.locator('#pal_lsShopEinvoicing_legend');
  const helpTexts = await einvoicingFieldset.locator('p.tl_help').allInnerTexts();
  for (const [fieldName, expectedText] of [
    ['ls_shop_einvoicingSellerAccounts', 'IBAN (Pflicht), BIC und Kontoinhaber (optional)'],
    ['ls_shop_einvoicingSellerIdentifier', 'BT-29'],
    ['ls_shop_einvoicingRemittanceTemplate', 'Erlaubte Platzhalter: {invoiceNumber} (Rechnungsnummer) und {customerNumber} (Kundennummer).'],
    ['ls_shop_einvoicingPaidStatusDimension', 'Ohne Festlegung gilt jede Rechnung als offen.'],
    ['ls_shop_einvoicingPaidStatusValues', 'Setzen Sie einen dieser Werte erst nach geprüftem Zahlungseingang; die E-Rechnung weist die Rechnung dann als bezahlt aus.'],
  ]) {
    check(`Erklärungstext an ${fieldName} sichtbar`, helpTexts.some((helpText) => helpText.includes(expectedText)), expectedText);
  }
  const templateValue = await page.locator('#ctrl_ls_shop_einvoicingRemittanceTemplate').inputValue();
  check('Vorlage zeigt ohne gespeicherten Wert den Vorgabewert', templateValue === '{invoiceNumber}', templateValue);
  await screenshotOf(einvoicingFieldset, '01-palette-erklaerungstexte.png');

  // 2. Ungültige Kontenzeilen werden mit Meldung abgelehnt
  await addAccountRow();
  await addAccountRow();
  await fillAccountCell(0, 0, 'DE49 6604 0018 0220 8700 00');
  await fillAccountCell(1, 1, 'BYLADEM1001');
  const postedInvalidAccounts = await accountsWidget().locator('input[name="ls_shop_einvoicingSellerAccounts"]').inputValue();
  await saveSettings();
  const accountsErrorText = (await accountsWidget().locator('p.tl_error').allInnerTexts()).join(' ');
  check(
    'Ungültige Kontenzeilen abgelehnt (Prüfziffer, BIC ohne IBAN), Meldung nennt die Zeilen',
    accountsErrorText.includes('Zeile 1: Die IBAN DE49660400180220870000 ist ungültig (Format oder Prüfziffer).')
      && accountsErrorText.includes('Zeile 2: Bitte tragen Sie eine IBAN ein.'),
    `gesendet: ${postedInvalidAccounts} | Meldung: ${accountsErrorText}`
  );
  await page.waitForTimeout(2000);
  const accountsAfterRejection = await storedConfigLine('ls_shop_einvoicingSellerAccounts');
  check('Abgelehnter Wert nicht gespeichert', accountsAfterRejection === '(nicht gesetzt)', accountsAfterRejection);
  await screenshotOf(accountsWidget(), '02-konten-ungueltig-abgelehnt.png');

  // 3. Zeile mit Leerzeichen und Kleinbuchstaben wird normalisiert gespeichert, leere Zeile verworfen
  await openSettings();
  await addAccountRow();
  await addAccountRow();
  await addAccountRow();
  await fillAccountCell(0, 0, ' de48\u00a06604 0018 0220 8700 00 ');
  await fillAccountCell(0, 1, 'byla dem1 001');
  await fillAccountCell(0, 2, 'Muster GmbH');
  await fillAccountCell(2, 0, 'gb82 west 1234 5698 7654 32');
  await fillAccountCell(2, 2, 'Zweitkonto & Co. KG');
  const postedAccounts = await accountsWidget().locator('input[name="ls_shop_einvoicingSellerAccounts"]').inputValue();
  await saveSettings();
  const accountsErrorAfterSave = (await accountsWidget().locator('p.tl_error').allInnerTexts()).join(' ');
  const expectedStoredAccounts = '[["DE48660400180220870000","BYLADEM1001","Muster GmbH"],["GB82WEST12345698765432","","Zweitkonto & Co. KG"]]';
  const storedAccounts = await reloadSettingsAfterWrite('ls_shop_einvoicingSellerAccounts', expectedStoredAccounts);
  check(
    'Konten normalisiert gespeichert, Reihenfolge erhalten, leere Zeile verworfen',
    accountsErrorAfterSave === '' && storedAccounts.includes(expectedStoredAccounts),
    `gesendet: ${postedAccounts} | gespeichert: ${storedAccounts}`
  );
  const displayedFirstIban = await accountsWidget()
    .locator('[data-lsjs-element="assignmentInput"][data-misc-row-number="0"][data-misc-field-number="0"]')
    .inputValue();
  const displayedRowCount = await accountsWidget().locator('.fields-container').count();
  check(
    'Nach dem Neuladen zeigt das Widget die normalisierten Werte in zwei Zeilen',
    displayedFirstIban === 'DE48660400180220870000' && displayedRowCount === 2,
    `erste IBAN: ${displayedFirstIban}, Zeilen: ${displayedRowCount}`
  );
  const accountColumnLabels = await accountsWidget().locator('.fields-container').first().locator('label').allInnerTexts();
  check(
    'Spaltenbeschriftungen IBAN, BIC, Kontoinhaber',
    JSON.stringify(accountColumnLabels) === JSON.stringify(['IBAN', 'BIC', 'Kontoinhaber']),
    JSON.stringify(accountColumnLabels)
  );
  await screenshotOf(accountsWidget(), '03-konten-normalisiert-gespeichert.png');

  // 4. Vorlage mit unbekanntem Platzhalter wird abgelehnt
  await page.locator('#ctrl_ls_shop_einvoicingRemittanceTemplate').fill('{orderNumber} {invoiceNumber}');
  await saveSettings();
  const templateWidget = page.locator('.widget:has(#ctrl_ls_shop_einvoicingRemittanceTemplate)');
  const templateErrorText = (await templateWidget.locator('p.tl_error').allInnerTexts()).join(' ');
  check(
    'Vorlage mit unbekanntem Platzhalter abgelehnt',
    templateErrorText.includes('Die Vorlage enthält unbekannte Platzhalter: {orderNumber}. Erlaubt sind {invoiceNumber} und {customerNumber}.'),
    templateErrorText
  );
  await page.waitForTimeout(2000);
  const templateAfterRejection = await storedConfigLine('ls_shop_einvoicingRemittanceTemplate');
  check('Abgelehnte Vorlage nicht gespeichert', templateAfterRejection === '(nicht gesetzt)', templateAfterRejection);
  await screenshotOf(templateWidget, '04-vorlage-unbekannter-platzhalter.png');

  await openSettings();
  await page.locator('#ctrl_ls_shop_einvoicingRemittanceTemplate').fill('{customerNumber} {invoiceNumber}');
  await saveSettings();
  const acceptedTemplate = await reloadSettingsAfterWrite('ls_shop_einvoicingRemittanceTemplate', "'{customerNumber} {invoiceNumber}'");
  check(
    'Vorlage mit beiden bekannten Platzhaltern gespeichert',
    acceptedTemplate.includes("'{customerNumber} {invoiceNumber}'")
      && (await page.locator('#ctrl_ls_shop_einvoicingRemittanceTemplate').inputValue()) === '{customerNumber} {invoiceNumber}',
    acceptedTemplate
  );

  // 5. Werteauswahl "bezahlt" lädt nach Wahl der Dimension
  await openSettings();
  const paidValuesFieldset = page.locator('#ctrl_ls_shop_einvoicingPaidStatusValues');
  check(
    'Ohne Dimension keine Statuswerte',
    (await paidValuesFieldset.locator('input[name="ls_shop_einvoicingPaidStatusValues[]"]').count()) === 0,
    (await paidValuesFieldset.innerText()).replace(/\s+/g, ' ')
  );
  await Promise.all([
    page.waitForNavigation({ waitUntil: 'networkidle' }),
    page.locator('#ctrl_ls_shop_einvoicingPaidStatusDimension').selectOption('2'),
  ]);
  const errorsAfterSelectingDimension = await page.locator('p.tl_error').allInnerTexts();
  check('Auswahl der Dimension ohne Fehlermeldung', errorsAfterSelectingDimension.length === 0, JSON.stringify(errorsAfterSelectingDimension));
  await reloadSettingsAfterWrite('ls_shop_einvoicingPaidStatusDimension', '= 2;');
  const dimensionTwoValues = await page.locator('#ctrl_ls_shop_einvoicingPaidStatusValues input[name="ls_shop_einvoicingPaidStatusValues[]"]').evaluateAll(
    (checkboxes) => checkboxes.map((checkbox) => checkbox.value)
  );
  check(
    'Nach Wahl von Status 2 erscheinen dessen Werte',
    JSON.stringify(dimensionTwoValues) === JSON.stringify(['notPayed', 'payed']),
    JSON.stringify(dimensionTwoValues)
  );
  await page.locator('#ctrl_ls_shop_einvoicingPaidStatusValues input[name="ls_shop_einvoicingPaidStatusValues[]"][value="payed"]').check();
  await saveSettings();
  const storedPaidValues = await reloadSettingsAfterWrite('ls_shop_einvoicingPaidStatusValues', 's:5:"payed"');
  const storedDimension = await storedConfigLine('ls_shop_einvoicingPaidStatusDimension');
  const checkedPaidValues = await page.locator('#ctrl_ls_shop_einvoicingPaidStatusValues input[name="ls_shop_einvoicingPaidStatusValues[]"]:checked').evaluateAll(
    (checkboxes) => checkboxes.map((checkbox) => checkbox.value)
  );
  check(
    'Dimension 2 und Wert "payed" gespeichert und nach dem Neuladen gewählt',
    storedDimension.includes('= 2;') && storedPaidValues.includes('a:1:{i:0;s:5:"payed";}') && JSON.stringify(checkedPaidValues) === '["payed"]',
    `${storedDimension} | ${storedPaidValues} | gewählt: ${JSON.stringify(checkedPaidValues)}`
  );
  await screenshotOf(page.locator('.widget:has(#ctrl_ls_shop_einvoicingPaidStatusDimension)'), '05a-bezahlt-dimension.png');
  await screenshotOf(page.locator('.widget:has(#ctrl_ls_shop_einvoicingPaidStatusValues)'), '05b-bezahlt-werte-status-2.png');

  await Promise.all([
    page.waitForNavigation({ waitUntil: 'networkidle' }),
    page.locator('#ctrl_ls_shop_einvoicingPaidStatusDimension').selectOption('1'),
  ]);
  const errorsAfterDimensionChange = await page.locator('p.tl_error').allInnerTexts();
  await waitForStoredConfig('ls_shop_einvoicingPaidStatusDimension', '= 1;');
  const paidValuesAfterDimensionChange = await reloadSettingsAfterWrite('ls_shop_einvoicingPaidStatusValues', "= '';");
  const dimensionOneValues = await page.locator('#ctrl_ls_shop_einvoicingPaidStatusValues input[name="ls_shop_einvoicingPaidStatusValues[]"]').evaluateAll(
    (checkboxes) => checkboxes.map((checkbox) => `${checkbox.value}${checkbox.checked ? ' [x]' : ''}`)
  );
  check(
    'Wechsel auf Status 1 lädt dessen Werte ohne Fehlermeldung; bisherige Auswahl geleert',
    JSON.stringify(dimensionOneValues) === JSON.stringify(['open', 'reviewed', 'shipped', 'canceled'])
      && errorsAfterDimensionChange.length === 0
      && paidValuesAfterDimensionChange.includes("''"),
    `${JSON.stringify(dimensionOneValues)} | Fehler: ${JSON.stringify(errorsAfterDimensionChange)} | ${paidValuesAfterDimensionChange}`
  );
  await screenshotOf(page.locator('.widget:has(#ctrl_ls_shop_einvoicingPaidStatusValues)'), '05c-bezahlt-werte-nach-wechsel-status-1.png');

  // 6. Erklärungstexte an der Zahlungsmethode
  await page.setViewportSize({ width: viewport.width, height: 2000 });
  await page.goto('/contao?do=ls_shop_payment_methods&act=edit&id=11', { waitUntil: 'networkidle' });
  const additionalInfoWidget = page.locator('.widget:has([name^="additionalInfo"])').first();
  const termsNoteWidget = page.locator('.widget:has([name^="einvoicingPaymentTermsNote"])').first();
  const additionalInfoText = (await additionalInfoWidget.innerText()).replace(/\s+/g, ' ');
  const termsNoteText = (await termsNoteWidget.innerText()).replace(/\s+/g, ' ');
  check(
    'Erklärungstext an "Zusatzinformation" sichtbar, Beschriftung ohne Beispiel',
    additionalInfoText.includes('Zusätzliche Information')
      && !additionalInfoText.includes('(z. B. Zahlungsbedingung)')
      && additionalInfoText.includes('Bitte machen Sie hier keine Angaben zu Zahlungsziel, Fälligkeit oder Bankverbindung'),
    additionalInfoText
  );
  check(
    'Erklärungstext an "Zahlungsbedingungen" sichtbar',
    termsNoteText.includes('Der Rechnungsbetrag wird über PayPal beglichen.') && termsNoteText.includes('Zahlungsziel bei 0 Tagen'),
    termsNoteText
  );
  await screenshotOf(additionalInfoWidget, '06a-zahlungsmethode-zusatzinformation.png');
  await screenshotOf(termsNoteWidget, '06b-zahlungsmethode-zahlungsbedingungen.png');
} finally {
  await browser.close();
}

const protocolLines = checks.map(
  (singleCheck) => `${singleCheck.passed ? 'BESTANDEN' : 'NICHT BESTANDEN'} | ${singleCheck.description}${singleCheck.detail ? `\n    ${singleCheck.detail}` : ''}`
);
const protocol = `Viewport ${viewport.width}x${viewport.height} (Zahlungsmethode ${viewport.width}x2000), Backend-Benutzer admin (Sprache de)\n\n${protocolLines.join('\n')}\n`;
await fs.writeFile(path.join(evidenceDir, 'playwright-backend.txt'), protocol);
console.log(protocol);

if (checks.some((singleCheck) => !singleCheck.passed)) {
  process.exitCode = 1;
}
