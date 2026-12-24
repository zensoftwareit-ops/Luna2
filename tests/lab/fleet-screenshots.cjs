'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs/promises');
const os = require('node:os');
const path = require('node:path');
const { spawn } = require('node:child_process');

const origin=process.env.FLEET_HTTP_ORIGIN;
const output=process.env.LUNA_FLEET_SCREENSHOTS;
const [name,value]=(process.env.FLEET_BROWSER_COOKIE || '').split('=');
assert.match(origin || '',/^http:\/\/127\.0\.0\.1:\d+$/);
assert.ok(output && name && value);
const delay=(ms)=>new Promise(resolve=>setTimeout(resolve,ms));
async function until(get) {
  for(let i=0;i<80;i++){ try{ const item=await get(); if(item) return item; }catch{} await delay(100); }
  throw new Error('Loopback browser did not become ready.');
}
(async()=>{
  const profile=await fs.mkdtemp(path.join(os.tmpdir(),'luna-fleet-browser-'));
  const edge=process.env.LUNA_EDGE || 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe';
  const browser=spawn(edge,['--headless=new','--remote-debugging-port=0','--remote-debugging-address=127.0.0.1',
    '--disable-background-networking','--disable-sync','--no-first-run','--disable-default-apps','--no-proxy-server',
    '--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE 127.0.0.1',
    '--user-data-dir='+profile,'about:blank'],{stdio:'ignore',windowsHide:true});
  let ws;
  try{
    const port=(await until(async()=>await fs.readFile(path.join(profile,'DevToolsActivePort'),'utf8'))).split(/\r?\n/)[0];
    const target=await until(async()=>{
      const tabs=await (await fetch('http://127.0.0.1:'+port+'/json/list')).json();
      return tabs.find(x=>x.type==='page');
    });
    ws=new WebSocket(target.webSocketDebuggerUrl);
    await new Promise((ok,fail)=>{ws.addEventListener('open',ok,{once:true});ws.addEventListener('error',fail,{once:true});});
    let serial=0;
    const pending=new Map();
    const issue=(method,params={})=>new Promise((resolve,reject)=>{
      const id=++serial;
      const timer=setTimeout(()=>{pending.delete(id);reject(Error('CDP timeout: '+method));},6000);
      pending.set(id,msg=>{clearTimeout(timer);msg.error?reject(Error(msg.error.message)):resolve(msg.result);});
      ws.send(JSON.stringify({id,method,params}));
    });
    ws.addEventListener('message',({data})=>{
      const msg=JSON.parse(data);
      if(msg.id && pending.has(msg.id)){const cb=pending.get(msg.id);pending.delete(msg.id);cb(msg);return;}
      if(msg.method==='Fetch.requestPaused'){
        const {requestId,request}=msg.params;
        const local=request.url.startsWith(origin+'/') || request.url.startsWith('data:');
        issue(local?'Fetch.continueRequest':'Fetch.failRequest',local?{requestId}:{requestId,errorReason:'BlockedByClient'}).catch(()=>{});
      }
    });
    await issue('Page.enable'); await issue('Network.enable');
    await issue('Fetch.enable',{patterns:[{urlPattern:'*'}]});
    await issue('Network.setCookie',{url:origin,name,value});
    const errors=[];
    ws.addEventListener('message',({data})=>{
      const m=JSON.parse(data);if(m.method==='Runtime.exceptionThrown') errors.push(m.params.exceptionDetails.text);
    });
    await issue('Runtime.enable');
    async function snap(file,url,title,width=1400,height=1000,setup=''){
      await issue('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});
      await issue('Page.navigate',{url:origin+url});
      const evaluate=async(expression)=>(await issue('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true})).result.value;
      await until(async()=>await evaluate('document.readyState==="complete" && location.pathname==='+JSON.stringify(new URL(url,origin).pathname)
        +' && document.querySelector("h1")?.textContent.includes('+JSON.stringify(title)+')'));
      await evaluate(`(async()=>{await document.fonts.ready; document.querySelector('[data-release-dialog][open]')?.close(); ${setup} })()`);
      const layout=await evaluate('({width:innerWidth, scroll:document.documentElement.scrollWidth})');
      assert.ok(layout.scroll<=layout.width+1, file+' layout overflows: '+JSON.stringify(layout));
      const shot=await issue('Page.captureScreenshot',{format:'png',captureBeyondViewport:false,fromSurface:true});
      await fs.writeFile(path.join(output,file+'.png'),Buffer.from(shot.data,'base64'));
    }
    const day=process.env.FLEET_DAY;
    const vehicle=process.env.FLEET_VEHICLE;
    const rental=process.env.FLEET_RENTAL;
    const untilDay=new Date(day+'T12:00:00Z'); untilDay.setUTCDate(untilDay.getUTCDate()+6);
    const week='?from='+day+'&to='+untilDay.toISOString().slice(0,10);
    const range='?from='+day+'&to='+day;
    await snap('01-agenda-veicoli','/operations/vehicles/calendar'+week,'Agenda e scadenze veicoli');
    await snap('02-scheda-veicolo',vehicle,'ZZ123XY',1400,920,'document.querySelector("#scadenze-flotta")?.scrollIntoView(); window.scrollBy(0,-95);');
    await snap('03-pratica-noleggio',rental,'Noleggio dimostrativo');
    await snap('04-agenda-mobile','/operations/vehicles/calendar'+range,'Agenda e scadenze veicoli',430,950);
    assert.deepEqual(errors,[]);
  }finally{
    if(ws)ws.close();
    browser.kill();
    await delay(500);
    await Promise.race([fs.rm(profile,{recursive:true,force:true,maxRetries:4,retryDelay:300}).catch(()=>{}),delay(1800)]);
  }
})().then(()=>process.exit(0),err=>{console.error(err.message);process.exit(1);});
