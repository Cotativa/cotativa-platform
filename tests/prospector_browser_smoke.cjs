const assert = require('node:assert/strict');
const fs = require('node:fs/promises');
const path = require('node:path');
const { chromium } = require('playwright');

const origin = 'http://cotativa.test';
const fixtureDir = process.env.PROSPECTOR_BROWSER_FIXTURES;
const screenshots = process.env.PROSPECTOR_BROWSER_SCREENSHOTS;
const screens = {
  prospector: 'Funil de prospecção e relacionamento',
  'prospector-diagnosis': 'Fila de diagnóstico',
  'prospector-opportunity': 'Preparação da abordagem',
  'prospector-interested': 'Respostas e inscrições',
  'prospector-remarketing': 'Sequência D0, D3, D8 e D15',
};

async function run() {
  assert(fixtureDir && screenshots, 'Set the fixture and screenshot paths');
  await fs.mkdir(screenshots, { recursive: true });
  const browser = await chromium.launch();
  try {
    for (const [device, width, height] of [['desktop', 1440, 900], ['celular', 375, 812]]) {
      const page = await browser.newPage({ viewport: { width, height } });
      await page.route('**/*', async (route) => {
        const url = new URL(route.request().url());
        if (url.origin !== origin) return route.abort();
        if (['/admin/assets/admin.css', '/admin/assets/prospector.css'].includes(url.pathname)) {
          return route.fulfill({ path: path.join(__dirname, '..', url.pathname), contentType: 'text/css' });
        }
        const fixture = url.searchParams.get('page') || 'prospector';
        if (url.pathname === '/admin/' && Object.hasOwn(screens, fixture)) {
          return route.fulfill({ path: path.join(fixtureDir, fixture + '.html'), contentType: 'text/html; charset=utf-8' });
        }
        return route.abort();
      });

      await page.goto(origin + '/admin/');
      await page.getByRole('heading', { name: screens.prospector }).waitFor();
      assert(await page.getByRole('link', { name: 'Envio automático bloqueado' }).isVisible());
      const nav = page.getByRole('navigation', { name: 'Etapas do Prospector' });
      for (const [label, fixture] of [
        ['Visão geral', 'prospector'], ['Diagnóstico', 'prospector-diagnosis'],
        ['Abordagem', 'prospector-opportunity'], ['Interessados', 'prospector-interested'],
        ['Remarketing', 'prospector-remarketing'],
      ]) {
        if (fixture !== 'prospector') await nav.getByRole('link', { name: label, exact: true }).click();
        await page.getByRole('heading', { name: screens[fixture] }).waitFor();
        assert.equal(await nav.getByRole('link', { name: label, exact: true }).getAttribute('aria-current'), 'page');
        if (fixture === 'prospector-diagnosis') {
          assert(await page.getByLabel('Situação').isVisible());
          const auditoria = page.getByRole('link', { name: 'Abrir auditoria do site' }).first();
          assert.match(await auditoria.getAttribute('href'), /scan=12/);
        }
        if (fixture === 'prospector-interested') {
          await page.getByText('Registrar confirmação', { exact: true }).first().click();
          assert(await page.getByLabel('Referência da confirmação').first().isVisible());
        }
        if (fixture === 'prospector-remarketing') {
          await page.getByText('Site e conversão', { exact: true }).first().click();
          assert(await page.getByRole('link', { name: 'Abrir artigo do Radar' }).first().isVisible());
        }
        await page.screenshot({ path: path.join(screenshots, device + '-' + fixture + '.png'), fullPage: true });
        const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
        assert(overflow <= 1, device + ' ' + fixture + ': horizontal overflow of ' + overflow + 'px');
      }
      await page.close();
    }
    console.log('Prospector browser smoke OK: five screens at 1440px and 375px');
  } finally {
    await browser.close();
  }
}

run().catch((error) => {
  console.error(error);
  process.exitCode = 1;
});
