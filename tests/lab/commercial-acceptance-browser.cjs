'use strict';
// Use only with commercial-acceptance-seed.php and the loopback PHP server.
const assert = require('node:assert/strict');
const fs = require('node:fs/promises');
const path = require('node:path');
const os = require('node:os');
const http = require('node:http');
const net = require('node:net');
const { spawn } = require('node:child_process');
const { createHash } = require('node:crypto');
const origin = 'http://127.0.0.1:38037';
const out = process.argv[2];
const edge = process.env.LUNA_EDGE || 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe';
const sleep = ms => new Promise(resolve => setTimeout(resolve, ms));
const attempts = [];
const byHash = new Map();
const mail = [];
const listen = (server, port) => new Promise((resolve, reject) => {
  server.once('error', reject);
  server.listen(port, '127.0.0.1', resolve);
});
const gateway = http.createServer(async (req, res) => {
  res.setHeader('content-type', 'application/json');
  if (req.method === 'POST' && req.url === '/v1/einvoices/outbound') {
    let data = '';
    for await (const chunk of req) data += chunk;
    const request = JSON.parse(data);
    const xml = Buffer.from(request.content_base64, 'base64');
    const hash = createHash('sha256').update(xml).digest('hex');
    attempts.push({ filename: request.filename, hash, recipient: request.recipient_type });
    const number = xml.toString().match(/<Numero>([^<]+)<\/Numero>/)?.[1];
    if (!number || request.recipient_type !== 'PRIVATE' || !/^IT\d{11}_[A-Z0-9]{1,5}\.xml$/.test(request.filename)) {
      res.statusCode = 400;
      return res.end(JSON.stringify({message: 'Fixture non conforme'}));
    }
    if (!byHash.has(hash)) {
      const id = 'sim-' + (byHash.size + 1);
      byHash.set(hash, { id, status: byHash.size === 0 ? 'REJECTED_BY_SDI' : 'ACCEPTED_BY_SDI', sdi_id: 'SIM-' + id });
      await fs.writeFile(path.join(out, id + '.xml'), xml);
    }
    if (attempts.length === 1) {
      res.statusCode = 503;
      return res.end(JSON.stringify({message:'Errore temporaneo simulato dopo presa in carico'}));
    }
    const remote = byHash.get(hash);
    if (remote.status === 'REJECTED_BY_SDI') remote.sdi_error = '00001 · scarto simulato, non emesso da SdI';
    return res.end(JSON.stringify({transmission: remote}));
  }
  const remote = [...byHash.values()].find(record => req.url === '/v1/einvoices/outbound/' + record.id);
  if (req.method === 'GET' && req.url.startsWith('/v1/einvoices?')) {
    return res.end(JSON.stringify({notifications: []}));
  }
  if (req.method === 'GET' && remote) {
    if (remote.status === 'ACCEPTED_BY_SDI') remote.status = 'DELIVERED';
    return res.end(JSON.stringify({document: remote}));
  }
  res.statusCode = 404;
  res.end('{}');
});
const smtp = net.createServer(socket => {
  let buffer = '', message = null;
  socket.write('220 local synthetic SMTP\r\n');
  socket.on('data', chunk => {
    buffer += chunk;
    while (buffer.includes('\r\n')) {
      const index = buffer.indexOf('\r\n');
      const line = buffer.slice(0, index);
      buffer = buffer.slice(index + 2);
      if (message !== null) {
        if (line === '.') { mail.push(message); message = null; socket.write('250 captured locally\r\n'); }
        else message += line + '\r\n';
      } else if (line === 'DATA') { message = ''; socket.write('354 send data\r\n'); }
      else if (line === 'QUIT') socket.end('221 bye\r\n');
      else socket.write('250 OK\r\n');
    }
  });
});

async function main() {
  assert.ok(out, 'specify the synthetic evidence directory');
  await fs.mkdir(out, {recursive: true});
  await listen(gateway, 38038);
  await listen(smtp, 38039);
  const profile = await fs.mkdtemp(path.join(os.tmpdir(), 'luna-commercial-browser-'));
  const browser = spawn(edge, ['--headless=new','--disable-background-networking','--no-first-run',
    '--remote-debugging-port=0', '--user-data-dir=' + profile, 'about:blank'], {stdio:'ignore', windowsHide:true});
  let socket;
  try {
    let endpoint;
    for (let i=0; i<80 && !endpoint; i++) {
      try { endpoint = Number((await fs.readFile(path.join(profile,'DevToolsActivePort'),'utf8')).split('\n')[0]); }
      catch { await sleep(100); }
    }
    assert.ok(endpoint, 'headless browser ready');
    const tabs = await (await fetch('http://127.0.0.1:' + endpoint + '/json/list')).json();
    socket = new WebSocket(tabs.find(tab => tab.type === 'page').webSocketDebuggerUrl);
    await new Promise((resolve,reject) => { socket.onopen=resolve; socket.onerror=reject; });
    let next=0;
    const pending = new Map();
    socket.onmessage = event => {
      const message = JSON.parse(event.data), waiter = pending.get(message.id);
      if (waiter) { pending.delete(message.id); waiter(message); }
    };
    const cdp = (method,params={}) => new Promise((resolve,reject) => {
      const id=++next;
      const timer=setTimeout(()=>{pending.delete(id); reject(new Error('Browser timeout: '+method));},4000);
      pending.set(id,message=>{clearTimeout(timer); message.error ? reject(new Error(message.error.message)) : resolve(message.result);});
      socket.send(JSON.stringify({id,method,params}));
    });
    const evaluate = async expression => {
      const result = await cdp('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true});
      if (result.exceptionDetails) throw new Error(result.exceptionDetails.exception?.description || 'Browser evaluation failed');
      return result.result.value;
    };
    const q = JSON.stringify;
    const wait = async (condition, label) => {
      for (let i=0;i<80;i++) {
        try { if (await evaluate(condition)) return; } catch {}
        await sleep(100);
      }
      throw new Error(label + ': ' + await evaluate('location.pathname + " " + document.body.innerText.slice(0,800)'));
    };
    const goto = async (route, selector) => {
      await cdp('Page.navigate',{url:origin+route});
      await wait('location.pathname === '+q(route.split('?')[0])+' && !!document.querySelector('+q(selector)+')',route);
    };
    const set = (selector,value) => evaluate(`(() => {const e=document.querySelector(${q(selector)});
      if(!e) throw Error(${q(selector)}); e.value=${q(value)}; e.dispatchEvent(new Event('input',{bubbles:true}));
      e.dispatchEvent(new Event('change',{bubbles:true}));})()`);
    const click = selector => evaluate(`(() => {const e=document.querySelector(${q(selector)}); if(!e) throw Error(${q(selector)}); e.click();})()`);
    const content = async expected => wait('document.body.innerText.includes('+q(expected)+')',expected);
    const route = () => evaluate('location.pathname');
    const form = 'form[data-document-form]';
    const submit = s => evaluate(`(() => {const f=document.querySelector(${q(s)});
      const invalid=[...f.querySelectorAll(':invalid')].map(e=>[e.name,e.validationMessage,e.value]);
      if(invalid.length)throw Error(JSON.stringify(invalid)); f.requestSubmit();
      document.querySelector('dialog[data-action-confirm][open] [value="confirm"]')?.click();})()`);
    const has = (selector) => evaluate('!!document.querySelector('+q(selector)+')');
    const created = async type => {
      await wait(`/^\\/documents\\/${type}\\/\\d+$/.test(location.pathname) && !!document.querySelector('.document-head')`,type);
      return route();
    };
    const download = async (suffix,name) => {
      const bytes = await evaluate(`(async()=>{const a=document.querySelector(${q('a[href$="/'+suffix+'"]')});
        if(!a)throw Error('Missing download'); const r=await fetch(a.href); if(!r.ok)throw Error(r.status);
        const b=new Uint8Array(await r.arrayBuffer()); return btoa(Array.from(b,x=>String.fromCharCode(x)).join(''));})()`);
      const buffer=Buffer.from(bytes,'base64');
      assert.ok(buffer.length>0);
      if(suffix==='pdf') assert.equal(buffer.subarray(0,4).toString(),'%PDF');
      await fs.writeFile(path.join(out,name),buffer);
      return buffer;
    };
    const create = async (type,date,payment) => {
      await goto('/documents/'+type+'/create','[data-lines] tr');
      const customer = await evaluate('Array.from(document.querySelectorAll("[name=counterparty_id] option")).find(x=>x.text.includes("CLI-LAB")).value');
      await set('[name=counterparty_id]',customer);
      await set('[name=document_date]',date);
      const product = await evaluate('Array.from(document.querySelectorAll("[data-lines] [data-product-select] option")).find(x=>x.text.includes("SERV-LAB")).value');
      await set('[data-lines] [data-product-select]',product);
      const article = await evaluate(`JSON.parse(document.querySelector('[data-vat-article-catalog]').textContent)
        .find(a => a.rate === 22 && !a.nature && !a.vat_regime)?.code ||
        JSON.parse(document.querySelector('[data-vat-article-catalog]').textContent).find(a => a.rate === 22 && !a.nature).code`);
      await set('[data-lines] [data-field=vat_code]',article);
      await set('[data-lines] [data-field=description]','Consulenza sintetica collaudo');
      await set('[data-lines] [data-field=quantity]','2');
      await set('[data-lines] [data-field=discount_percent]','10');
      if (payment) {
        await set('[name=due_date]',payment.dueDate);
        await set('[name=payment_method_code]',payment.method);
      }
      await submit(form);
      return created(type);
    };
    const convert = async (target,type) => {
      await set('[name=target_type]',target);
      await set('form[action$="/convert-preview"] [name=document_date]','2027-01-03');
      await submit('form[action$="/convert-preview"]');
      await wait('!!document.querySelector("form[action$=\'/convert-confirm\']")','conversion preview');
      const replay = await evaluate('JSON.stringify([document.querySelector("form[action$=\'/convert-confirm\']").action,[...new FormData(document.querySelector("form[action$=\'/convert-confirm\']"))]])');
      await submit('form[action$="/convert-confirm"]');
      const result=await created(type);
      const replayPath=await evaluate(`(async()=>{const [url,fields]=JSON.parse(${q(replay)});return new URL((await fetch(url,{method:'POST',body:new URLSearchParams(fields)})).url).pathname;})()`);
      assert.equal(replayPath,result,'confirmation replay returns the same draft');
      return result;
    };
    await goto('/login','[name=email]');
    await set('[name=email]','commercial-lab@example.invalid');
    await set('[name=password]','LaboratorioSoloLoopback2027!');
    await submit('form[action="/login"]');
    await wait('location.pathname !== "/login"','authenticated');
    await create('quotes','2026-12-31');
    await content('PREV-2026-0001');
    const quote = await create('quotes','2027-01-02');
    await content('PREV-2027-0001');
    await content('219,60');
    await download('pdf','preventivo-prima.pdf');
    await click('a[href$="/edit"]');
    await wait('location.pathname.endsWith("/edit") && !!document.querySelector("[data-lines] tr")','quote editor');
    assert.equal(await evaluate('document.querySelector("[data-lines] [data-field=description]").value'),'Consulenza sintetica collaudo');
    assert.ok(await evaluate('document.querySelector("[data-lines] [data-product-select]").value'));
    await set('[data-lines] [data-field=description]','Consulenza sintetica revisionata');
    await set('[data-lines] [data-field=quantity]','3');
    await set('[data-lines] [data-field=unit_price]','120');
    await set('[data-lines] [data-field=discount_percent]','5');
    await submit(form);
    assert.equal(await created('quotes'),quote);
    await content('417,24');
    await download('pdf','preventivo-2027.pdf');
    console.log('PASS preventivo: anagrafiche, modifica, totali, anno e PDF');
    await convert('SALES_ORDER','orders');
    const invoice = await convert('SALES_INVOICE','invoices');
    await content('417,24');
    await content('Consulenza sintetica revisionata');
    await content('FT-2027-0001');
    await download('pdf','fattura-2027.pdf');
    const xml = (await download('xml','fattura-2027.xml')).toString();
    for (const fragment of ['<Data>2027-01-03</Data>','<PrezzoTotale>342.00</PrezzoTotale>',
      '<Imposta>75.24</Imposta>','<ImportoPagamento>417.24</ImportoPagamento>','<ModalitaPagamento>MP05</ModalitaPagamento>',
      '<IBAN>IT60X0542811101000000123456</IBAN>','<RegimeFiscale>RF01</RegimeFiscale>']) assert.ok(xml.includes(fragment),fragment);
    console.log('PASS doppia conversione con replay, quadratura e dati fiscali nel PDF/XML');
    const direct = await create('invoices','2027-01-04',{dueDate:'2027-02-15',method:'MP12'});
    await content('FT-2027-0002');
    assert.notEqual(direct,invoice);
    await set('[name=number]','FPR 1/27');
    await click('[name=continue_fpr]');
    await submit('form[action$="/number"]');
    await content('FPR 1/27');
    const directXml=(await download('xml','fattura-diretta-riba-2027.xml')).toString();
    assert.ok(directXml.includes('<DataScadenzaPagamento>2027-02-15</DataScadenzaPagamento>'));
    assert.match(directXml,/<IBAN>[^<]+<\/IBAN>\s+<ABI>05428<\/ABI>\s+<CAB>11101<\/CAB>/);
    await create('invoices','2027-01-05');
    await content('FPR 2/27');
    console.log('PASS fattura diretta e progressione serie FPR 2027');
    await goto(invoice,'form[action$="/status"]');
    await set('[name=status]','ISSUED');
    await submit('form[action$="/status"]');
    await wait('!!document.querySelector("form[action$=\'/sdi-send\']")','invoice issued');
    await submit('form[action$="/sdi-send"]');
    await content('Errore temporaneo simulato');
    await submit('form[action$="/sdi-send"]');
    await content('Scartato da SdI');
    await content('00001');
    assert.deepEqual(attempts[0],attempts[1],'retry uses same filename and XML');
    await submit('form[action$="/sdi-send"]');
    await content('Preso in carico');
    assert.notEqual(attempts[2].filename, attempts[1].filename);
    await submit('form[action$="/sdi-sync"]');
    await content('Consegnato');
    assert.ok(!(await has('form[action$="/sdi-send"]')));
    await evaluate(`(async()=>{const f=document.querySelector('form[action$="/sdi-sync"]'); const token=f.querySelector('[name=_token]').value;
      await fetch(location.pathname+'/sdi-send',{method:'POST',body:new URLSearchParams({_token:token})});})()`);
    assert.equal(attempts.length,3);
    assert.equal(byHash.size,2);
    await evaluate(`(async()=>{const f=document.querySelector('form[action$="/sdi-sync"]');const token=f.querySelector('[name=_token]').value;
      await fetch(location.pathname+'/status',{method:'POST',body:new URLSearchParams({_token:token,status:'DRAFT'}),redirect:'manual'});location.reload();})()`);
    await content('non può tornare in bozza');
    assert.ok(!(await has('form[action$="/number"]')));
    await download('pdf','fattura-2027.pdf');
    await fs.writeFile(path.join(out,'esito-simulatore.json'),JSON.stringify({environment:'LOOPBACK SIMULATION ONLY',attempts,transmissions:[...byHash.values()]},null,2));
    console.log('PASS simulatore: 503 dopo presa in carico, retry identico, scarto visibile, nuovo progressivo, consegna e blocco bozza');
    await goto('/operations/communications','form[action$="/settings"]');
    await set('[name=transport]','SMTP');
    await set('[name=host]','127.0.0.1');
    await set('[name=port]','38039');
    await set('[name=encryption]','NONE');
    await set('[name=from_email]','mittente@example.invalid');
    await set('[name=from_name]','Collaudo locale');
    await submit('form[action$="/settings"]');
    await content('Configurazione e-mail aggiornata');
    await set('[name=document_id]',quote.split('/').pop());
    await set('[name=recipient]','cliente@example.invalid');
    await set('[name=subject]','Preventivo di collaudo');
    await set('[name=html_body]','<p>Allegato sintetico.</p>');
    await submit('form[action$="/queue"]');
    await content('E-mail aggiunta alla coda');
    await submit('form[action$="/process"]');
    await content('1 inviate');
    assert.equal(mail.length,1);
    assert.match(mail[0],/application\/pdf/i);
    assert.match(mail[0],/PREV-2027-0001\.pdf/i);
    console.log('PASS e-mail con preventivo PDF catturata dal solo server SMTP locale');
  } finally {
    socket?.close();
    browser.kill();
  }
}
main().catch(error=>{console.error(error);process.exitCode=1;}).finally(()=>{gateway.close();smtp.close();});
