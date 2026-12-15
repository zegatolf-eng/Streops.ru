'use strict';
(() => {
  const deck=()=>document.getElementById('music-player');
  if(window!==window.top || !deck())return;
  const title=document.title, initial=location.href;
  const routes=url=>url.origin===location.origin &&
    (/^\/panel(?:\/[a-z-]+)?\/?$/.test(url.pathname) || url.pathname==='/' ||
    /^\/(?:docs|legal)(?:\/|$)/.test(url.pathname));
  const music=url=>url.pathname.replace(/\/$/,'')==='/panel/music';
  let view,back,scroll=0;
  function close(){
    if(!view)return;
    view.remove();back.remove();view=back=null;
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
      back=document.createElement('button');
      back.type='button';back.className='button music-return';back.textContent='↗ Музыка';
      back.onclick=()=>visit(new URL(initial));
      document.body.append(back);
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
