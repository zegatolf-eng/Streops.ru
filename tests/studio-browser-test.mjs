import {createServer} from 'node:http';
import {readFileSync, existsSync, mkdtempSync, rmSync} from 'node:fs';
import {resolve, extname, sep} from 'node:path';
import {spawn, execFileSync} from 'node:child_process';
import assert from 'node:assert/strict';
import {tmpdir} from 'node:os';
const output=execFileSync('php',['tests/dashboard-test.php','--preview'],{encoding:'utf8'});
const html=Buffer.from(output.match(/STUDIO_FIXTURE:([A-Za-z0-9+/=]+)/)[1],'base64');
const publicDir=resolve('public');
const mime={'.css':'text/css','.js':'text/javascript','.svg':'image/svg+xml','.jpg':'image/jpeg','.png':'image/png','.webp':'image/webp','.woff2':'font/woff2','.json':'application/json'};
const server=createServer((req,res)=>{
  const path=new URL(req.url,'http://localhost').pathname;
  if(path==='/'){res.setHeader('Content-Type','text/html; charset=utf-8');return res.end(html);}
  if(path==='/assets/gear.webp'){res.setHeader('Content-Type','image/webp');return res.end(Buffer.from(readFileSync('tests/gear.b64','utf8'),'base64'));}
  if(path==='/api/live'){res.setHeader('Content-Type','application/json');return res.end('{"unread":0}');}
  const file=resolve(publicDir,'.'+path);
  if(file.startsWith(publicDir+sep)&&existsSync(file)&&path.startsWith('/assets/')){
    try{res.setHeader('Content-Type',mime[extname(file)]||'application/octet-stream');return res.end(readFileSync(file));}catch{}
  }
  res.statusCode=404;res.end();
});
await new Promise(r=>server.listen(0,'127.0.0.1',r));
const url='http://127.0.0.1:'+server.address().port;
const profile=mkdtempSync(resolve(tmpdir(),'streops-ci-'));
const chrome=spawn(process.env.CHROME_BIN||'google-chrome',['--headless=new','--no-sandbox','--disable-dev-shm-usage','--disable-background-networking','--no-first-run','--remote-debugging-port=0','--user-data-dir='+profile,'--remote-debugging-address=127.0.0.1','--no-proxy-server','--disable-features=HttpsUpgrades','about:blank'],{stdio:'ignore'});
let socket;
const sleep=ms=>new Promise(r=>setTimeout(r,ms));
try{
  let target;
  for(let i=0;i<150;i++){
    try{const port=readFileSync(resolve(profile,'DevToolsActivePort'),'utf8').split('\n')[0];target=(await(await fetch('http://127.0.0.1:'+port+'/json/list')).json()).find(t=>t.type==='page');if(target)break;}catch{}
    await sleep(100);
  }
  assert(target,'Chrome did not start');
  socket=new WebSocket(target.webSocketDebuggerUrl);
  await new Promise((res,rej)=>{socket.addEventListener('open',res,{once:true});socket.addEventListener('error',rej,{once:true});});
  let id=0; const pending=new Map();
  socket.addEventListener('message',e=>{const data=JSON.parse(e.data);if(data.id&&pending.has(data.id)){const {res,rej}=pending.get(data.id);pending.delete(data.id);data.error?rej(new Error(data.error.message)):res(data.result);}});
  const call=(method,params={})=>new Promise((res,rej)=>{const i=++id;pending.set(i,{res,rej});socket.send(JSON.stringify({id:i,method,params}));});
  await call('Page.enable');
  await call('Runtime.enable');
  await call('Network.enable');
  await call('Network.setBlockedURLs',{urls:['https://*']});
  const run=async expression=>{
    const r=await call('Runtime.evaluate',{expression,awaitPromise:true,returnByValue:true});
    if(r.exceptionDetails)throw Error(r.exceptionDetails.text+' '+JSON.stringify(r.exceptionDetails.exception));
    return r.result.value;
  };
  for (const [width,height,label] of [[1440,950,'desktop'],[390,844,'mobile']]){
    await call('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});
    const nav=await call('Page.navigate',{url});
    assert(!nav.errorText,JSON.stringify(nav));
    let loaded=false;for(let i=0;i<100;i++){if(await run("document.readyState==='complete' && !!document.querySelector('#studio-search-open')")){loaded=true;break;}await sleep(100);}
    assert(loaded,await run('location.href+" "+document.title+" "+document.body?.innerText.slice(0,200)'));
    await run('document.fonts.ready.then(()=>true)');
    const state=await run('({width:innerWidth,scroll:document.documentElement.scrollWidth,font:getComputedStyle(document.body).fontFamily,brand:document.querySelector(".brand").innerText})');
    assert(state.scroll<=state.width+2,JSON.stringify({label,state}));
    assert(state.font.includes('Manrope'));
    await sleep(450);
    if(label==='desktop'){
      const shot=await call('Page.captureScreenshot',{format:'jpeg',quality:48,captureBeyondViewport:false});
      console.log('STUDIO_SCREENSHOT:'+shot.data);
    }
    const chatTest=await run(`(()=>{
      const box=document.getElementById('chat-lines'), f=document.getElementById('air-find'), p=document.getElementById('air-pause');
      box.innerHTML='<div class="chat-line">Александр</div><div class="chat-line">Ivan</div>';
      f.value='алекс';f.dispatchEvent(new Event('input'));
      const filtered=box.children[1].hidden&&!box.children[0].hidden;
      p.click();p.click();const paused=box.hasAttribute('data-paused');p.click();
      return filtered&&paused&&!box.hasAttribute('data-paused')&&!box.children[1].hidden;
    })()`);
    assert(chatTest,'Chat search/pause');
    const interaction=await run(`(()=>{
      document.querySelector('#studio-search-open').click();
      const d=document.querySelector('#studio-route-dialog'), q=document.querySelector('#studio-route-query');
      q.value='музыка';q.dispatchEvent(new Event('input'));
      const matches=[...d.querySelectorAll('.studio-route-result')].filter(x=>!x.hidden);
      q.value='неттакогораздела';q.dispatchEvent(new Event('input'));
      const empty=!d.querySelector('#studio-route-empty').hidden;
      d.close();
      const sidebar=document.querySelector('.dashboard'), toggle=document.querySelector('#sidebar-toggle');
      const before=sidebar.classList.contains('collapsed');toggle.click();const changed=before!==sidebar.classList.contains('collapsed');toggle.click();
      return {match:matches.length,href:matches[0]?.getAttribute('href'),empty,changed};
    })()`);
    assert.deepEqual(interaction,{match:1,href:'/panel/music',empty:true,changed:true});
    console.log('PASS browser '+label+' '+JSON.stringify(state));
  }
} finally {socket?.close();chrome.kill();server.close();}
