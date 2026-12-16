'use strict';
(() => {
  const deck=()=>document.getElementById('music-player');
  if(window!==window.top || !deck())return;
  const title=document.title, initial=location.href;
  const routes=url=>url.origin===location.origin &&
    (/^\/panel(?:\/[a-z-]+)?\/?$/.test(url.pathname) || url.pathname==='/' ||
    /^\/(?:docs|legal)(?:\/|$)/.test(url.pathname));
  const music=url=>url.pathname.replace(/\/$/,'')==='/panel/music';
  let view,scroll=0;
  // Leave the mounted iframe in its original document. CSS reserves room
  // for it only while the browser is playing a YouTube order.
  const back=document.createElement('a');
  back.href='/panel/music';
  back.className='music-return';
  back.textContent='К музыке →';
  document.body.append(back);
  const option=document.createElement('label');
  option.className='check music-follow';
  const toggle=document.createElement('input');
  toggle.type='checkbox';
  toggle.checked=true;
  try{toggle.checked=localStorage.getItem('streops-follow-video')!=='off';}catch{}
  option.append(toggle,'Продолжать YouTube в других разделах с компактным видео');
  deck().before(option);
  toggle.addEventListener('change',()=>{
    try{localStorage.setItem('streops-follow-video',toggle.checked?'on':'off');}catch{}
  });
  function close(){
    if(!view)return;
    view.remove();view=null;
    document.body.classList.remove('music-browsing','video-stopped');
    document.title=title;
    window.scrollTo(0,scroll);
  }
  function visit(url,push=true){
    if(push)history.pushState({streopsMusic:true},'',url);
    if(music(url)){close();if(url.hash==='#music-queue')document.getElementById('music-queue')?.scrollIntoView();return;}
    if(!view){
      scroll=window.scrollY;
      document.querySelectorAll('dialog[open]').forEach(d=>d.close());
      document.body.classList.add('music-browsing');
      if(!toggle.checked){
        document.body.classList.add('video-stopped');
        window.dispatchEvent(new Event('music-away'));
      }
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
