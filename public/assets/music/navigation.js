'use strict';
(() => {
  const deck=()=>document.getElementById('music-player');
  if(window!==window.top || !deck())return;
  const title=document.title, initial=location.href;
  const routes=url=>url.origin===location.origin &&
    (/^\/panel(?:\/[a-z-]+)?\/?$/.test(url.pathname) || url.pathname==='/' ||
    /^\/(?:docs|legal)(?:\/|$)/.test(url.pathname));
  const music=url=>url.pathname.replace(/\/$/,'')==='/panel/music';
  let compact=false;
  try { compact=sessionStorage.getItem('streops-compact')==='1'; } catch {}
  function homeControls(child){
    const card=child.querySelector('#home-music .home-playing');
    if(!card)return;
    const find=selector=>deck()?.querySelector(selector);
    let controls=card.querySelector('.home-transport');
    if(!controls){
      const info=card.querySelector('h2')?.parentElement;
      if(!info)return;
      const button=(name,icon,label)=>{
        const b=child.createElement('button');
        b.className='home-key';b.type='button';b.dataset.control=name;
        b.setAttribute('aria-label',label);b.title=label;
        const svg=find(icon+' svg');
        if(svg)b.append(svg.cloneNode(true));
        b.onclick=()=>find(icon)?.click();
        return b;
      };
      const toggle=child.createElement('button');
      toggle.className='home-fold';toggle.type='button';
      toggle.onclick=()=>{
        compact=!compact;
        try{sessionStorage.setItem('streops-compact',compact?'1':'0');}catch{}
        homeControls(child);
      };
      info.querySelector('small')?.after(toggle);
      controls=child.createElement('div');
      controls.className='home-transport';
      controls.setAttribute('role','group');
      controls.setAttribute('aria-label','Управление музыкой');
      const volume=child.createElement('input');
      volume.type='range';volume.min='0';volume.max='100';
      volume.setAttribute('aria-label','Громкость');
      volume.oninput=()=>{
        const slider=find('[data-volume]');
        if(slider){slider.value=volume.value;slider.dispatchEvent(new Event('input',{bubbles:true}));}
      };
      controls.append(button('pause','[data-player=imgPause]','Пауза'),
        button('next','.deck-next button','Следующий трек'),
        button('sound','[data-player=imgSound]','Выключить звук'),volume);
      info.querySelector('h2').after(controls);
    }
    const toggle=card.querySelector('.home-fold');
    toggle.setAttribute('aria-expanded',String(!compact));
    const action=compact?'Развернуть':'Свернуть';
    if(toggle.textContent!==action)toggle.textContent=action;
    controls.hidden=compact;
    const pause=find('[data-player=imgPause]');
    const sound=find('[data-player=imgSound]');
    for(const [name,source] of [['pause',pause],['sound',sound],['next',find('.deck-next button')]]){
      const b=controls.querySelector('[data-control='+name+']');
      b.disabled=!source || source.disabled;
      if(source?.title && b.title!==source.title){
        b.title=source.title;
        b.setAttribute('aria-label',source.title);
      }
    }
    controls.classList.toggle('playing',!!pause?.classList.contains('is-playing'));
    controls.classList.toggle('quiet',sound?.getAttribute('aria-pressed')==='true');
    const volume=controls.querySelector('input'),source=find('[data-volume]');
    if(source && !volume.matches(':active'))volume.value=source.value;
    volume.disabled=!source || source.disabled;
  }
  let refresh;
  function syncHome(child){
    clearInterval(refresh);
    if(!child.querySelector('#home-music'))return;
    homeControls(child);
    refresh=setInterval(()=>{if(child===view?.contentDocument)homeControls(child);},350);
  }
  let view,scroll=0;
  function close(){
    if(!view)return;
    clearInterval(refresh);view.remove();view=null;
    document.body.classList.remove('music-browsing');
    document.title=title;
    window.scrollTo(0,scroll);
  }
  function visit(url,push=true){
    if(push)history.pushState({streopsMusic:true},'',url);
    if(music(url)){close();return;}
    if(!view){
      scroll=window.scrollY;
      document.querySelectorAll('dialog[open]').forEach(d=>d.close());
      document.body.classList.add('music-browsing');
    }
    const page=document.createElement('iframe');
    page.className='music-page';page.title='Раздел STREOPS';
    page.addEventListener('load',()=>{
      if(view!==page)return;
      const child=page.contentDocument;
      if(!child)return;
      const current=new URL(child.URL);
      if(current.protocol==='about:')return;
      if(!routes(current)){location.replace(current);return;}
      if(music(current)){history.replaceState(null,'',initial);close();return;}
      if(current.href!==location.href)history.replaceState({streopsMusic:true},'',current);
      document.title=child.title;
      syncHome(child);
      child.addEventListener('click',follow,true);
      child.addEventListener('submit',e=>{
        const action=e.target.elements?.namedItem('action')?.value;
        if(['logout','channel-switch'].includes(action))e.target.target='_top';
      },true);
      page.focus();
    });
    page.src=url.href;
    if(view)view.replaceWith(page);else document.body.append(page);
    view=page;
  }
  function follow(event){
    if(event.defaultPrevented || event.button!==0 || event.metaKey || event.ctrlKey || event.altKey || event.shiftKey)return;
    const a=event.target.closest('a[href]');
    if(!a || a.hasAttribute('download') || (a.target && a.target!=='_self') || a.getAttribute('href').startsWith('#'))return;
    const url=new URL(a.href);
    if(!routes(url)){
      if(view && /^https?:$/.test(url.protocol))a.target='_top';
      return;
    }
    if(!view && (deck()?.dataset.route!=='browser' || (!deck().dataset.local && deck().dataset.id==='0')))return;
    event.preventDefault();
    visit(url);
  }
  document.addEventListener('click',follow,true);
  window.addEventListener('popstate',()=>{if(routes(location))visit(new URL(location.href),false);});
  document.addEventListener('click',e=>{
    if(!e.target.closest('[data-pop-player]'))return;
    const stage=deck().querySelector('.yt-stage');
    const position=Math.floor(stage?.yt?.getCurrentTime?.()||0);
    const resume=new URL('/panel/music',location.origin);
    resume.searchParams.set('window','1');
    resume.searchParams.set('song',deck().dataset.id);
    resume.searchParams.set('at',String(position));
    resume.searchParams.set('paused',stage?.yt?.getPlayerState?.()===2?'1':'0');
    const separate=window.open(resume.href,'_blank','popup,width=850,height=790');
    if(!separate){document.querySelector('#song-feedback').textContent='Разрешите всплывающие окна для STREOPS.';return;}
    separate.opener=null;
    location.replace('/panel');
  });
  if(new URL(initial).searchParams.has('window'))document.body.classList.add('music-window');
})();
