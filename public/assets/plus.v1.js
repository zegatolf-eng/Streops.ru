'use strict';
(() => {
  const feed=document.querySelector('#chat-lines, #obs[data-kind="chat"]');
  if (!feed) return;
  const toggle=document.querySelector('#show-plus');
  const status=document.querySelector('#plus-status');
  const base='https://chat.eblo.id/api/v1';
  const users=new Map(), logins=new Map(), originals=new WeakMap();
  let paints={}, badges={}, effects=[], version='', timer, run=0;
  const reduced=matchMedia('(prefers-reduced-motion: reduce)');
  const enabled=()=>!toggle || toggle.checked;
  const color=value=>/^#[0-9a-f]{6}$/i.test(value);
  function asset(value) {
    try {
      const url=new URL(value);
      if (['https://chat.eblo.id','https://ws.chat.eblo.id'].includes(url.origin)) return url.href;
    } catch {}
    return '';
  }
  function paint(node,spec) {
    if (!spec) return;
    function fill(background) {
      node.style.backgroundImage=background;
      node.style.backgroundClip='text';
      node.style.color='transparent';
    }
    if (spec.type==='image') {
      const url=asset(spec.img);
      if (!url) return;
      const img=new Image();
      img.onload=()=>{
        node.style.backgroundSize=spec.fit==='tile'?'auto 100%':spec.fit==='cover'?'cover':'100% 100%';
        fill('url("'+img.src+'")');
      };
      img.src=reduced.matches && spec.anim ? url.replace(/\.webp$/,'.p.webp') : url;
    } else if (Array.isArray(spec.stops) && spec.stops.length>=2 && spec.stops.every(([p,c])=>p>=0 && p<=1 && color(c))) {
      const direction=spec.type==='radial'?'radial-gradient(circle farthest-side':'linear-gradient('+(Number(spec.angle)||0)+'deg';
      const stops=spec.stops.map(([p,c])=>c+' '+p*100+'%');
      fill(direction+','+stops.join(',')+')');
      if (!reduced.matches && spec.anim?.kind==='slide') {
        node.style.backgroundSize='200% 100%';
        node.animate([{backgroundPosition:'0% 50%'},{backgroundPosition:'100% 50%'}],{duration:Math.max(500,1000*(Number(spec.anim.speed)||6)),iterations:Infinity,direction:'alternate'});
      }
    }
  }
  const transforms={flip_x:'scaleX(-1)',flip_y:'scaleY(-1)',rotate_left:'rotate(-90deg)',rotate_right:'rotate(90deg)'};
  const motions={spin:'rotate(360deg)',shake:'translateX(2px)',jam:'rotate(20deg)',bounce:'translateY(-5px)',hyper:'translate(2px,-2px)',slide:'translateX(6px)',arrive:'translateX(-8px)',leave:'translateX(8px)'};
  function modify(img,plus) {
    let rotated=false;
    for (const side of ['before','after']) {
      const text=side==='before'?img.previousSibling:img.nextSibling;
      if (text?.nodeType!==3) continue;
      for(let i=0;i<8;i++){
        const token=text.data.match(side==='before'?/(?:^|\s)(\S+)\s+$/:/^\s+(\S+)(?=\s|$)/);
        if (!token) break;
        const rule=effects.find(r=>r.position===side && (r.case_sensitive?r.code===token[1]:r.code.toLowerCase()===token[1].toLowerCase()));
        if (!rule || (rule.requires && !(plus && rule.requires==='plus_subscriber')) || (rule.applies_to==='third_party' && !img.matches('.seven-emote,.bttv-emote,.ffz-emote'))) break;
        const key=rule.effect;
        if (transforms[key] && !rotated) {img.style.transform=transforms[key];rotated=true;}
        else if (key==='wide'||key==='grow_x') img.style.width=key==='wide'?'7em':'3.5em';
        else if (key==='cursed') img.style.filter='grayscale(1) brightness(.55)';
        else if (!reduced.matches && (key==='party'||key==='rainbow')) img.animate([{filter:'hue-rotate(0deg)'},{filter:'hue-rotate(360deg)'}],{duration:1200,iterations:Infinity});
        else if (!reduced.matches && motions[key]) img.animate([{transform:'none'},{transform:motions[key]}],{duration:key==='spin'?1300:320,iterations:Infinity,direction:key==='spin'?'normal':'alternate'});
        else if(key!=='no_space') break;
        text.data=text.data.replace(token[0],key==='no_space'?'':side==='before' && token.index>0?' ':'');
      }
    }
  }
  function decorate(line) {
    const label=line.querySelector(':scope > b'), body=line.querySelector(':scope > p');
    if (!label || !body) return;
    if (!originals.has(line)) originals.set(line,[label.innerHTML,body.innerHTML]);
    else [label.innerHTML,body.innerHTML]=originals.get(line);
    if (!enabled()) return;
    const user=users.get(line.dataset.twitchUser);
    if (user) {
      const name=document.createElement('span');
      name.textContent=label.textContent;
      (label.querySelector('a')||label).replaceChildren(name);
      paint(name,paints[user.paint]?.spec);
      const badge=badges[user.badge_id]||badges.m1;
      const src=asset(badge?.urls?.['2x']||badge?.urls?.['1x']);
      if(user.badge && src) {
        const img=new Image(18,18);
        img.alt='';img.title=badge.title||'PLUS';img.style.verticalAlign='middle';img.style.marginRight='3px';
        img.onerror=()=>img.remove();img.src=src;label.prepend(img);
      }
    }
    body.querySelectorAll(':scope > img.emote').forEach(img=>modify(img,!!user));
  }
  const render=()=>feed.querySelectorAll('.chat-line[data-twitch-user]').forEach(decorate);
  new MutationObserver(records=>{
    for (const record of records) for(const line of record.addedNodes) if(line.matches?.('.chat-line[data-twitch-user]')) decorate(line);
  }).observe(feed,{childList:true});
  function update(user) {users.set(String(user.id),user);logins.set(user.login,String(user.id));}
  async function sync(id) {
    let wait=65000;
    try {
      const response=await fetch(base+'/plus/roster'+(version?'?since='+encodeURIComponent(version):''),{credentials:'omit'});
      if (id!==run) return;
      if (!response.ok) {wait=Math.max(wait,Number(response.headers.get('Retry-After')||0)*1000||0);throw Error();}
      const data=await response.json();
      if(id!==run) return;
      if(Array.isArray(data.users)){
        users.clear();logins.clear();data.users.forEach(update);
        paints=data.paints||{};badges=data.badges?.set||{};
      } else if(data.since===version && Array.isArray(data.changes)){
        for(const change of data.changes){
          users.delete(logins.get(change.login));logins.delete(change.login);
          if(change.user) update(change.user);
          if(change.paint) paints[change.paint.id]=change.paint;
        }
      } else {version='';throw Error();}
      if(version!==data.version) render();
      version=data.version;
      if(status) status.textContent='Chatterino+ подключён';
    } catch {if(status) status.textContent='Оформление временно недоступно. Чат продолжает работать.';}
    if(id===run) timer=setTimeout(()=>sync(id),wait);
  }
  function start(){
    clearTimeout(timer);run++;render();
    if (!enabled()) {if(status) status.textContent='';return;}
    if (!effects.length) fetch(base+'/effects',{credentials:'omit'}).then(r=>r.json()).then(data=>{effects=data.effects||[];render();}).catch(()=>{});
    sync(run);
  }
  if(toggle){
    try {toggle.checked=localStorage.getItem('streops-plus')!=='0';} catch {}
    toggle.onchange=()=>{try{localStorage.setItem('streops-plus',toggle.checked?'1':'0');}catch{}start();};
  }
  start();
})();
