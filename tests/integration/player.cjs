const {chromium}=require('playwright'),assert=require('assert'),cookie=process.env.STREOPS_TEST_COOKIE;
(async()=>{
const b=await chromium.launch({executablePath:'/usr/bin/chromium', args:['--no-sandbox']});
const errors=[];const network=[];
const url='http://127.0.0.1:8196';
const c=await b.newContext({viewport:{width:1440,height:940}});
await c.addCookies([{name:'streops',value:cookie,url}]);
const p=await c.newPage();p.setDefaultTimeout(5800);
p.on('pageerror',err=>{errors.push(err.message);console.log("page error",err.message)});
p.on('response',r=>{if(r.status()>=400)console.log("response",r.status(),r.url())}); p.on('dialog',d=>d.accept());
p.on('request',r=>{if(/youtube|ytimg|googlevideo/.test(r.url()))network.push(r.url())});
try{
p.setDefaultTimeout(21000);
await c.route('https://www.youtube.com/iframe_api',r=>r.fulfill({contentType:'text/javascript',body:`window.YT={Player:class {
constructor(el,{events}){this.events=events;window.test=this;setTimeout(()=>events.onReady({target:this}),10)}
getDuration(){return 200} getCurrentTime(){return this.pos??30} getPlayerState(){return this.state}
playVideo(){this.state=1;this.events.onStateChange({data:1,target:this})} pauseVideo(){this.state=2;this.events.onStateChange({data:2,target:this})}setVolume(v){this.v=v}mute(){}unMute(){}seekTo(t){this.pos=t}destroy(){}
}};window.onYouTubeIframeAPIReady()`}));
const media=process.env.STREOPS_TEST_MP3;
const clip=media?require('node:fs').readFileSync(media).toString('base64'):'';
await c.route('https://www.youtube-nocookie.com/**',r=>r.fulfill({contentType:'text/html',body:clip?'<audio controls src="data:audio/mpeg;base64,'+clip+'"></audio><button onclick="document.getElementsByTagName(&quot;audio&quot;)[0].play()">Start</button>':'mock player'}));
await p.addInitScript(()=>window===top && localStorage.setItem('streops-follow-video','off'));
await p.goto(url+'/panel/music',{waitUntil:'domcontentloaded'});
if(await p.locator('#mix-dialog[open]').count())await p.click('#mix-dialog header button');
for (const key of ['profile','personal','metrics','history','queue','preferences','charts','shown']) {
  const res=await c.request.get(url+'/panel/music?engine='+key);
  assert(res.ok(),key);
  await res.json();
}
await p.waitForFunction(()=>window.test?.state===1);
p.setDefaultTimeout(5500);
await p.evaluate(()=>{window.first=test;test.pos=71});
const embed=p.frameLocator('.yt-stage iframe');
if(media){
  await embed.locator('button').click();
  await embed.locator('audio').evaluate(el=>el.play());
}

await p.click('.sidebar a[href="/panel"]');
const child=p.frameLocator('.music-page');
await child.locator('.dashboard-home #home-music').waitFor();
assert.equal(c.pages().length,1);
const upcoming=child.locator('.hm-upcoming');
assert((await upcoming.textContent()).includes('Ника'));
assert((await upcoming.textContent()).includes('AAAAAAAAAAA'));
assert(!(await upcoming.textContent()).includes('BBBBBBBBBBB'));
for(const width of [1440,390]){
  await p.setViewportSize({width,height:940});
  await p.waitForTimeout(220);
  assert(await p.locator('.yt-stage').isVisible());
  const v=await p.locator('.yt-stage').boundingBox(),page=await p.locator('.music-page').boundingBox();
  assert(v.width>=200 && v.height>=200 && v.x>=0 && v.x+v.width<=width+1);
  assert(await p.locator(".yt-stage").evaluate(el=>{const r=el.getBoundingClientRect();return el.contains(document.elementFromPoint(r.x+100,r.y+100))}));
  assert(page.x+page.width<=v.x+1 || page.y>=v.y+v.height-1);
  assert(await p.evaluate(()=>test===first && test.state===1));
  assert(await child.locator('.hm-controls').evaluate(el=>el.scrollWidth<=el.clientWidth+1));
  assert.equal(await child.locator('#home-music .hm-card').count(),2);
}
await child.locator('.hm-controls input[type=range]').fill('42');
assert.equal(await p.locator('[data-volume]').inputValue(),'42');
await child.locator('.sidebar a[href="/panel/settings"]').click();
await child.locator('.dashboard-settings').waitFor();
assert(await p.evaluate(()=>first===test && test.state===1 && test.pos===71));
if(media){
  const t=await embed.locator('audio').evaluate(el=>el.currentTime);
  await p.waitForTimeout(650);
  assert(await embed.locator('audio').evaluate((el,last)=>!el.paused && el.currentTime>last,t));
}
await p.goBack();await child.locator('.dashboard-home').waitFor();
await child.locator('[data-hm-play]').click();
await p.waitForFunction(()=>test.state===2 && test.pos===71);
await child.locator('[data-hm-play]').click();
await p.waitForFunction(()=>test.state===1 && test.pos===71);
assert.equal(c.pages().length,1);
await child.locator('[data-hm-next]').click();
await child.locator('.hm-track').filter({hasText:'AAAAAAAAAAA'}).waitFor({timeout:12000});
assert.equal(await child.locator('.hm-upcoming .hm-row').count(),0);
assert((await child.locator('.hm-track').textContent()).includes('AAAAAAAAAAA'));
await p.waitForFunction(()=>test!==first && test.state===1);
await child.locator('.hm-card h2 a').click();
await p.waitForURL('**/panel/music');
assert.equal(await p.locator('.music-page').count(),0);
await p.waitForFunction(()=>test.state===1);
await p.evaluate(()=>window.addEventListener('streops-route-change',()=>test.pauseVideo(),{once:true}));
await p.click('.sidebar a[href="/panel"]');
await child.locator('.hm-controls').waitFor();
await p.waitForTimeout(600);
assert(await p.evaluate(()=>test.state===1));
await child.locator('[data-hm-play]').click();
await p.waitForFunction(()=>test.state===2);
await child.locator('.hm-card h2 a').click();
await p.waitForURL('**/panel/music');
await p.waitForTimeout(550);
assert(await p.evaluate(()=>test.state===2));
await p.click('[data-open-dialog="library-dialog"]');
await p.locator('#library-dialog .event-row').filter({hasText:'C418'}).locator('[value=now]').click();
await p.waitForFunction(()=>document.querySelector('#music-player audio')?.currentTime>0);
await p.evaluate(()=>window.song=document.querySelector('#music-player audio'));
await p.click('.sidebar a[href="/panel"]');
await child.locator('.hm-controls').waitFor();
await child.locator('[data-hm-play]').click();
await p.waitForFunction(()=>song.paused);
await child.locator('[data-hm-play]').click();
await p.waitForFunction(()=>!song.paused);
await child.locator('.sidebar a[href="/panel/settings"]').click();
await child.locator('.dashboard-settings').waitFor();
const time=await p.evaluate(()=>song.currentTime);
await p.waitForTimeout(900);
assert(await p.evaluate(t=>song.currentTime>t && !song.paused && song.isConnected,time));
assert(!errors.length);
console.log('Single tab, compact controls, upcoming requests, MP3 continuity and resume OK');
}finally{await b.close()}
})();
