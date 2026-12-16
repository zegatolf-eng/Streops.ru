'use strict';
(() => {
  const deck=()=>document.getElementById('music-player');
  if(window!==window.top || !deck())return;
  const title=document.title, initial=location.href;
  const routes=url=>url.origin===location.origin &&
    (/^\/panel(?:\/[a-z-]+)?\/?$/.test(url.pathname) || url.pathname==='/' ||
    /^\/(?:docs|legal)(?:\/|$)/.test(url.pathname));
  const music=url=>url.pathname.replace(/\/$/,'')==='/panel/music';
  // Moving a mounted YouTube iframe reloads it. Keep its parent in place
  // and align it with an inline space in the active dashboard instead.
  let release=()=>{};
  function inlineVideo(child){
    release();
    const main=child.querySelector('.panel-main,.public-main');
    if(!main)return;
    const slot=child.createElement('div');
    slot.className='inline-music box';
    const space=child.createElement('div');
    space.className='inline-video';
    const info=child.createElement('div');
    const track=child.createElement('b');
    const link=child.createElement('a');
    link.href='/panel/music';link.textContent='К музыке →';link.className='subtle-link';
    info.append(track,link);slot.append(space,info);
    const banner=main.querySelector('.stream-banner');
    if(banner)banner.after(slot);else main.prepend(slot);
    let tick=0;
    function draw(){
      tick=0;
      const stage=deck()?.querySelector('.yt-stage');
      slot.hidden=!stage;
      if(!stage)return;
      const name=deck().querySelector('h2,h3')?.textContent||'Сейчас играет';
      if(track.textContent!==name)track.textContent=name;
      const rect=space.getBoundingClientRect();
      Object.assign(stage.style,{left:rect.left+'px',top:rect.top+'px',width:rect.width+'px',height:rect.height+'px'});
      stage.classList.toggle('in-dialog',!!child.querySelector('dialog[open]'));
    }
    function sync(){if(!tick)tick=requestAnimationFrame(draw);}
    const resize=new ResizeObserver(sync);
    resize.observe(space);resize.observe(main);
    const change=new MutationObserver(sync);
    change.observe(document.querySelector('.dashboard-music'),{childList:true,subtree:true});
    change.observe(child.body,{attributes:true,subtree:true,attributeFilter:['open']});
    child.addEventListener('scroll',sync,true);
    child.defaultView.addEventListener('resize',sync);
    release=()=>{
      change.disconnect();resize.disconnect();cancelAnimationFrame(tick);
      child.removeEventListener('scroll',sync,true);
      child.defaultView?.removeEventListener('resize',sync);
      const stage=deck()?.querySelector('.yt-stage');
      if(stage){stage.classList.remove('in-dialog');for(const key of ['top','left','height','width'])stage.style.removeProperty(key);}
    };
    draw();
  }
  let view,scroll=0;
  function close(){
    if(!view)return;
    release();view.remove();view=null;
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
      if(!child){location.replace(url.href);return;}
      const current=new URL(child.URL);
      if(current.protocol==='about:')return;
      if(!routes(current)){location.replace(current);return;}
      if(music(current)){history.replaceState(null,'',initial);close();return;}
      if(current.href!==location.href)history.replaceState({streopsMusic:true},'',current);
      document.title=child.title;
      inlineVideo(child);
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
})();
