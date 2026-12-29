'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs/promises');
const os = require('node:os');
const path = require('node:path');
const net = require('node:net');
const tls = require('node:tls');
const { spawn, execFileSync } = require('node:child_process');

const syntheticSecret = 'synthetic smtp#secret=2027 ';
const commands = [];
const port = { SMTPS: 38465, TLS: 38587, NONE: 38025 };
const base = 'http://127.0.0.1:38047';
const sleep = ms => new Promise(resolve => setTimeout(resolve, ms));
const listen = (server, port) => new Promise((resolve, reject) => {
  server.once('error', reject);
  server.listen(port, '127.0.0.1', resolve);
});

function fixture(socket, mode, context, encrypted = false) {
  let buffer = '', message = null, awaitingPlain = false;
  socket.setTimeout(3000, () => socket.destroy());
  socket.on('error', () => socket.destroy());
  const onData = chunk => {
    buffer += chunk;
    while (buffer.includes('\r\n')) {
      const end = buffer.indexOf('\r\n');
      const line = buffer.slice(0, end);
      buffer = buffer.slice(end + 2);
      if (message !== null) {
        if (line === '.') {
          assert.match(message, /Luna2/);
          commands.push({mode, verb:'BODY', encrypted});
          message = null;
          socket.write('250 accepted by local fixture\r\n');
        } else message += line + '\r\n';
        continue;
      }
      const verb = line.split(' ')[0];
      if (awaitingPlain) {
        awaitingPlain = false;
        const received = Buffer.from(line,'base64').toString('utf8');
        if (received === '\0synthetic-user\0' + syntheticSecret) {
          commands.push({mode, verb:'AUTH_OK', encrypted});
          socket.write('235 authenticated\r\n');
        } else socket.write('535 credentials refused DO_NOT_LEAK_SMTP_REPLY\r\n');
        continue;
      }
      commands.push({mode, verb, encrypted});
      if (verb === 'EHLO') {
        // Even NONE advertises STARTTLS to ensure PHPMailer's opportunistic TLS is disabled.
        socket.write('250-local.test\r\n' + (!encrypted ? '250-STARTTLS\r\n' : '') + '250 AUTH PLAIN\r\n');
      } else if (verb === 'STARTTLS' && !encrypted && mode === 'TLS') {
        socket.removeListener('data', onData);
        socket.write('220 Begin TLS\r\n');
        const secured = new tls.TLSSocket(socket, {isServer:true, secureContext:context});
        fixture(secured, mode, context, true);
        return;
      } else if (verb === 'AUTH') {
        awaitingPlain = true;
        socket.write('334 \r\n');
      } else if (verb === 'DATA') { message = ''; socket.write('354 send data\r\n'); }
      else if (verb === 'QUIT') socket.end('221 bye\r\n');
      else socket.write('250 OK\r\n');
    }
  };
  socket.on('data', onData);
  if (!encrypted || mode === 'SMTPS') socket.write('220 loopback SMTP\r\n');
}

async function main() {
  assert.equal(process.env.DB_HOST, '127.0.0.1');
  assert.equal(process.env.DB_PORT, '33339');
  assert.match(process.env.DB_DATABASE || '', /^commercial_lab_[a-f0-9]{12}$/);
  const php = process.env.LUNA_SMTP_LAB_PHP || 'php';
  const ini = process.env.LUNA_SMTP_LAB_EXT ? ['-n','-d','extension_dir='+process.env.LUNA_SMTP_LAB_EXT,
    ...['openssl','pdo_mysql','mbstring','fileinfo','gd'].flatMap(x=>['-d','extension='+x])] : [];
  const dir = await fs.mkdtemp(path.join(os.tmpdir(), 'luna-smtp-modes-'));
  execFileSync(php, [...ini,'tests/lab/fixtures/smtp-lab-cert.php',dir], {stdio:'inherit'});
  const envFile = path.join(dir,'lab.env');
  await fs.writeFile(envFile, `LUNA_SMTP_PASSWORD="${syntheticSecret}"\nLUNA_SMTP_BAD_PASSWORD="wrong-synthetic"\n`);
  const certPath = path.join(dir,'tls-cert.pem');
  const keyPath = path.join(dir,'tls-key.pem');
  const tlsOptions = {cert: await fs.readFile(certPath), key: await fs.readFile(keyPath)};
  const context = tls.createSecureContext(tlsOptions);
  const servers = {
    SMTPS: tls.createServer(tlsOptions, socket => fixture(socket, 'SMTPS', context, true)),
    TLS: net.createServer(socket => fixture(socket, 'TLS', context)),
    NONE: net.createServer(socket => fixture(socket, 'NONE', context)),
  };
  const env = {...process.env,LUNA_SMTP_LAB_ENV:envFile, SESSION_NAME:'luna_smtp_lab',LUNA_AUTHORIZATION_ENFORCEMENT:'enforce'};
  delete env.LUNA_SMTP_PASSWORD;
  delete env.LUNA_SMTP_BAD_PASSWORD;
  const phpServer = spawn(php,[...ini, '-d','openssl.cafile='+certPath,'-S','127.0.0.1:38047',
    '-t','public','tests/lab/fixtures/smtp-http-router.php'],{env,stdio:['ignore','ignore','pipe'],windowsHide:true});
  let stderr = '';
  phpServer.stderr.on('data', chunk => { stderr += chunk; });
  let cookie = '';
  const request = async (route, data = undefined) => {
    const r = await fetch(base + route, {
      redirect:'manual', headers:{cookie}, method: data === undefined ? 'GET' : 'POST',
      body: data === undefined ? undefined : new URLSearchParams(data),
    });
    const updated = r.headers.getSetCookie().find(c => c.startsWith('luna_smtp_lab='));
    if (updated) cookie = updated.split(';',1)[0];
    return { status:r.status, body:await r.text() };
  };
  const screen = () => request('/operations/communications');
  const csrf = page => page.body.match(/name="_token" value="([^"]+)"/)?.[1];
  try {
    for (const [mode,server] of Object.entries(servers)) await listen(server,port[mode]);
    let login;
    for (let i=0;i<50 && !login;i++) {
      try { login = await request('/login'); } catch { await sleep(100); }
    }
    assert.ok(login && csrf(login), 'login and CSRF available');
    assert.equal((await request('/login',{_token:csrf(login),email:'commercial-lab@example.invalid',password:'LaboratorioSoloLoopback2027!'})).status,302);
    const settings = {transport:'SMTP', host:'127.0.0.1', from_email:'mittente@example.invalid',
      from_name:'SMTP Lab', username:'synthetic-user', max_attempts:5};
    const save = async (mode, reference='ENV:LUNA_SMTP_PASSWORD') => {
      const page = await screen();
      assert.equal((await request('/operations/communications/settings',{...settings,_token:csrf(page),
        port:port[mode],encryption:mode,secret_reference:reference})).status,302);
      const saved = await screen();
      assert.match(saved.body,/Configurazione e-mail aggiornata/);
      assert.match(saved.body,new RegExp('<option value="'+mode+'"\\s+selected'));
      return saved;
    };
    const test = async page => {
      assert.equal((await request('/operations/communications/smtp-test',{_token:csrf(page),recipient:'ricevente@example.invalid'})).status,302);
      return screen();
    };
    for (const mode of ['SMTPS','TLS','NONE']) {
      const saved = await save(mode);
      assert.match(saved.body,/SSL\/TLS implicito.*STARTTLS.*Nessuna cifratura/s);
      assert.match(saved.body,/Invia e-mail di prova/);
      const result = await test(saved);
      assert.ok(/E-mail di prova accettata dal server SMTP/.test(result.body),
        mode + ': ' + (result.body.match(/(?:Autenticazione SMTP rifiutata|Connessione [^<]+|Il server SMTP ha rifiutato[^<]+|Invio e-mail non riuscito[^<]+)/)?.[0] || 'unexpected response'));
      assert.match(result.body,/Nessun elemento da visualizzare/);
      const sent = commands.filter(entry=>entry.mode===mode);
      assert.equal(sent.filter(entry=>entry.verb==='BODY').length,1);
      assert.equal(sent.find(entry=>entry.verb==='AUTH_OK')?.encrypted,mode!=='NONE');
      assert.equal(sent.filter(entry=>entry.verb==='STARTTLS').length,mode==='TLS' ? 1 : 0);
      assert.equal(sent[0].encrypted,mode==='SMTPS');
      console.log('PASS ' + mode + ': persisted choice, expected TLS handshake, ENV authentication, immediate test without queue');
    }
    let saved = await save('SMTPS','ENV:LUNA_SMTP_MISSING_LAB_PASSWORD');
    const before = commands.length;
    assert.match((await test(saved)).body,/Segreto non disponibile/);
    assert.equal(commands.length,before);
    saved = await save('SMTPS','ENV:LUNA_SMTP_BAD_PASSWORD');
    const error = await test(saved);
    assert.match(error.body,/Autenticazione SMTP rifiutata/);
    assert.doesNotMatch(error.body,/DO_NOT_LEAK_SMTP_REPLY|wrong-synthetic/);
    assert.equal((await request('/operations/communications/smtp-test',{_token:'invalid',recipient:'ricevente@example.invalid'})).status,419);
    assert.doesNotMatch(stderr,/DO_NOT_LEAK_SMTP_REPLY|wrong-synthetic|synthetic smtp/);
    console.log('PASS missing ENV, safe 535 diagnosis, no secret in HTML or server log, CSRF');
    const queued = await screen();
    assert.equal((await request('/operations/communications/queue',{_token:csrf(queued),
      recipient:'ricevente@example.invalid',subject:'Luna2 — prova coda',html_body:'<p>Luna2: fixture locale</p>'})).status,302);
    const processPage = await screen();
    assert.equal((await request('/operations/communications/process',{_token:csrf(processPage)})).status,302);
    const retry = await screen();
    assert.match(retry.body,/0 inviate, 1 non riuscite/);
    assert.match(retry.body,/Autenticazione SMTP rifiutata/);
    assert.doesNotMatch(retry.body + stderr,/DO_NOT_LEAK_SMTP_REPLY|wrong-synthetic|synthetic smtp/);
    console.log('PASS existing queue retries on 535 with redacted history');
  } finally {
    phpServer.kill();
    for (const server of Object.values(servers)) server.close();
  }
}
main().catch(error => { console.error(error.message.slice(0,300)); process.exitCode = 1; });
