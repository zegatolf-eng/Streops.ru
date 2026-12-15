'use strict';
(() => {
  const stage=document.getElementById('listen-here');
  if(!stage)return;
  const field=()=>document.querySelector('.unified-search [name=query]');
  const note=()=>document.querySelector('.search-note');
  const results=()=>document.getElementById('ru-results');
  const deck=()=>document.getElementById('music-player');
  const source=stage.querySelector('.inline-audio');
  const status=stage.querySelector('[role=status]');
  const linkLike=text=>/^(?:https?:\/\/|(?:[\w-]+\.)+[a-z]+\/|spotify:)/i.test(text);
  const soundLink=text=>/^(?:https?:\/\/)?(?:(?:m|www)\.)?soundcloud\.com\//i.test(text);
  const findFull=stage.querySelector('[data-find-full]');
  let lookup,delay,waitTimer,resolveTitle;

  // Never pass input URLs as iframe sources. Rebuild a public player URL from
  // a specific track ID and discard tracking, sharing and redirect parameters.
  function edition(text){
    let url;
    if(text.startsWith('spotify:track:'))text=text.replace('spotify:track:','https://open.spotify.com/track/');
    try{url=new URL(text.includes('://')?text:'https://'+text);}catch{return null;}
    if(!['https:','http:'].includes(url.protocol)||url.username||url.password||url.port)return null;
    const path=url.pathname.replace(/\/$/,'');
    const ya=path.match(/^\/(?:album\/\d{1,20}\/)?track\/(\d{1,20})$/);
    if(ya && /^music\.yandex\.(ru|com|kz|by)$/.test(url.hostname)){
      return {key:'ya:'+ya[1],src:'https://music.yandex.ru/iframe'+path+'?autoplay=1',name:'Яндекс Музыка'};
    }
    const sp=path.match(/^\/(?:intl-[a-z]+\/)?track\/([a-zA-Z0-9]{22})$/);
    if(url.hostname==='open.spotify.com' && sp){
      return {key:'sp:'+sp[1],src:'https://open.spotify.com/embed/track/'+sp[1]+'?autoplay=1',name:'Spotify'};
    }
    const am=path.match(/^\/[a-z]{2}\/(album|song)\/(?:[^/]+\/)?(\d{1,20})$/);
    if(url.hostname==='music.apple.com' && am){
      const id=am[1]==='song'?am[2]:url.searchParams.get('i');
      if(!/^\d{1,20}$/.test(id||''))return null;
      return {key:'am:'+id,src:'https://embed.music.apple.com'+path+(am[1]==='album'?'?i='+id:''),name:'Apple Music'};
    }
    if(url.hostname==='soundcloud.com' && /^\/[a-z0-9_-]+\/[a-z0-9_-]+$/i.test(path)){
      return {src:'https://w.soundcloud.com/player/?auto_play=true&url='+encodeURIComponent('https://soundcloud.com'+path),name:'SoundCloud'};
    }
    if(url.protocol==='https:' && /\.mp3$/i.test(path)){
      let name=path.split('/').pop();
      try{name=decodeURIComponent(name);}catch{}
      return {src:url.href,name,direct:true};
    }
    return null;
  }

  function reveal(node){
    if(node.getBoundingClientRect().top<0 || node.getBoundingClientRect().bottom>innerHeight){
      node.scrollIntoView({block:'start',behavior:matchMedia('(prefers-reduced-motion:reduce)').matches?'instant':'smooth'});
    }
  }
  function detach(){
    resolveTitle?.abort();
    findFull.disabled=false;
    const remember=document.querySelector('[data-remember]');
    if(remember){remember.checked=false;remember.parentElement.hidden=true;}
    clearTimeout(waitTimer);
    const audio=source.querySelector('audio');
    if(audio){audio.pause();audio.removeAttribute('src');audio.load();}
    source.replaceChildren();
  }
  function close(resume){
    if(stage.hidden)return;
    detach();
    stage.hidden=true;
    window.dispatchEvent(new CustomEvent('service-close',{detail:{resume}}));
  }
  stage.querySelector('[data-stop-inline]').addEventListener('click',()=>close(true));
  window.addEventListener('listen-clear',()=>close(false));
  window.addEventListener('listen-focus',()=>reveal(deck()));
  window.addEventListener('pagehide',()=>close(false));

  function listen(text,button){
    const item=edition(text);
    if(!item){
      note().textContent='Нужна полная ссылка на одну песню или HTTPS-адрес MP3. Можно также найти трек по названию.';
      return;
    }
    const binding=stage.querySelector('.edition-form');
    if(item.key){
      const saved=JSON.parse(stage.dataset.bindings)[item.key];
      if(saved){
        const replay=stage.querySelector('.edition-replay');
        replay.elements.query.value=saved;
        replay.requestSubmit();
        return;
      }
      if(binding){
        binding.elements.edition.value=item.key;
        binding.elements.query.value='';
      }
    }
    if(stage.hidden)window.dispatchEvent(new Event('service-open'));
    detach();
    stage.hidden=false;
    const choose=stage.querySelector('.edition-pick');
    stage.dataset.edition=item.key||'';
    findFull.hidden=!item.key;
    findFull.dataset.song=button?.dataset.label?[button.dataset.by,button.dataset.label].filter(Boolean).join(' '):'';
    if(choose){choose.hidden=!item.key;choose.open=false;}
    stage.querySelector('h2').textContent=button?.dataset.label||item.name;
    stage.querySelector('header small').textContent=button?.dataset.by||'В браузере';
    const media=document.createElement(item.direct?'audio':'iframe');
    if(item.direct){
      media.controls=true;media.autoplay=true;
      status.textContent='Загрузка записи…';
      media.onplaying=()=>{status.textContent='Играет в браузере';};
      media.onpause=()=>{if(media.isConnected)status.textContent='Пауза';};
      media.onended=()=>{if(media.isConnected)close(true);};
      media.onerror=()=>{if(media.isConnected)status.textContent='Файл не воспроизводится. Проверьте, что ссылка ведёт прямо на доступный MP3.';};
    }else{
      media.title='Слушать · '+item.name;
      media.setAttribute('sandbox','allow-scripts allow-same-origin allow-forms allow-presentation');
      media.allow='autoplay; encrypted-media; fullscreen';
      media.referrerPolicy='strict-origin';
      status.textContent='Загрузка песни…';
      media.addEventListener('load',()=>{
        if(!media.isConnected)return;
        clearTimeout(waitTimer);
        status.textContent=item.key?'Если звук не начался, нажмите ▶ на записи. Сервис может ограничить воспроизведение фрагментом.':'Для проверки трека нажмите ▶. В эфир звук не передаётся.';
      });
      waitTimer=setTimeout(()=>{status.textContent='Запись не загрузилась. Проверьте доступность песни или найдите её в разделе «Полные треки».';},14000);
    }
    media.src=item.src;source.append(media);
    if(item.direct)media.play().catch(error=>{
      if(media.isConnected && error.name==='NotAllowedError')status.textContent='Нажмите ▶, чтобы разрешить звук.';
    });
    reveal(stage);
  }
  function reset(){
    clearTimeout(delay);lookup?.abort();
    results()?.replaceChildren();
    if(note())note().textContent='';
  }
  async function search(){
    reset();
    const text=field().value.trim();
    if(text.length<2 || linkLike(text))return;
    const scope=document.querySelector('.library-bar [data-scope][aria-pressed=true]').dataset.scope;
    const active=lookup=new AbortController();
    const panes={};
    for(const name of ['card','library','online','catalog']){
      const block=document.createElement('div');
      block.className='matches matches-'+name;
      results().append(block);panes[name]=block;
    }
    const hints=[];
    const scopes=['mp3','ru'].includes(scope)?[scope]:[scope,'streams'];
    let pending=scopes.length,count=0;
    note().textContent='Ищем песни…';
    await Promise.all(scopes.map(async mode=>{
      try{
        const res=await fetch('/panel/music?'+new URLSearchParams({'catalog-search':text,scope:mode}),{signal:active.signal});
        const data=await res.json();
        if(active.signal.aborted||!field()||field().value.trim()!==text)return;
        if(data.hint||data.error)hints.push(data.hint||data.error);
        count+=data.count||0;
        if(mode==='streams')panes.online.innerHTML=data.html||'';
        else {
          panes.card.innerHTML=data.card||'';
          panes.library.innerHTML=data.html||'';
          panes.catalog.innerHTML=data.more||'';
        }
      }catch(e){if(!active.signal.aborted)hints.push('Часть каталога недоступна. Повторите поиск позже.');}
      if(active.signal.aborted)return;
      pending--;
      const summary=count?'Найдено треков · '+count:pending?'Ищем песни…':'Нет совпадений. Попробуйте имя или название без уточнений.';
      note().textContent=summary+(pending && count?' · поиск продолжается':'')+(hints.length?' '+hints.join(' '):'');
    }));
  }
  // Versions of the same song can differ. Only play another recording on a deliberate click.
  findFull.addEventListener('click',async()=>{
    const controller=resolveTitle=new AbortController();
    let title=findFull.dataset.song;
    const query=field().value;
    findFull.disabled=true;
    try{
      if(!title){
        const response=await fetch('/panel/music?'+new URLSearchParams({'song-name':stage.dataset.edition}),{signal:controller.signal});
        title=(await response.json()).title;
      }
    }catch{/* A blocked provider may still allow manual text search. */}
    if(controller.signal.aborted)return;
    findFull.disabled=false;
    if(query!==field().value)return;
    field().value=(title||'').slice(0,90);
    document.querySelector('.library-bar [data-scope=full]').click();
    document.querySelector('.remember-choice').hidden=false;
    if(!title)note().textContent='Сервис не вернул название. Введите исполнителя и песню для поиска полной версии.';
    field().scrollIntoView({block:'center'});
  });
  document.addEventListener('input',e=>{
    if(e.target!==field())return;
    reset();
    const text=e.target.value.trim();
    e.target.form.querySelector('button').textContent=linkLike(text)?'Включить':'Найти';
    if(!linkLike(text))delay=setTimeout(search,600);
    else if(e.inputType==='insertFromPaste')e.target.form.requestSubmit();
  });
  document.addEventListener('submit',e=>{
    if(!e.target.matches('.unified-search'))return;
    const text=field().value.trim();
    reset();
    if(soundLink(text))return;
    e.preventDefault();
    if(linkLike(text))listen(text);
    else if(text.length<2)note().textContent='Введите хотя бы два символа.';
    else search();
  },true);
  document.addEventListener('click',e=>{
    const button=e.target.closest('button');if(!button)return;
    if(button.dataset.openDialog==='song-add'){
      field().scrollIntoView({block:'center'});field().focus();field().select();
    }
    if(button.matches('.library-bar [data-scope]')){
      if(button.dataset.scope!=='full'){
        document.querySelector('[data-remember]').checked=false;
        document.querySelector('.remember-choice').hidden=true;
      }
      for(const tab of document.querySelectorAll('.library-bar [data-scope]'))tab.setAttribute('aria-pressed',String(tab===button));
      if(linkLike(field().value.trim()))field().value='';
      field().form.querySelector('button').textContent='Найти';
      field().focus();search();
    }
    if(button.dataset.playLink)listen(button.dataset.playLink,button);
    if(button.dataset.taste){
      const dialog=document.querySelector('#mix-dialog'), picker=dialog.querySelector('streops-artists');
      dialog.showModal();
      picker.search.value=button.dataset.taste;
      picker.search.dispatchEvent(new Event('input'));
      picker.suggested=picker.byName.get(button.dataset.taste.toLowerCase());
      picker.addTyped();
    }
  });
})();
