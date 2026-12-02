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
  for (const id of ['uplink', 'net:default', 'net:lab', 'net:iso', 'net:dmz', 'br:br0', 'br:br0.20', 'vm:Bazzite', 'vm:Windows 11', 'ct:jellyfin', 'ct:nginx', 'rt:r1', 'px', 'ct:homeassistant'])
    ok(ids.includes(id), 'nœud ' + id);
  const edges = await page.$$eval('#vmnet-topology .vn-edge', els => els.map(e => e.dataset.edge));
  console.log('    liens : ' + edges.length);
  ok(['e:px:f1', 'e:px:f2', 'e:px:f3'].every(e => edges.includes(e)), 'liens des frontends dessinés (proxy → jellyfin, HA, Windows 11)');
  const jsub = await page.$eval('#vmnet-topology [data-id="ct:jellyfin"] .vn-sub', e => e.textContent);
  ok(/^ports 8096/.test(jsub), 'ports affichés sous le conteneur : « ' + jsub + ' »');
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
  await page.$eval('#vmnet-topology [data-edge="e:rt:rt:r1>net:lab"] .vn-hit', el => el.dispatchEvent(new PointerEvent('pointerdown', { bubbles: true, button: 0 })));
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

  // Glisser le + du nœud Frontends vers une VM → formulaire pré-rempli
  {
    const pp = await (await page.$('#vmnet-topology [data-id="px"] .vn-port')).boundingBox();
    const vb = await (await page.$('#vmnet-topology [data-id="vm:Bazzite"] .vn-box')).boundingBox();
    await page.mouse.move(pp.x + pp.width / 2, pp.y + pp.height / 2);
    await page.mouse.down();
    for (let i = 1; i <= 12; i++) { await page.mouse.move(pp.x + (vb.x + vb.width / 2 - pp.x) * i / 12, pp.y + (vb.y + vb.height / 2 - pp.y) * i / 12); await sleep(15); }
    await page.mouse.up();
    await page.waitForSelector('.vmnet-modal select[name="target"]', { timeout: 3000 });
    const t = await page.$eval('.vmnet-modal select[name="target"]', e => e.value);
    ok(t === 'vm:Bazzite', 'glisser Frontends → Bazzite : formulaire de frontend vers la VM');
    await page.keyboard.press('Escape');
    await page.waitForSelector('.vmnet-modal', { hidden: true });
  }

  // Onglet Frontends
  await page.click('#t3');
  await sleep(400);
  const ftxt = await page.$eval('#vmnet-frontends', e => e.innerText);
  ok(/Jellyfin/.test(ftxt) && /http:\/\/192\.168\.3\.242:8097\//.test(ftxt) && /http:\/\/ha\.lan:8097\//.test(ftxt) && /192\.168\.3\.242:3389/.test(ftxt), 'onglet Frontends : règles et adresses');
  ok(/8096 ⇢ Unraid/.test(ftxt) && /8920/.test(ftxt), 'ports des conteneurs : 8096 publié, 8920 interne');
  await page.screenshot({ path: OUT + '/10-frontends.png', fullPage: true });
  const clickChip = (ct, port) => page.evaluate((ct, port) => {
    const row = [...document.querySelectorAll('#vmnet-frontends tr')].find(tr => tr.querySelector('.vmnet-port') && tr.querySelector('td strong')?.textContent === ct);
    [...row.querySelectorAll('.vmnet-port')].find(b => b.textContent.startsWith(port)).click();
  }, ct, port);
  const clickModalBtn = label => page.evaluate(label => [...document.querySelectorAll('.vmnet-modal .vmnet-btn')].find(b => b.textContent.startsWith(label)).click(), label);
  await clickChip('jellyfin', '8920');
  await page.waitForSelector('.vmnet-modal');
  ok(/Port interne/.test(await page.$eval('.vmnet-modal', e => e.innerText)), 'clic sur un port interne : fenêtre du port');
  await clickModalBtn('Créer un frontend');
  await page.waitForSelector('.vmnet-modal input[name="listen"]');
  const form = () => page.evaluate(() => {
    const q = n => document.querySelector('.vmnet-modal [name="' + n + '"]');
    return { target: q('target').value, port: q('target_port').value, listen: q('listen').value, name: q('name').value,
             preview: document.querySelector('.vmnet-preview').innerText, keepVisible: q('keep_path').closest('label').style.display !== 'none' };
  });
  let f = await form();
  ok(f.target === 'ct:jellyfin' && f.port === '8920' && f.name === 'jellyfin', 'clic sur le port 8920 : formulaire pré-rempli');
  ok(f.listen === '8920', 'port sur Unraid proposé : ' + f.listen);
  ok(!f.keepVisible, 'option « transmettre le chemin » cachée pour « / »');
  await page.$eval('.vmnet-modal input[name="path"]', e => { e.value = 'media'; e.dispatchEvent(new Event('input')); });
  await page.$eval('.vmnet-modal input[name="domain"]', e => { e.value = 'jelly.lan'; e.dispatchEvent(new Event('input')); });
  f = await form();
  ok(f.keepVisible && /http:\/\/jelly\.lan:8920\/media\//.test(f.preview), 'aperçu : ' + f.preview.replace(/\s+/g, ' '));
  await page.screenshot({ path: OUT + '/11-formulaire-frontend.png' });
  await page.click('.vmnet-modal .vmnet-primary');
  await page.waitForSelector('.vmnet-modal', { hidden: true, timeout: 8000 });
  ok(await page.waitForFunction(() => /jelly\.lan:8920\/media\//.test(document.querySelector('#vmnet-frontends').innerText), { timeout: 8000 }).then(() => true, () => false), 'frontend créé et listé');
  ok(apiCalls.includes('save_frontend'), 'appel save_frontend envoyé');

  // Port déjà pris : refus dans le formulaire
  await page.evaluate(() => [...document.querySelectorAll('#vmnet-frontends .vmnet-btn')].find(b => b.textContent === '+ Frontend').click());
  await page.waitForSelector('.vmnet-modal select[name="target"]');
  await page.select('.vmnet-modal select[name="target"]', 'ct:nginx');
  await page.$eval('.vmnet-modal input[name="listen"]', e => { e.value = '80'; e.dispatchEvent(new Event('input')); });
  await page.click('.vmnet-modal .vmnet-primary');
  await sleep(300);
  ok(/80 est déjà utilisé/.test(await page.$eval('.vmnet-modal .vmnet-form-error', e => e.textContent)), 'port 80 refusé dans le formulaire');
  await page.keyboard.press('Escape');
  await page.waitForSelector('.vmnet-modal', { hidden: true });

  // Retirer puis remettre la publication Docker d'un port (manuel)
  const chipText = (ct, port) => page.evaluate((ct, port) => {
    const row = [...document.querySelectorAll('#vmnet-frontends tr')].find(tr => tr.querySelector('.vmnet-port') && tr.querySelector('td strong')?.textContent === ct);
    return [...row.querySelectorAll('.vmnet-port')].find(b => b.textContent.startsWith(port)).textContent;
  }, ct, port);
  await clickChip('nginx', '80');
  await page.waitForSelector('.vmnet-modal');
  await page.screenshot({ path: OUT + '/13-port.png' });
  await clickModalBtn('Retirer la publication Docker');
  await page.waitForFunction(() => /ne sera plus publié/.test(document.querySelector('.vmnet-modal')?.innerText || ''), { timeout: 3000 });
  await clickModalBtn('Confirmer');
  ok(await page.waitForFunction(() => {
    const row = [...document.querySelectorAll('#vmnet-frontends tr')].find(tr => tr.querySelector('.vmnet-port') && tr.querySelector('td strong')?.textContent === 'nginx');
    return row && /80 ⇢ retiré/.test(row.innerText);
  }, { timeout: 10000 }).then(() => true, () => false), 'publication de nginx:80 retirée (« 80 ⇢ retiré »)');
  await clickChip('nginx', '80');
  await page.waitForSelector('.vmnet-modal');
  await clickModalBtn('Republier sur 8088');
  await page.waitForFunction(() => /de nouveau publié/.test(document.querySelector('.vmnet-modal')?.innerText || ''), { timeout: 3000 });
  await clickModalBtn('Confirmer');
  ok(await page.waitForFunction(() => {
    const row = [...document.querySelectorAll('#vmnet-frontends tr')].find(tr => tr.querySelector('.vmnet-port') && tr.querySelector('td strong')?.textContent === 'nginx');
    return row && /8088→80|80 ⇢ 8088/.test(row.innerText);
  }, { timeout: 10000 }).then(() => true, () => false), 'republié : ' + (await chipText('nginx', '80').catch(() => '?')));

  // Frontend qui reprend le port publié (option proposée), puis suppression avec republication
  await clickChip('jellyfin', '8096');
  await page.waitForSelector('.vmnet-modal');
  await clickModalBtn('Créer un frontend');
  await page.waitForSelector('.vmnet-modal input[name="unpublish"]');
  const unpubVisible = await page.$eval('.vmnet-modal input[name="unpublish"]', e => e.closest('label').style.display !== 'none');
  ok(unpubVisible, 'formulaire : option « Retirer la publication Docker » proposée pour 8096');
  ok(!(await page.$eval('.vmnet-modal input[name="unpublish"]', e => e.checked)), 'option décochée par défaut');
  await page.$eval('.vmnet-modal input[name="listen"]', e => { e.value = '8096'; e.dispatchEvent(new Event('input')); });
  await page.click('.vmnet-modal .vmnet-primary');
  await sleep(300);
  ok(/cochez « Retirer la publication Docker »/.test(await page.$eval('.vmnet-modal .vmnet-form-error', e => e.textContent)), 'port 8096 sans l’option : explication dans le formulaire');
  await page.click('.vmnet-modal input[name="unpublish"]');
  await page.$eval('.vmnet-modal input[name="name"]', e => { e.value = 'Jellyfin direct'; e.dispatchEvent(new Event('input')); });
  await page.screenshot({ path: OUT + '/14-frontend-depublier.png' });
  await page.click('.vmnet-modal .vmnet-primary');
  await page.waitForSelector('.vmnet-modal', { hidden: true, timeout: 10000 });
  ok(await page.waitForFunction(() => /Jellyfin direct[\s\S]*http:\/\/192\.168\.3\.242:8096\//.test(document.querySelector('#vmnet-frontends').innerText), { timeout: 8000 }).then(() => true, () => false),
    'frontend sur :8096, publication Docker retirée');
  ok(/8096 ⇢ retiré/.test(await chipText('jellyfin', '8096')), 'pastille : 8096 ⇢ retiré');
  await page.evaluate(() => {
    const row = [...document.querySelectorAll('#vmnet-frontends tr')].find(tr => tr.querySelector('td strong')?.textContent === 'Jellyfin direct');
    [...row.querySelectorAll('.vmnet-btn')].find(b => b.textContent === 'Supprimer').click();
  });
  await page.waitForSelector('.vmnet-modal input[name="republish"]');
  ok(await page.$eval('.vmnet-modal input[name="republish"]', e => !e.checked), 'suppression : republication proposée, décochée car « Jellyfin » (:8097) sert encore l’application');
  await page.click('.vmnet-modal input[name="republish"]');
  await page.screenshot({ path: OUT + '/15-suppression-republier.png' });
  await page.click('.vmnet-modal .vmnet-primary');
  await page.waitForSelector('.vmnet-modal', { hidden: true, timeout: 10000 });
  ok(await page.waitForFunction(() => {
    const row = [...document.querySelectorAll('#vmnet-frontends tr')].find(tr => tr.querySelector('.vmnet-port') && tr.querySelector('td strong')?.textContent === 'jellyfin');
    return row && /8096 ⇢ Unraid/.test(row.innerText);
  }, { timeout: 10000 }).then(() => true, () => false), 'frontend supprimé, 8096 republié');

  // Configuration nginx avancée invalide : refusée, message dans le formulaire
  await page.evaluate(() => [...document.querySelectorAll('#vmnet-frontends .vmnet-btn')].find(b => b.textContent.startsWith('nginx avancé')).click());
  await page.waitForSelector('.vmnet-modal textarea[name="custom_http"]');
  await page.type('.vmnet-modal textarea[name="custom_http"]', 'server {\n  listen 9001;\n  directive_inconnue;\n}');
  await page.type('.vmnet-modal input[name="extra_ports"]', '9001');
  await page.click('.vmnet-modal .vmnet-primary');
  ok(await page.waitForFunction(() => /nginx refuse/.test(document.querySelector('.vmnet-modal .vmnet-form-error')?.textContent || ''), { timeout: 8000 }).then(() => true, () => false),
    'nginx refuse la config avancée : message dans le formulaire');
  await page.screenshot({ path: OUT + '/12-nginx-avance.png' });
  await page.keyboard.press('Escape');
  await page.waitForSelector('.vmnet-modal', { hidden: true });

  // Onglet de gestion
  await page.click('#t2');
  await sleep(500);
  const manageText = await page.$eval('#vmnet-manage', e => e.innerText);
  ok(/lab/.test(manageText) && /Routeur DMZ/.test(manageText) && /jellyfin/.test(manageText), 'onglet Réseaux et routeurs rempli');
  await page.screenshot({ path: OUT + '/7-gestion.png', fullPage: true });

  // Cartes réseau des VM : ajout (VM sans emplacement libre → au prochain démarrage), changement de réseau
  const vmRowText = name => page.evaluate(name => [...document.querySelectorAll('#vmnet-manage tr')].find(tr => tr.querySelector('td strong')?.textContent === name)?.innerText || '', name);
  const vmRowClick = (name, label) => page.evaluate((name, label) => {
    const row = [...document.querySelectorAll('#vmnet-manage tr')].find(tr => tr.querySelector('td strong')?.textContent === name);
    [...row.querySelectorAll('button')].find(b => b.textContent === label).click();
  }, name, label);
  await vmRowClick('Bazzite', '+ Carte réseau');
  await page.waitForSelector('.vmnet-modal select[name="target"]');
  const modelLabel = await page.$eval('.vmnet-modal select[name="model"]', e => e.options[e.selectedIndex].textContent);
  ok(/Comme les autres cartes de la VM \(virtio\)/.test(modelLabel), 'modèle proposé : ' + modelLabel);
  await page.select('.vmnet-modal select[name="target"]', 'net:dmz');
  await page.screenshot({ path: OUT + '/16-carte-reseau.png' });
  await page.click('.vmnet-modal .vmnet-primary');
  await page.waitForSelector('.vmnet-modal', { hidden: true, timeout: 8000 });
  ok(await page.waitForFunction(() => /prochain démarrage/.test(document.querySelector('.vmnet-toasts')?.innerText || ''), { timeout: 8000 }).then(() => true, () => false),
    'VM sans emplacement libre : message « active au prochain démarrage »');
  ok(await page.waitForFunction(() => {
    const row = [...document.querySelectorAll('#vmnet-manage tr')].find(tr => tr.querySelector('td strong')?.textContent === 'Bazzite');
    return row && /dmz[^\n]*au prochain démarrage/.test(row.innerText);
  }, { timeout: 8000 }).then(() => true, () => false), 'nouvelle carte visible, marquée « au prochain démarrage »');
  await page.evaluate(() => {
    const row = [...document.querySelectorAll('#vmnet-manage tr')].find(tr => tr.querySelector('td strong')?.textContent === 'Windows 11');
    const card = [...row.querySelectorAll('.vmnet-iface')].find(d => /br0/.test(d.textContent));
    [...card.querySelectorAll('button')].find(b => b.textContent === 'changer de réseau').click();
  });
  await page.waitForSelector('.vmnet-modal select[name="target"]');
  await page.select('.vmnet-modal select[name="target"]', 'net:iso');
  await page.click('.vmnet-modal .vmnet-primary');
  await page.waitForSelector('.vmnet-modal', { hidden: true, timeout: 8000 });
  ok(await page.waitForFunction(() => {
    const row = [...document.querySelectorAll('#vmnet-manage tr')].find(tr => tr.querySelector('td strong')?.textContent === 'Windows 11');
    return row && /iso[^\n]*52:54:00:aa:bb:02/.test(row.innerText) && !/br0/.test(row.innerText);
  }, { timeout: 8000 }).then(() => true, () => false), 'Windows 11 (éteinte) : carte déplacée de br0 vers iso');
  await page.screenshot({ path: OUT + '/17-cartes-vm.png', fullPage: true });

  // Réseau local via Wi-Fi : proposé depuis « + Carte réseau », créé, puis carte ajoutée dessus
  await vmRowClick('Windows 11', '+ Carte réseau');
  await page.waitForSelector('.vmnet-modal select[name="target"]');
  const opts = await page.$$eval('.vmnet-modal select[name="target"] option', os => os.map(o => ({ v: o.value, t: o.textContent, d: o.disabled })));
  const br0 = opts.find(o => o.v === 'br:br0');
  ok(br0 && !br0.d && /pas de câble/.test(br0.t), 'br0 proposé (sans câble, choisissable) : « ' + (br0 || {}).t + ' »');
  const wl = opts.find(o => o.v === 'wifi:wlan0');
  ok(wl && !wl.d && /Wi-Fi direct/.test(wl.t), 'wlan0 proposé (Wi-Fi direct) : « ' + (wl || {}).t + ' »');
  const lab = opts.find(o => o.v === 'net:lab');
  ok(lab && /^lab \(virbr\d+\)/.test(lab.t), 'nom du pont libvirt affiché : « ' + (lab || {}).t + ' »');
  await page.select('.vmnet-modal select[name="target"]', 'br:br0');
  ok(await page.$$eval('.vmnet-modal .vmnet-warn-box', bs => bs.some(b => b.offsetParent && /pas de câble branché/.test(b.textContent))), 'br0 choisi : avertissement « pas de câble »');
  await page.select('.vmnet-modal select[name="target"]', '');
  ok(/Créer le réseau local via Wi-Fi/.test(await page.$eval('.vmnet-modal', e => e.innerText)), 'explication + bouton « Créer le réseau local via Wi-Fi »');
  await page.screenshot({ path: OUT + '/18-carte-reseau-wifi.png' });
  await clickModalBtn('Créer le réseau local via Wi-Fi');
  await page.waitForFunction(() => document.querySelector('.vmnet-modal select[name="mode"]')?.value === 'lan', { timeout: 3000 });
  const nf = await page.evaluate(() => ({ name: document.querySelector('.vmnet-modal input[name="name"]').value, subnet: document.querySelector('.vmnet-modal input[name="subnet"]').value,
    info: document.querySelector('.vmnet-modal .vmnet-info-box')?.innerText || '' }));
  ok(nf.subnet === '192.168.3.192/27' && nf.name === 'reseau-local', `réseau proposé : ${nf.name} ${nf.subnet}`);
  ok(/192\.168\.3\.193 à 192\.168\.3\.222/.test(nf.info) && /box ne distribue pas/.test(nf.info), 'avertissement : plage à exclure du DHCP de la box');
  await page.screenshot({ path: OUT + '/19-reseau-local-wifi.png' });
  await page.click('.vmnet-modal .vmnet-primary');
  await page.waitForFunction(() => document.querySelector('.vmnet-modal select[name="target"]')?.value === 'net:reseau-local', { timeout: 10000 });
  ok(true, 'réseau créé, retour à la carte réseau avec « reseau-local » choisi');
  await page.click('.vmnet-modal .vmnet-primary');
  await page.waitForSelector('.vmnet-modal', { hidden: true, timeout: 8000 });
  ok(await page.waitForFunction(() => {
    const row = [...document.querySelectorAll('#vmnet-manage tr')].find(tr => tr.querySelector('td strong')?.textContent === 'Windows 11');
    return row && /reseau-local/.test(row.innerText);
  }, { timeout: 8000 }).then(() => true, () => false), 'Windows 11 a une carte sur le réseau local');
  ok(/Réseau local \(Wi-Fi\)/.test(await page.$eval('#vmnet-manage', e => e.innerText)), 'type « Réseau local (Wi-Fi) » affiché');

  // Wi-Fi direct (wlan0, comme le formulaire VM d'Unraid) : IP fixe, puis réglages à faire dans la VM
  await vmRowClick('Windows 11', '+ Carte réseau');
  await page.waitForSelector('.vmnet-modal select[name="target"]');
  await page.select('.vmnet-modal select[name="target"]', 'wifi:wlan0');
  const wf = await page.evaluate(() => ({ ip: document.querySelector('.vmnet-modal input[name="wifi_ip"]').value,
    visible: !!document.querySelector('.vmnet-modal input[name="wifi_ip"]').offsetParent,
    fixed: !!document.querySelector('.vmnet-modal input[name="fixed"]')?.offsetParent,
    info: [...document.querySelectorAll('.vmnet-modal .vmnet-info-box')].filter(b => b.offsetParent).map(b => b.innerText).join(' ') }));
  ok(wf.visible && wf.ip === '192.168.3.50' && !wf.fixed, 'champ « IP fixe » proposé : ' + wf.ip);
  ok(/une seule VM allumée/.test(wf.info) && /192\.168\.3\.0\/24/.test(wf.info), 'explication du Wi-Fi direct');
  await page.screenshot({ path: OUT + '/20-wifi-direct.png' });
  await page.click('.vmnet-modal .vmnet-primary');
  await page.waitForFunction(() => /Réglages réseau à faire/.test(document.querySelector('.vmnet-modal-head')?.textContent || ''), { timeout: 8000 });
  const sm = await page.$eval('.vmnet-modal', e => e.innerText);
  ok(/192\.168\.3\.50/.test(sm) && /255\.255\.255\.0/.test(sm) && /192\.168\.3\.1\b/.test(sm) && /nmcli/.test(sm), 'réglages à faire dans la VM affichés');
  await page.screenshot({ path: OUT + '/21-wifi-direct-reglages.png' });
  await clickModalBtn('Fermer');
  await page.waitForSelector('.vmnet-modal', { hidden: true, timeout: 3000 });
  ok(await page.waitForFunction(() => {
    const row = [...document.querySelectorAll('#vmnet-manage tr')].find(tr => tr.querySelector('td strong')?.textContent === 'Windows 11');
    return row && /wlan0 \(Wi-Fi direct\)[^\n]*192\.168\.3\.50/.test(row.innerText) && /changer l’IP/.test(row.innerText);
  }, { timeout: 8000 }).then(() => true, () => false), 'Windows 11 : carte « wlan0 (Wi-Fi direct) », IP 192.168.3.50');
  await page.screenshot({ path: OUT + '/22-gestion-wifi-direct.png', fullPage: true });

  // Retour à la topologie (onglet masqué puis réaffiché)
  await page.click('#t1');
  await sleep(400);
  const w = await page.$eval('#vmnet-topology svg', e => e.getBoundingClientRect().width);
  ok(w > 600, 'topologie redessinée après changement d’onglet (' + Math.round(w) + ' px)');
  const wedge = await page.evaluate(() => {
    const g = [...document.querySelectorAll('#vmnet-topology [data-edge]')].find(e => e.dataset.edge.startsWith('e:vm:vm:Windows 11>a4:c3:f0'));
    return g ? g.textContent : null;
  });
  ok(wedge !== null && /Wi-Fi direct/.test(wedge), 'topologie : lien Windows 11 → LAN / Internet « ' + wedge + ' »');
  await page.screenshot({ path: OUT + '/23-topologie-wifi-direct.png' });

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
