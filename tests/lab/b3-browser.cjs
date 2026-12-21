'use strict';
const assert = require('node:assert/strict');
const path = require('node:path');
const { chromium } = require(process.env.LUNA_PLAYWRIGHT_PATH || 'playwright');
const output = process.env.LUNA_B3_SCREENSHOTS;
const b2 = 'http://127.0.0.1:38032';
const b3 = 'http://127.0.0.1:38029';
const dashboard = '/dashboard';
const invoice = '/documents/invoices?from=2031-01-01&to=2031-12-31&status=ISSUED&per_page=50';
const releaseDialog = '[data-release-dialog][open]';
const snap = async (page, name) => {
  if (output) await page.screenshot({path: path.join(output, name + '.png'), animations: 'disabled'});
};
const run = async () => {
  const browser = await chromium.launch({channel: 'msedge', headless: true, args: ['--disable-background-networking']});
  const errors = [];
  const assertReflow = async (page, label) => {
    const report = await page.evaluate(() => ({
      width: innerWidth, actual: document.documentElement.scrollWidth,
      overflow: [...document.querySelectorAll('body *')].filter(el => el.getBoundingClientRect().right > innerWidth + 1
        && !el.closest('.table-wrap')).slice(0, 12).map(el => el.tagName + '.' + el.className),
    }));
    assert.ok(report.actual <= report.width, label + ': ' + JSON.stringify(report));
  };
  const open = async (url, opts) => {
    const context = await browser.newContext({locale: 'it-IT', viewport: {width: 1440, height: 900}, ...opts});
    await context.route('**/*', route => {
      const target = new URL(route.request().url());
      return target.origin === url ? route.continue() : route.abort();
    });
    const page = await context.newPage();
    page.on('pageerror', error => errors.push(error.message));
    await page.goto(url + '/login');
    await page.locator('input[name=email]').fill(process.env.LUNA_B3_BROWSER_USER);
    await page.locator('input[name=password]').fill(process.env.LUNA_B3_BROWSER_PASSWORD);
    await page.locator('button[type=submit]').click();
    await page.waitForURL(new RegExp(url + '/dashboard$'));
    return {context, page};
  };
  try {
    const baseline = await open(b2);
    await baseline.page.goto(b2 + invoice);
    await baseline.page.getByText('LUNA-ACL-A', {exact: true}).waitFor();
    await snap(baseline.page, '01-b2-fatture-desktop');
    await baseline.page.goto(b2 + '/imports');
    await snap(baseline.page, '03-b2-importazioni-desktop');
    await baseline.page.setViewportSize({width: 390, height: 844});
    await snap(baseline.page, '05-b2-importazioni-mobile');
    await baseline.context.close();

    const primary = await open(b3);
    const {page, context} = primary;
    await page.locator(releaseDialog).waitFor();
    assert.equal(await page.evaluate(() => document.activeElement.id), 'luna-release-heading');
    await snap(page, '07-b3-novita-modale');
    await page.keyboard.press('Escape');
    await page.locator(releaseDialog).waitFor({state: 'hidden'});
    await page.waitForFunction(async () => !(await (await fetch('/help/whats-new/pending')).json()).releases.length);
    await page.reload();
    assert.equal(await page.locator(releaseDialog).count(), 0);
    await page.goto(b3 + invoice);
    await page.getByText('LUNA-ACL-A', {exact: true}).waitFor();
    await page.getByText('Esporta risultati', {exact: true}).click();
    const csv = page.getByRole('link', {name:'CSV',exact:true});
    assert.match(await csv.getAttribute('href'), /from=2031-01-01.*to=2031-12-31/);
    const exportUrl = new URL(await csv.getAttribute('href'), b3);
    assert.equal(exportUrl.searchParams.get('status'), 'ISSUED');
    const response = await context.request.get(exportUrl.href);
    const file = await response.text();
    assert.match(file, /LUNA-ACL-A/);
    assert.doesNotMatch(file, /LUNA-ACL-B|Warning/);
    for (const [label, prefix] of [['PDF','%PDF'], ['XLSX','PK']]) {
      const link = page.getByRole('link', {name:label,exact:true});
      const download = await context.request.get(new URL(await link.getAttribute('href'), b3).href);
      assert.equal(download.status(), 200);
      assert.equal((await download.body()).subarray(0, prefix.length).toString('ascii'), prefix);
    }
    await snap(page, '02-b3-fatture-desktop');
    await page.locator('#luna-menu-search').fill('fatture attive');
    await page.keyboard.press('Enter');
    assert.equal(await page.evaluate(() => document.activeElement.textContent.trim()), 'Fatture attive');
    await page.locator('#luna-menu-search').fill('nessun risultato per questa frase');
    await page.getByText('Nessuna funzione trovata').waitFor();
    await page.locator('#luna-menu-search').press('Escape');
    await page.goto(b3 + '/imports');
    await page.getByRole('heading', {name:'Carica e controlla i dati'}).waitFor();
    await snap(page, '04-b3-importazioni-desktop');
    await page.setViewportSize({width: 768, height: 1024});
    await assertReflow(page, 'tablet imports must not overflow');
    await page.setViewportSize({width: 390, height: 844});
    await assertReflow(page, 'mobile imports must not overflow');
    await snap(page, '06-b3-importazioni-mobile');
    await page.getByRole('button', {name:'Apri menu'}).click();
    assert.equal(await page.getByRole('button', {name:'Chiudi menu', exact:true}).first().evaluate(el => el === document.activeElement), true);
    await page.keyboard.press('Escape');
    assert.equal(await page.getByRole('button', {name:'Apri menu'}).getAttribute('aria-expanded'), 'false');
    await page.getByLabel('Aiuto', {exact:true}).click();
    await page.getByRole('link', {name:/Novità di Luna/}).click();
    await page.getByRole('heading', {name:'Novità di Luna'}).waitFor();
    await page.locator('[name=category]').selectOption('fix');
    await page.getByRole('button', {name:'Applica filtri'}).click();
    await page.getByText('Cambio di pagina e righe anche senza JavaScript').waitFor();
    assert.equal(await page.getByText('Le novità hanno un posto fisso').count(), 0);
    await snap(page, '08-b3-archivio-mobile');
    await page.setViewportSize({width: 1440, height: 900});
    await page.goto(b3 + '/imports');
    await page.locator('[name=import_type]').selectOption('customers');
    await page.locator('[name=import_file]').setInputFiles({
      name:'b3-lab.csv', mimeType:'text/csv', buffer:Buffer.from('code;business_name\nB3-STAGED;Cliente solo in anteprima\n'),
    });
    await page.getByRole('button', {name:'Carica e analizza'}).click();
    await page.waitForURL(/\/imports\/\d+$/);
    await page.getByRole('heading', {name:'Controlla il lotto'}).waitFor();
    await page.getByText('Cliente solo in anteprima', {exact:true}).waitFor();
    await page.getByRole('button', {name:'Conferma importazione'}).click();
    await page.locator('[data-action-confirm][open]').waitFor();
    await page.keyboard.press('Escape');
    await page.goto(b3 + '/r/customers');
    await page.getByRole('heading', {name:'Clienti',exact:true}).waitFor();
    assert.equal(await page.getByText('Cliente solo in anteprima', {exact:true}).count(), 0);
    assert.ok(await page.locator('[data-row-select]').count());
    {
      await page.locator('[data-row-select]').first().check();
      await page.locator('#bulk-form select').selectOption('deactivate');
      await page.getByRole('button', {name:'Applica alla selezione'}).click();
      await page.locator('[data-action-confirm][open]').waitFor();
      assert.match(await page.locator('[data-confirm-message]').textContent(), /1 record/);
      await page.keyboard.press('Escape');
      assert.equal(await page.locator('[data-action-confirm][open]').count(), 0);
    }
    if (process.env.LUNA_B6_BROWSER_ORDER) {
      await page.goto(b3 + '/r/customers/review-duplicates');
      await page.getByText('Scheda B5 inattiva', {exact:true}).waitFor();
      await page.setViewportSize({width: 390, height: 844});
      await assertReflow(page, 'B6 duplicate report at 390 px');
      const field = page.getByRole('combobox', {name:'Confronta per'});
      await field.focus();
      await page.keyboard.press('Tab');
      assert.equal(await page.evaluate(() => document.activeElement.textContent.trim()), 'Verifica');
      await field.selectOption('tax_code');
      await page.getByRole('button', {name:'Verifica',exact:true}).click();
      await page.getByRole('heading', {name:/Codice fiscale: LABCF1/}).waitFor();
      assert.equal(await page.getByText('Scheda B5 inattiva',{exact:true}).count(), 0);
      await page.setViewportSize({width: 1440, height: 900});
      const orderPath = '/documents/orders/' + process.env.LUNA_B6_BROWSER_ORDER;
      const sourceResponse = await page.goto(b3 + orderPath);
      assert.equal(sourceResponse.status(), 200);
      await page.getByRole('combobox', {name:'Destinazione',exact:true}).selectOption('DDT', {timeout: 7500});
      await page.getByLabel('Quantità da convertire, riga 1').fill('1');
      await page.getByRole('button', {name:'Rivedi conversione'}).click();
      await page.waitForURL(/\/convert-preview$/);
      await page.getByRole('heading', {name:'Rivedi conversione'}).waitFor();
      await page.setViewportSize({width: 390, height: 844});
      await assertReflow(page, 'B6 conversion preview at 390 px');
      await page.getByRole('button', {name:'Conferma e crea bozza'}).click();
      await page.waitForURL(/\/documents\/ddt\/\d+$/);
      await page.getByRole('heading', {name:'Catena documentale'}).waitFor();
      console.log('PASS B6 Playwright: duplicate report via keyboard and mobile; sales order to linked draft');
    }
    await context.close();
    const fresh = await open(b3);
    await fresh.page.locator(releaseDialog).waitFor();
    const tab = await fresh.context.newPage();
    await tab.goto(b3 + dashboard);
    await tab.locator(releaseDialog).waitFor();
    await tab.getByRole('button', {name:'Ho letto questa versione'}).click();
    await tab.locator(releaseDialog).waitFor({state:'hidden'});
    await fresh.page.bringToFront();
    await fresh.page.evaluate(() => window.dispatchEvent(new Event('focus')));
    await fresh.page.locator(releaseDialog).waitFor({state:'hidden'});
    await fresh.context.close();
    const noJs = await open(b3, {javaScriptEnabled: false});
    await noJs.page.goto(b3 + '/help/whats-new?category=feature');
    await noJs.page.getByText('Le novità hanno un posto fisso').waitFor();
    assert.equal(await noJs.page.getByText('Trova le funzioni dal menu').count(), 0);
    assert.deepEqual(errors, [], 'no unhandled JS errors on lab pages');
    console.log('PASS B3 Playwright: desktop, tablet, mobile, tastiera, filtri/export, archivio senza JS, conferma tra schede');
  } finally { await browser.close(); }
};
run().catch(error => { console.error(error); process.exitCode = 1; });
