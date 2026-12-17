import fs from 'node:fs/promises';
import path from 'node:path';
import { execFile } from 'node:child_process';
import { promisify } from 'node:util';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);
const execFileAsync = promisify(execFile);
const ddevProjectRoot = path.resolve(__dirname, '../../../../../');
// `ddev exec` startet im Projektverzeichnis; der Bundle-Pfad gilt daher auch im Container.
const bundlePathInProject = path
  .relative(ddevProjectRoot, path.resolve(__dirname, '../..'))
  .split(path.sep)
  .join('/');
const artifactRoot = path.join(__dirname, '.cache');
const localConfigurationPath = path.join(__dirname, 'e2e.local.json');

const fixtures = [
  { id: 'S1-EINV-001' },
  { id: 'S1-EINV-002' },
  { id: 'S1-EINV-003' },
  { id: 'S2-EINV-006' },
  { id: 'S2-EINV-010' },
  { id: 'S3-EINV-001' },
  { id: 'S3-EINV-002' },
  { id: 'S3-EINV-003' },
  { id: 'S3-EINV-004' },
  { id: 'S3-EINV-005' },
  { id: 'S4-EINV-001' },
  { id: 'S4-EINV-002' },
  { id: 'S4-EINV-003' },
  { id: 'S4-EINV-004' },
  { id: 'S4-EINV-005' },
  { id: 'S4-EINV-006' },
  { id: 'S4-EINV-007' },
  { id: 'S6-EINV-001' },
  { id: 'S6-EINV-002' },
  { id: 'S6-EINV-003' },
  { id: 'S6-EINV-004' },
  { id: 'S6-EINV-005' },
];
const standardCustomerDataFields = [
  'firstname',
  'lastname',
  'company',
  'VATID',
  'street',
  'postal',
  'city',
  'country',
  'phone',
  'email',
  'useDeviantShippingAddress',
];
const standardDeviantShippingAddressFields = [
  'firstname_alternative',
  'lastname_alternative',
  'company_alternative',
  'street_alternative',
  'postal_alternative',
  'city_alternative',
  'country_alternative',
];
const fixtureFilter = process.argv[2] ?? null;
// Gegenprobe: gleicher Warenkorb ohne Einlösung der Gutscheine aus `_frontend.coupons`.
const skipCoupons = process.argv.slice(3).includes('--without-coupons');

async function main() {
  const localConfiguration = await readLocalConfiguration();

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
      await runFixture(browser, fixture, localConfiguration);
    }
  } finally {
    await browser.close();
  }
}

// Ohne Datei oder Wert bricht das Werkzeug ab; es gibt keinen Rückfall auf Werte des Testsystems.
async function readLocalConfiguration() {
  let localConfigurationSource;

  try {
    localConfigurationSource = await fs.readFile(localConfigurationPath, 'utf8');
  } catch (error) {
    if (error.code === 'ENOENT') {
      throw new Error(
        `Missing file ${localConfigurationPath}. Copy e2e.dist.json to e2e.local.json and adjust the values.`
      );
    }

    throw error;
  }

  const localConfiguration = JSON.parse(localConfigurationSource);

  for (const key of ['baseUrl', 'fixturesDir']) {
    if (typeof localConfiguration?.[key] !== 'string' || localConfiguration[key].trim() === '') {
      throw new Error(`Missing key ${key} in ${localConfigurationPath}.`);
    }
  }

  return {
    baseUrl: localConfiguration.baseUrl.trim(),
    // Relativ zu `tests/e2e/`, wie in `apply-fixture-config.php`.
    fixturesRoot: path.resolve(__dirname, localConfiguration.fixturesDir.trim()),
  };
}

async function runFixture(browser, fixture, { baseUrl, fixturesRoot }) {
  const fixtureRoot = path.join(fixturesRoot, fixture.id);
  const configuration = JSON.parse(
    await fs.readFile(path.join(fixtureRoot, 'konfiguration.json'), 'utf8')
  );
  const orderSnapshot = await readOrderSnapshotIfPresent(fixtureRoot);

  const context = await browser.newContext({
    baseURL: baseUrl,
    ignoreHTTPSErrors: true,
  });
  const page = await context.newPage();
  // Das Kundenformular der Gruppe gilt nur für den Lauf dieses Fixtures.
  const formAssignments = await readFormAssignments(configuration);

  try {
    await applyFixtureConfiguration(fixture.id);

    const paymentMethod = await resolvePaymentMethod(fixture.id, configuration);
    const expectedCartItems = configuration._frontend.cart;
    const expectedCustomerData = configuration._frontend.customerData;
    const productLinksByCode = collectProductLinks(orderSnapshot);

    // Neue Fixtures haben noch keinen Snapshot; ihre Produkt-URLs kommen aus der Datenbank.
    for (const cartItem of expectedCartItems) {
      if (!productLinksByCode.has(cartItem.product)) {
        const resolvedUrl = await resolveProductUrlFromDatabase(cartItem.product);

        if (resolvedUrl !== null) {
          productLinksByCode.set(cartItem.product, resolvedUrl);
        }
      }
    }

    const fallbackProductUrl = [...productLinksByCode.values()][0] ?? null;

    for (const cartItem of expectedCartItems) {
      const productUrl = productLinksByCode.get(cartItem.product) ?? fallbackProductUrl;

      if (productUrl === null) {
        throw new Error(`No product URL could be resolved for ${fixture.id}.`);
      }

      await page.goto(productUrl, { waitUntil: 'domcontentloaded' });
      await page.locator('input[name^="quantity_"]').first().fill(String(cartItem.quantity));
      await page.getByRole('button', { name: 'In den Warenkorb' }).click();
      await page.waitForLoadState('networkidle');
    }

    await page.goto('/de/warenkorb/', { waitUntil: 'domcontentloaded' });

    if (!skipCoupons) {
      for (const couponCode of configuration._frontend.coupons ?? []) {
        await redeemCoupon(page, couponCode);
      }
    }

    const member = resolveLoginMember(configuration);

    if (member !== null) {
      // Nur Fixtures mit Mitglied auf Ebene 1 bestellen eingeloggt.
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

    if ('street' in expectedCustomerData) {
      await page.locator('input[name="street"]').fill(expectedCustomerData.street);
    }

    await page.locator('input[name="postal"]').fill(expectedCustomerData.postal);
    await page.locator('input[name="city"]').fill(expectedCustomerData.city);
    await page.locator('select[name="country"]').selectOption(expectedCustomerData.country);
    await page.locator('input[name="email"]').fill(expectedCustomerData.email);
    await fillIfVisible(page, 'input[name="company"]', expectedCustomerData.company);
    await fillIfVisible(page, 'input[name="VATID"]', expectedCustomerData.VATID);
    await fillIfVisible(page, 'input[name="phone"]', expectedCustomerData.phone);

    for (const [fieldName, value] of Object.entries(expectedCustomerData)) {
      if (standardCustomerDataFields.includes(fieldName) || fieldName.endsWith('_alternative')) {
        continue;
      }

      await fillDeviantFormField(page, fixture.id, fieldName, value);
    }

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

      for (const [fieldName, value] of Object.entries(expectedCustomerData)) {
        if (!fieldName.endsWith('_alternative') || standardDeviantShippingAddressFields.includes(fieldName)) {
          continue;
        }

        await fillDeviantFormField(page, fixture.id, fieldName, value);
      }
    }

    await page.getByRole('button', { name: 'Bestätigen' }).click();
    await page.waitForLoadState('networkidle');

    const paymentOptionSelector = await selectPaymentMethod(page, fixture.id, paymentMethod);
    await fillSepaMandateFormIfPresent(page, paymentOptionSelector, member);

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

    const exportedOrder = await exportOrder(orderIdentificationHash);
    await fs.writeFile(path.join(artifactRoot, `${fixture.id}.order.json`), exportedOrder, 'utf8');

    if (title.includes('An Error Occurred') || bodyText.includes('Something is broken')) {
      throw new Error(`Checkout for ${fixture.id} ended on an error page: ${title}`);
    }

    const order = JSON.parse(exportedOrder);

    if (order.paymentMethod_alias !== paymentMethod.alias) {
      throw new Error(
        `${fixture.id}: order ${order.orderNr} was placed with payment method ${order.paymentMethod_alias}, expected ${paymentMethod.alias}.`
      );
    }

    console.log(
      `${fixture.id}: order ${order.id} / ${order.orderNr}, payment method ${order.paymentMethod_alias} (${title} -> ${url})`
    );
  } catch (error) {
    await page.screenshot({ path: path.join(artifactRoot, `${fixture.id}.error.png`), fullPage: true });
    await fs.writeFile(path.join(artifactRoot, `${fixture.id}.error.html`), await page.content(), 'utf8');
    throw error;
  } finally {
    await context.close();
    await restoreFormAssignments(formAssignments);
  }
}

async function readFormAssignments(configuration) {
  const memberGroupIds = Object.entries(configuration.tl_member_group ?? {})
    .filter(([, memberGroup]) => memberGroup !== null && 'lsShopFormCustomerData' in memberGroup)
    .map(([memberGroupId]) => Number.parseInt(memberGroupId, 10));

  if (memberGroupIds.length === 0) {
    return [];
  }

  if (memberGroupIds.some((memberGroupId) => !Number.isInteger(memberGroupId))) {
    throw new Error(`Unexpected member group IDs: ${memberGroupIds.join(', ')}`);
  }

  const { stdout } = await execFileAsync(
    'ddev',
    ['mysql', '-N', '-e', `SELECT id, lsShopFormCustomerData FROM tl_member_group WHERE id IN (${memberGroupIds.join(',')})`],
    { cwd: ddevProjectRoot }
  );

  return stdout.trim().split('\n').filter((line) => line !== '').map((line) => {
    const [memberGroupId, formId] = line.split('\t').map((value) => Number.parseInt(value, 10));

    return { memberGroupId, formId };
  });
}

async function restoreFormAssignments(formAssignments) {
  for (const { memberGroupId, formId } of formAssignments) {
    await execFileAsync(
      'ddev',
      ['mysql', '-e', `UPDATE tl_member_group SET lsShopFormCustomerData = ${formId} WHERE id = ${memberGroupId}`],
      { cwd: ddevProjectRoot }
    );
    console.log(`tl_member_group.lsShopFormCustomerData[${memberGroupId}] restored to ${formId}`);
  }
}

function resolveLoginMember(configuration) {
  if (configuration._frontend?.loginState !== 'logged-in') {
    return null;
  }

  const member = Object.values(configuration.tl_member ?? {})[0] ?? null;

  if (typeof member?.username !== 'string' || typeof member?.password !== 'string') {
    return null;
  }

  return member;
}

async function redeemCoupon(page, couponCode) {
  if (typeof couponCode !== 'string' || !/^[A-Za-z0-9_-]+$/.test(couponCode)) {
    throw new Error(`Unexpected coupon code: ${couponCode}`);
  }

  const couponGroup = page.locator('.field-group.coupons').first();
  const couponForm = couponGroup.locator('form.formUseCoupon');

  // Das Eingabefeld ist erst nach dem Aufklappen der Gutscheinzeile sichtbar.
  if (!(await couponForm.isVisible())) {
    await couponGroup.locator('[data-lsjs-element="toggler"]').click();
  }

  await couponForm.locator('input[name="use_coupon"]').first().fill(couponCode);
  await couponForm.locator('button[type="submit"]').click();
  await page.waitForLoadState('networkidle');
  await page.goto('/de/warenkorb/', { waitUntil: 'networkidle' });

  if (await page.locator('.field-group.coupons .delete-coupon').count() === 0) {
    throw new Error(`Coupon ${couponCode} was not redeemed.`);
  }
}

// Die CSS-ID kommt aus Ebene 1, sonst aus der Datenbank; ohne CSS-ID bricht das Werkzeug ab.
async function resolvePaymentMethod(fixtureId, configuration) {
  const alias = configuration._frontend?.paymentMethod;

  if (typeof alias !== 'string' || !/^[A-Za-z0-9_-]+$/.test(alias)) {
    throw new Error(`${fixtureId}: unexpected payment method alias: ${alias}`);
  }

  const configuredRecord = Object.values(configuration.tl_ls_shop_payment_methods ?? {})
    .find((paymentMethodRecord) => paymentMethodRecord?.alias === alias);
  let cssId = typeof configuredRecord?.cssID === 'string' ? configuredRecord.cssID.trim() : '';

  if (cssId === '') {
    const { stdout } = await execFileAsync(
      'ddev',
      ['mysql', '-N', '-e', `SELECT id, cssID FROM tl_ls_shop_payment_methods WHERE alias = '${alias}'`],
      { cwd: ddevProjectRoot }
    );
    const rows = stdout.split('\n').filter((line) => line.trim() !== '');

    if (rows.length !== 1) {
      throw new Error(`${fixtureId}: payment method ${alias} found ${rows.length} times in tl_ls_shop_payment_methods, expected once.`);
    }

    cssId = (rows[0].split('\t')[1] ?? '').trim();
  }

  if (!/^[A-Za-z0-9_-]+$/.test(cssId)) {
    throw new Error(`${fixtureId}: payment method ${alias} has no usable CSS ID: '${cssId}'`);
  }

  return { alias, cssId };
}

// Kein Rückfall auf die Vorauswahl von Merconis: ohne passende, ausgewählte Option bricht das Werkzeug ab.
async function selectPaymentMethod(page, fixtureId, { alias, cssId }) {
  const optionSelector = `.paymentSelection [id="${cssId}"]`;
  const optionDescription = `${fixtureId}: payment method ${alias} (CSS ID ${cssId})`;
  const option = page.locator(optionSelector);

  // Merconis lädt die Auswahl nach dem Bestätigen der Kundendaten per Ajax nach.
  await page.locator('.paymentSelection .paymentAndShippingOptionContainer').first().waitFor({ timeout: 30000 }).catch((error) => {
    throw new Error(`${fixtureId}: the checkout shows no payment methods: ${error.message}`);
  });

  if (await option.count() !== 1) {
    throw new Error(`${optionDescription} is not offered in the checkout.`);
  }

  const wasPreselected = await isSelectedOption(option);

  if (!wasPreselected) {
    const optionLink = option.locator('a').first();

    if (await optionLink.count() === 0) {
      throw new Error(`${optionDescription} is not selectable.`);
    }

    await optionLink.click();
    await page.waitForLoadState('networkidle');
    await page.locator(`${optionSelector}.selected`).waitFor({ timeout: 30000 }).catch((error) => {
      throw new Error(`${optionDescription} is not marked as selected after the selection: ${error.message}`);
    });
  }

  if (!(await isSelectedOption(page.locator(optionSelector)))) {
    throw new Error(`${optionDescription} is not marked as selected after the selection.`);
  }

  console.log(`${optionDescription}: ${wasPreselected ? 'preselected by Merconis' : 'selected explicitly'}`);

  return optionSelector;
}

async function isSelectedOption(option) {
  return /(^|\s)selected(\s|$)/.test((await option.getAttribute('class')) ?? '');
}

// Zusatzformular der SEPA-Lastschrift mit den Mandatsdaten des Mitglieds.
async function fillSepaMandateFormIfPresent(page, paymentOptionSelector, member) {
  const accountHolderField = page.locator(`${paymentOptionSelector} input[name="kontoinhaber"]`);

  if (await accountHolderField.count() === 0 || member === null) {
    return;
  }

  await accountHolderField.fill(`${member.firstname} ${member.lastname}`);
  await page.locator(`${paymentOptionSelector} input[name="iban"]`).fill(member.lsShopEinvoicingDebtorIban);
  await page.locator(`${paymentOptionSelector} [type="submit"]`).first().click();
  await page.waitForLoadState('networkidle');
}

// Felder eines abweichenden Formulars müssen vorhanden sein.
async function fillDeviantFormField(page, fixtureId, fieldName, value) {
  if (!/^[A-Za-z0-9_]+$/.test(fieldName)) {
    throw new Error(`${fixtureId}: unexpected form field name: ${fieldName}`);
  }

  const field = page.locator(`input[name="${fieldName}"]`);

  if (await field.count() === 0) {
    throw new Error(`${fixtureId}: form field ${fieldName} is missing in the checkout form.`);
  }

  await field.fill(value);
}

async function readOrderSnapshotIfPresent(fixtureRoot) {
  try {
    return JSON.parse(await fs.readFile(path.join(fixtureRoot, 'order-snapshot.json'), 'utf8'));
  } catch (error) {
    if (error.code === 'ENOENT') {
      return null;
    }

    throw error;
  }
}

async function resolveProductUrlFromDatabase(productCode) {
  if (!/^[A-Za-z0-9_-]+$/.test(productCode)) {
    throw new Error(`Unexpected product code: ${productCode}`);
  }

  const query = `SELECT p.alias, pg.alias FROM tl_ls_shop_product p `
    + `JOIN tl_page pg ON pg.id = CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(p.pages, '"', 2), '"', -1) AS UNSIGNED) `
    + `WHERE p.lsShopProductCode = '${productCode}' AND p.published = '1' LIMIT 1`;
  const { stdout } = await execFileAsync('ddev', ['mysql', '-N', '-e', query], { cwd: ddevProjectRoot });
  const [productAlias, pageAlias] = stdout.trim().split('\t');

  if (!productAlias || !pageAlias) {
    return null;
  }

  return `/de/${pageAlias}/product/${productAlias}/`;
}

function collectProductLinks(orderSnapshot) {
  const productLinksByCode = new Map();

  for (const item of Object.values(orderSnapshot?.items ?? {})) {
    const code = item?.extendedInfo?._code;
    const link = item?.extendedInfo?._linkToProduct;

    if (typeof code === 'string' && typeof link === 'string' && link !== '') {
      productLinksByCode.set(code, link);
    }
  }

  return productLinksByCode;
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
      `cd ${bundlePathInProject} && php tests/e2e/read-order.php '${orderIdentificationHash}'`,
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
      `cd ${bundlePathInProject} && php tests/e2e/apply-fixture-config.php '${fixtureId}'`,
    ],
    { cwd: ddevProjectRoot }
  );
}

main().catch((error) => {
  console.error(error);
  process.exitCode = 1;
});
