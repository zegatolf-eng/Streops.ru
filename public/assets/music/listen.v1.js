'use strict';
(() => {
  const field=()=>document.querySelector('.unified-search [name=query]');
  if(!field())return;
  const note=()=>document.querySelector('.search-note');
  const results=()=>document.getElementById('ru-results');
  let delay,lookup;
  const reset=()=>{clearTimeout(delay);lookup?.abort();results().replaceChildren();note().textContent='';};
  const isArtist=()=>document.querySelector('[data-scope=artists]').getAttribute('aria-pressed')==='true';
  async function artists(text,id='',offset=0){
    if(!offset)reset();
    lookup?.abort();
    const active=lookup=new AbortController();
    note().textContent=id?'Загружаем записи…':'Ищем исполнителей…';
    try{
      const data=await get({'catalog-search':text,scope:'artists','artist-id':id,offset},active);
      if(data.error){note().textContent=data.error;return;}
      if(offset)results().querySelector('[data-offset]')?.remove();
      if(id&&!offset){
        const back=document.createElement('button');
        back.className='button';back.type='button';back.textContent='← Исполнители · '+text;
        back.onclick=()=>search();results().append(back);
      }
      results().insertAdjacentHTML('beforeend',data.html);
      note().textContent=data.html?'':'Нет совпадений.';
    }catch{if(!active.signal.aborted)note().textContent='Не удалось получить записи.';}
  }
  async function get(params,active){
    const res=await fetch('/panel/music?'+new URLSearchParams(params),{signal:active.signal,cache:'no-store'});
    if(!res.ok)throw Error();
    const data=await res.json();
    if(active.signal.aborted)throw Error();
    return data;
  }

  async function search(){
    reset();
    const text=field().value.trim();
    if(!text||text.length>90||text.includes('://'))return;
    if(isArtist())return artists(text);
    if(text.length<2)return;
    const active=lookup=new AbortController();
    note().textContent='Ищем треки…';
    try{
      const data=await get({'catalog-search':text},active);
      results().innerHTML=data.more||'';
      note().textContent=data.hint||data.error||(data.count?'':'Нажмите «Слушать» для поиска на YouTube.');
    }catch{if(!active.signal.aborted)note().textContent='Нажмите «Слушать» для поиска на YouTube.';}
  }
  document.addEventListener('submit',e=>{
    if(e.target.matches('.listen-actions')){clearTimeout(delay);lookup?.abort();}
  },true);
  field().addEventListener('input',()=>{reset();delay=setTimeout(search,isArtist()?700:450);});
  field().form.addEventListener('submit',e=>{
    clearTimeout(delay);lookup?.abort();
    if(isArtist()){e.preventDefault();e.stopPropagation();search();}
  });
  window.addEventListener('listen-focus',()=>document.getElementById('music-player').scrollIntoView({block:'center'}));
  document.addEventListener('click',e=>{
    const button=e.target.closest('button');if(!button)return;
    const data=button.dataset;
    if(data.scope){
      for(const b of document.querySelectorAll('.library-bar [data-scope]'))b.setAttribute('aria-pressed',String(b===button));
      field().placeholder=isArtist()?'Имя исполнителя':'Название песни или ссылка';
      field().form.querySelector('button').textContent=isArtist()?'Показать':'Слушать';
      field().focus();search();
    }
    if(data.artistId)return artists(data.name,data.artistId,Number(data.offset)||0);
    if(data.openDialog==='song-add'||data.findFavorite){
      if(isArtist())document.querySelector('[data-scope=all]').click();
      if(data.findFavorite){
        button.closest('dialog').close();
        field().value=button.closest('.event-row').querySelector('b').textContent;search();
      }
      field().focus();field().select();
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
