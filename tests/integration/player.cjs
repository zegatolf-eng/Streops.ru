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
await c.route('https://www.youtube-nocookie.com/**',r=>r.fulfill({body:'mock player'}));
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
const [panel]=await Promise.all([p.waitForEvent('popup'),p.click('.sidebar a[href="/panel"]')]);
await panel.waitForSelector('.dashboard-home');
for(const route of ['/panel','/panel/settings','/panel/music']){
  if(route!=='/panel')await panel.click('.sidebar a[href="'+route+'"]');
  if(route!=='/panel/music')await panel.waitForURL('**'+route);
  assert.equal(await panel.locator('#music-player,.music-page,#home-music,.yt-stage').count(),0);
  assert(await p.evaluate(()=>first===test && test.state===1 && test.pos===71));
}
await panel.close();
await p.evaluate(()=>test.events.onStateChange({data:0,target:test}));
await p.waitForSelector('[data-video=AAAAAAAAAAA]',{state:'attached'});
await p.waitForFunction(()=>test!==first && test.state===1);
assert(!errors.length);
console.log('Navigation, single player, panel close and auto next OK');
}finally{await b.close()}
})();
