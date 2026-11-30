// Test d'interface : rend les deux onglets dans Chrome sans écran, relie une VM par glisser-déposer,
// crée un réseau par le formulaire et relève les erreurs JavaScript.
// Usage : node tests/ui/ui_test.js <dossier-captures>   (serveur php -S déjà lancé sur :8765)
const puppeteer = require(process.env.PUPPETEER || 'puppeteer-core');
const OUT = process.argv[2] || '/tmp/vmnet-shots';
const BASE = 'http://127.0.0.1:8765/';
require('fs').mkdirSync(OUT, { recursive: true });

const sleep = ms => new Promise(r => setTimeout(r, ms));
let fails = 0;
const ok = (c, what) => { console.log((c ? '  ok   ' : '  FAIL ') + what); if (!c) fails++; };

(async () => {
  const browser = await puppeteer.launch({ executablePath: '/usr/bin/google-chrome', headless: true, args: ['--no-sandbox', '--lang=fr-FR'] });
  const page = await browser.newPage();
  await page.setViewport({ width: 1440, height: 900, deviceScaleFactor: 1 });
  const errors = [];
  page.on('pageerror', e => errors.push('pageerror: ' + e.message));
  page.on('console', m => { if (m.type() === 'error' || m.type() === 'warning') errors.push(m.type() + ': ' + m.text()); });
  const apiCalls = [];
  page.on('request', r => { if (r.url().includes('api.php')) apiCalls.push(new URLSearchParams(r.postData() || '').get('action')); });

  await page.goto(BASE, { waitUntil: 'networkidle0' });
  await page.waitForSelector('#vmnet-topology .vn-node', { timeout: 8000 });
  const ids = await page.$$eval('#vmnet-topology .vn-node', els => els.map(e => e.dataset.id));
  console.log('    nœuds : ' + ids.join(', '));
  for (const id of ['uplink', 'net:default', 'net:lab', 'net:iso', 'net:dmz', 'br:br0', 'br:br0.20', 'vm:Bazzite', 'vm:Windows 11', 'ct:jellyfin', 'ct:nginx', 'rt:r1'])
    ok(ids.includes(id), 'nœud ' + id);
  const edges = await page.$$eval('#vmnet-topology .vn-edge', els => els.map(e => e.dataset.edge));
  console.log('    liens : ' + edges.length);
  ok(edges.length >= 8, 'liens dessinés (' + edges.length + ')');
  // Pas de chevauchement de nœuds
  const overlap = await page.$$eval('#vmnet-topology .vn-node', els => {
    const r = els.map(e => e.getBoundingClientRect());
    let n = 0;
    for (let i = 0; i < r.length; i++) for (let j = i + 1; j < r.length; j++)
      if (r[i].left < r[j].right - 2 && r[j].left < r[i].right - 2 && r[i].top < r[j].bottom - 2 && r[j].top < r[i].bottom - 2) n++;
    return n;
  });
  ok(overlap === 0, 'aucun nœud ne se chevauche (' + overlap + ')');
  await page.screenshot({ path: OUT + '/1-topologie.png' });

  // Sélection d'un réseau → panneau latéral
  await page.click('#vmnet-topology [data-id="net:lab"] .vn-box');
  await sleep(200);
  const panelText = await page.$eval('#vmnet-topology .vn-panel', e => e.innerText);
  ok(/lab/.test(panelText) && /10\.10\.0\.0\/24/.test(panelText), 'panneau du réseau lab');
  await page.screenshot({ path: OUT + '/2-panneau-reseau.png' });

  // Lien routeur → réseau NAT : la commande de route est proposée
  await page.click('#vmnet-topology [data-edge="e:rt:rt:r1>net:lab"] .vn-lbl-bg');
  await sleep(200);
  const rtPanel = await page.$eval('#vmnet-topology .vn-panel', e => e.innerText);
  ok(/ip route add 10\.30\.0\.0\/24 via 10\.10\.0\.2/.test(rtPanel) && /route -p add 10\.30\.0\.0 mask 255\.255\.255\.0 10\.10\.0\.2/.test(rtPanel), 'commande de route proposée pour lab → dmz');
  await page.screenshot({ path: OUT + '/2b-panneau-lien-routeur.png' });

  // Glisser le + de Bazzite vers dmz
  const port = await page.$('#vmnet-topology [data-id="vm:Bazzite"] .vn-port');
  const pb = await port.boundingBox();
  const tb = await (await page.$('#vmnet-topology [data-id="net:dmz"] .vn-box')).boundingBox();
  await page.mouse.move(pb.x + pb.width / 2, pb.y + pb.height / 2);
  await page.mouse.down();
  for (let i = 1; i <= 12; i++) {
    await page.mouse.move(pb.x + (tb.x + tb.width / 2 - pb.x) * i / 12, pb.y + (tb.y + tb.height / 2 - pb.y) * i / 12);
    await sleep(15);
  }
  await page.screenshot({ path: OUT + '/3-glisser.png' });
  await page.mouse.up();
  await page.waitForSelector('.vmnet-modal', { timeout: 3000 });
  const modalTitle = await page.$eval('.vmnet-modal-head span', e => e.textContent);
  ok(/Bazzite/.test(modalTitle) || /Relier/.test(modalTitle), 'dialogue de liaison : « ' + modalTitle + ' »');
  await page.screenshot({ path: OUT + '/4-dialogue-liaison.png' });
  await page.click('.vmnet-modal .vmnet-primary');
  await page.waitForSelector('.vmnet-modal', { hidden: true, timeout: 5000 });
  ok(apiCalls.includes('link_vm'), 'appel link_vm envoyé');
  const linked = await page.waitForFunction(n => document.querySelectorAll('#vmnet-topology .vn-edge').length === n + 1, { timeout: 8000 }, edges.length)
    .then(() => true, () => false);
  ok(linked, 'nouveau lien dessiné');

  // Création d'un réseau par le formulaire
  await page.click('#vmnet-topology .vmnet-toolbar .vmnet-primary');
  await page.waitForSelector('.vmnet-modal input[name="name"]');
  await page.type('.vmnet-modal input[name="name"]', 'jeux');
  await page.screenshot({ path: OUT + '/5-nouveau-reseau.png' });
  await page.click('.vmnet-modal .vmnet-primary');
  await page.waitForSelector('.vmnet-modal', { hidden: true, timeout: 5000 });
  ok(await page.waitForSelector('#vmnet-topology [data-id="net:jeux"]', { timeout: 8000 }).then(() => true, () => false), 'réseau « jeux » créé et affiché');
  await page.screenshot({ path: OUT + '/5b-apres-creation.png' });

  // Erreur côté serveur affichée proprement
  await page.click('#vmnet-topology .vmnet-toolbar .vmnet-primary');
  await page.waitForSelector('.vmnet-modal input[name="name"]');
  await page.type('.vmnet-modal input[name="name"]', 'doublon');
  await page.$eval('.vmnet-modal input[name="subnet"]', e => { e.value = '10.10.0.0/24'; e.dispatchEvent(new Event('input')); });
  await page.click('.vmnet-modal .vmnet-primary');
  const allText = () => (document.querySelector('.vmnet-toasts')?.innerText || '') + ' ' + (document.querySelector('.vmnet-form-error')?.innerText || '');
  await page.waitForFunction(f => /chevauche/.test(eval(f)()), { timeout: 8000 }, allText.toString()).catch(() => {});
  const errShown = await page.evaluate(allText);
  ok(/chevauche/.test(errShown), 'erreur serveur affichée : ' + (errShown.match(/[^\n]*chevauche[^\n]*/) || [errShown])[0].trim());
  ok(await page.$('.vmnet-modal input[name="name"]') !== null, 'le formulaire reste ouvert pour corriger');
  await page.screenshot({ path: OUT + '/6-erreur.png' });
  await page.keyboard.press('Escape');
  await sleep(300);

  // Onglet de gestion
  await page.click('#t2');
  await sleep(500);
  const manageText = await page.$eval('#vmnet-manage', e => e.innerText);
  ok(/lab/.test(manageText) && /Routeur DMZ/.test(manageText) && /jellyfin/.test(manageText), 'onglet Réseaux et routeurs rempli');
  await page.screenshot({ path: OUT + '/7-gestion.png', fullPage: true });

  // Retour à la topologie (onglet masqué puis réaffiché)
  await page.click('#t1');
  await sleep(400);
  const w = await page.$eval('#vmnet-topology svg', e => e.getBoundingClientRect().width);
  ok(w > 600, 'topologie redessinée après changement d’onglet (' + Math.round(w) + ' px)');

  // Thème sombre
  await page.goto(BASE + '?dark=1', { waitUntil: 'networkidle0' });
  await page.waitForSelector('#vmnet-topology .vn-node');
  await sleep(300);
  ok(await page.$eval('#vmnet-topology', e => e.classList.contains('vmnet-dark') || !!e.closest('.vmnet-dark')), 'thème sombre détecté');
  await page.screenshot({ path: OUT + '/8-topologie-sombre.png' });

  // Petite fenêtre
  await page.setViewport({ width: 900, height: 800 });
  await sleep(500);
  const overlap2 = await page.$$eval('#vmnet-topology .vn-node', els => {
    const r = els.map(e => e.getBoundingClientRect());
    let n = 0;
    for (let i = 0; i < r.length; i++) for (let j = i + 1; j < r.length; j++)
      if (r[i].left < r[j].right - 2 && r[j].left < r[i].right - 2 && r[i].top < r[j].bottom - 2 && r[j].top < r[i].bottom - 2) n++;
    return n;
  });
  ok(overlap2 === 0, 'fenêtre étroite : aucun chevauchement (' + overlap2 + ')');
  await page.screenshot({ path: OUT + '/9-etroit.png', fullPage: true });

  ok(errors.length === 0, 'aucune erreur JavaScript' + (errors.length ? ' :\n      ' + errors.join('\n      ') : ''));
  await browser.close();
  console.log(fails ? `\n${fails} échec(s)` : '\nInterface OK');
  process.exit(fails ? 1 : 0);
})().catch(e => { console.error(e); process.exit(2); });
