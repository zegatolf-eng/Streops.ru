'use strict';
(() => {
  const tools=()=>document.querySelector('.recording-tools');
  if(!tools())return;
  const field=()=>document.querySelector('.unified-search [name=query]');
  const note=()=>document.querySelector('.search-note');
  const results=()=>document.getElementById('ru-results');
  const remember=()=>document.querySelector('[data-remember]');
  const scope=()=>document.querySelector('.library-bar [data-scope][aria-pressed=true]').dataset.scope;
  const linkLike=text=>/^(?:https?:\/\/|(?:[\w-]+\.)+[a-z]+\/|spotify:)/i.test(text);
  let lookup,delay;
  const priority=()=>document.querySelector('[data-priority]');
  function configure(){
    try{priority().value=localStorage.getItem('music-first')||'streams';}catch{}
    if(!priority().value)priority().value='streams';
  }
  configure();
  window.addEventListener('library-update',configure);
  document.addEventListener('change',event=>{
    if(event.target!==priority())return;
    try{localStorage.setItem('music-first',priority().value);}catch{}
    if(!linkLike(field().value))search();
  });
  let candidates=[],backup=[],activeSong='';
  window.addEventListener('listen-chosen',event=>{
    const {id,query}=event.detail||{};
    if(!id)return;
    activeSong=id;
    if(candidates.includes(query))backup=candidates.filter(q=>q!==query);
    else backup=[];
    candidates=[];
  });
  window.addEventListener('stream-failed',event=>{
    if(event.detail!==activeSong||!backup.length||tools().querySelector('form').dataset.sending)return;
    event.preventDefault();
    const next=backup.shift();
    candidates=[next,...backup];
    note().textContent='Проверяем другую запись с тем же названием и исполнителем…';
    play(next);
  });
  function parseLink(text){
    let url;
    if(text.startsWith('spotify:track:'))text=text.replace('spotify:track:','https://open.spotify.com/track/');
    try{url=new URL(text.includes('://')?text:'https://'+text);}catch{return null;}
    if(!['https:','http:'].includes(url.protocol)||url.username||url.password||url.port)return null;
    const path=url.pathname.replace(/\/$/,'');
    const ya=path.match(/^\/(?:album\/\d{1,20}\/)?track\/(\d{1,20})$/);
    if(ya && /^music\.yandex\.(ru|com|kz|by)$/.test(url.hostname))return {key:'ya:'+ya[1],name:'Яндекс Музыка'};
    const sp=path.match(/^\/(?:intl-[a-z]+\/)?track\/([a-zA-Z0-9]{22})$/);
    if(url.hostname==='open.spotify.com' && sp)return {key:'sp:'+sp[1],name:'Spotify'};
    const am=path.match(/^\/([a-z]{2})\/(album|song)\/(?:[^/]+\/)?(\d{1,20})$/);
    if(url.hostname==='music.apple.com' && am){
      const id=am[2]==='song'?am[3]:url.searchParams.get('i');
      if(/^\d{1,20}$/.test(id||''))return {key:'am:'+id,market:am[1],name:'Apple Music'};
      return null;
    }
    if(/^(?:(?:m|www)\.)?soundcloud\.com$/.test(url.hostname) && /^\/[a-z0-9_-]{1,120}\/[a-z0-9_-]{1,180}$/i.test(path)){
      return {key:'sc:'+path.slice(1),name:'SoundCloud',sound:'https://soundcloud.com'+path};
    }
    if(url.protocol==='https:' && /\.mp3$/i.test(path)){
      let title=path.split('/').pop().slice(0,-4);
      try{title=decodeURIComponent(title);}catch{}
      return {src:url.href,title:title||'Аудиозапись',name:'MP3'};
    }
    return null;
  }
  function reveal(node){
    const rect=node.getBoundingClientRect();
    if(rect.top<0 || rect.bottom>innerHeight)node.scrollIntoView({block:'start',behavior:matchMedia('(prefers-reduced-motion:reduce)').matches?'instant':'smooth'});
  }
  function reset(){
    clearTimeout(delay);lookup?.abort();
    results().replaceChildren();note().textContent='';
  }
  function tab(name){
    for(const t of document.querySelectorAll('.library-bar [data-scope]'))t.setAttribute('aria-pressed',String(t.dataset.scope===name));
  }
  function forget(){
    const parent=tools();
    delete parent.dataset.edition;
    delete parent.dataset.review;
    parent.querySelector('small').textContent='Поиск по ссылке';
    parent.querySelector('.recording-context').hidden=true;
    remember().checked=false;
    remember().parentElement.hidden=true;
  }
  function setField(value){
    field().value=value;
    field().form.querySelector('button').textContent=linkLike(value)?'Включить':'Найти';
  }
  function play(query){
    const form=tools().querySelector('.edition-replay');
    form.elements.query.value=query;
    form.requestSubmit();
  }
  async function get(params,active){
    const res=await fetch('/panel/music?'+new URLSearchParams(params),{signal:active.signal,cache:'no-store'});
    if(!res.ok)throw Error();
    const data=await res.json();
    if(active.signal.aborted)throw Error();
    return data;
  }
  async function search(target=null){
    reset();
    const text=field().value.trim();
    if(text.length<2 || linkLike(text))return;
    const mode=scope(),active=lookup=new AbortController();
    const sources=['streams'];
    if(tools().dataset.jam==='1')sources.push('jamendo');
    if(tools().dataset.sound==='1')sources.push('soundcloud');
    sources.unshift(...sources.splice(sources.indexOf(priority().value),1));
    const panes={},health={};
    const report=(key,ok)=>{
      health[key]=ok?'доступен':'нет ответа';
      const names={streams:'Audius',deezer:'Deezer',jamendo:'Jamendo',soundcloud:'SoundCloud',all:'Apple',ru:'Apple',mp3:'MP3',full:'MP3'};
      document.querySelector('[data-health]').textContent=Object.entries(health).map(([k,v])=>names[k]+' · '+v).join(' / ');
    };
    for(const name of ['card','library',...sources,'catalog','deezer']){
      const block=document.createElement('div');
      block.className='matches matches-'+(name==='streams'?'online':name);
      results().append(block);panes[name]=block;
    }
    let count=0;
    const hints=[];
    const current=()=>!active.signal.aborted && field()?.value.trim()===text;
    const query={'catalog-search':text};
    if(target)Object.assign(query,{artist:target.artist,song:target.song,duration:target.duration||0});
    async function load(which){
      try{
        const data=await get({...query,scope:which},active);
        if(!current())return [];
        report(which,!data.hint&&!data.error);
        if((data.hint||data.error)&&which!=='deezer')hints.push(data.hint||data.error);
        count+=data.count||0;
        if(sources.includes(which)||which==='deezer')panes[which].innerHTML=data.html||'';
        else {
          panes.card.innerHTML=data.card||'';
          panes.library.innerHTML=data.html||'';
          panes.catalog.innerHTML=data.more||'';
        }
        if(tools().dataset.review){
          for(const play of results().querySelectorAll('.listen-now')){
            play.querySelector('span').textContent='Заменить';
            play.setAttribute('aria-label','Заменить заказ · '+play.closest('article').querySelector('b').textContent);
          }
        }
        if(count)note().textContent='Найдено треков · '+count;
        return data.exact||[];
      }catch{if(current())report(which,false);if(current()&&which!=='deezer')hints.push('Часть каталога недоступна. Повторите поиск позже.');return [];}
    }
    note().textContent=target?'Подбираем запись для плеера…':'Ищем песни…';
    if(target){
      // Prefer the owner's local copy. A slow response for an earlier query
      // must not steal playback from a more recent manual choice.
      let exact=await load('full');
      if(!current())return;
      if(!exact.length){
        const groups=await Promise.all(sources.map(load));
        exact=groups.find(list=>list.length)||[];
        if(current())candidates=groups.filter(list=>list.length===1).flat();
      }
      if(!current())return;
      if(exact.length===1 && !tools().dataset.review){
        note().textContent='Найдено совпадение по исполнителю и названию.';
        play(exact[0]);return;
      }
    }else{
      await Promise.all((mode==='mp3'?[mode]:mode==='ru'?[mode,'deezer']:[mode,...sources,...(mode==='all'?['deezer']:[])]).map(load));
    }
    if(!current())return;
    const summary=target?(count?'Выберите подходящую версию.':'Полная запись не найдена. Уточните название или выберите свой MP3.'):
      count?'Найдено треков · '+count:'Нет совпадений. Попробуйте имя или название без уточнений.';
    note().textContent=[summary,...hints].join(' ');
  }
  async function resolve(item){
    reset();forget();candidates=[];
    if(!item){note().textContent='Нужна полная ссылка на одну песню или HTTPS-адрес MP3.';return;}
    if(item.src){window.dispatchEvent(new CustomEvent('local-listen',{detail:item}));return;}
    const saved=JSON.parse(tools().dataset.bindings)[item.key];
    if(!item.review && saved && (!saved.startsWith('jamendo:')||tools().dataset.jam==='1') && (!saved.startsWith('https://soundcloud.com/') || tools().dataset.sound==='1')){play(saved);return;}
    if(item.sound && tools().dataset.sound==='1'){play(item.sound);return;}
    const active=lookup=new AbortController();
    tab('full');
    const context=tools().querySelector('.recording-context');
    tools().dataset.edition=item.key;
    context.hidden=false;
    if(item.review){
      tools().dataset.review=item.review;
      context.querySelector('small').textContent='Замена заказа · запись может сразу заиграть';
    }
    context.querySelector('b').textContent=item.name;
    note().textContent='Определяем исполнителя и название…';
    reveal(field().closest('.library-bar'));
    try{
      const data=item.meta||await get({'song-name':item.key,market:item.market||'ru'},active);
      if(active.signal.aborted)return;
      if(!data.title)throw Error(data.error);
      context.querySelector('b').textContent=[data.artist,data.song].filter(Boolean).join(' — ');
      setField(data.title);
      remember().parentElement.hidden=!!item.review;
      await search(data);
    }catch{
      if(active.signal.aborted)return;
      setField('');
      remember().parentElement.hidden=!!item.review;
      note().textContent='Сервис не передал название. Введите исполнителя и песню или выберите «Мои MP3».';
      field().focus({preventScroll:true});
    }
  }
  window.addEventListener('listen-focus',()=>reveal(document.getElementById('music-player')));
  window.addEventListener('listen-chosen',()=>{lookup?.abort();clearTimeout(delay);forget();note().textContent='';});
  document.addEventListener('input',e=>{
    if(e.target!==field())return;
    reset();
    const text=e.target.value.trim();
    if(linkLike(text))forget();
    e.target.form.querySelector('button').textContent=linkLike(text)?'Включить':'Найти';
    if(!linkLike(text))delay=setTimeout(()=>search(),550);
    else if(e.inputType==='insertFromPaste')resolve(parseLink(text));
  });
  document.addEventListener('submit',e=>{
    if(e.target.matches('.listen-actions')){
      lookup?.abort();
      if(e.submitter?.value==='now'){
        const form=e.target;
        const key=row=>[...row.querySelectorAll('.result-name b,.result-name span')].map(n=>n.textContent.trim().toLowerCase()).join(' — ');
        const row=form.closest('article'),title=key(row);
        const list=[...results().querySelectorAll('.listen-actions')].filter(f=>key(f.closest('article'))===title);
        candidates=list.map(f=>f.elements.query.value).filter((url,i,all)=>all.filter(s=>s.split(':')[0]===url.split(':')[0]).length===1);
      }
      return;
    }
    if(!e.target.matches('.unified-search'))return;
    e.preventDefault();
    const text=field().value.trim();
    if(linkLike(text))resolve(parseLink(text));
    else if(text.length<2)note().textContent='Введите хотя бы два символа.';
    else search();
  },true);
  document.addEventListener('click',e=>{
    const button=e.target.closest('button');if(!button)return;
    const data=button.dataset;
    if(data.openDialog==='song-add'){field().scrollIntoView({block:'center'});field().focus();field().select();}
    if(button.matches('[data-release-link]')){reset();forget();tab('all');setField('');field().focus();}
    if(button.matches('.library-bar [data-scope]')){
      tab(data.scope);
      if(['all','ru'].includes(data.scope))forget();
      if(linkLike(field().value.trim()))setField('');
      field().focus();search();
    }
    if(data.edition){
      resolve({key:data.edition,name:data.edition.startsWith('dz:')?'Deezer':'Apple Music',meta:{artist:data.by,song:data.label,
        title:(data.by+' '+data.label).trim().slice(0,90),duration:Number(data.seconds)||0}});
    }
    if(data.findFavorite){
      button.closest('dialog').close();
      resolve(parseLink(data.findFavorite));
    }
    if(data.review){
      if(tools().dataset.sound==='1'){
        window.dispatchEvent(new CustomEvent('local-listen',{detail:{sound:data.review,title:data.label,name:data.by||'SoundCloud',cover:button.closest('article').querySelector('img')?.src}}));
      }else{
        const link=parseLink(data.playLink);
        if(!link)return;
        resolve({...link,review:data.review,meta:{artist:data.by,song:data.label,title:(data.by+' '+data.label).trim().slice(0,90)}});
      }
    }
    if(data.taste){
      const dialog=document.querySelector('#mix-dialog'), picker=dialog.querySelector('streops-artists');
      dialog.showModal();picker.search.value=data.taste;
      picker.search.dispatchEvent(new Event('input'));
      picker.suggested=picker.byName.get(data.taste.toLowerCase());
      picker.addTyped();
    }
  });
})();
