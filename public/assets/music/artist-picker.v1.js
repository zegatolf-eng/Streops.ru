'use strict';
(() => {
  const lower=value=>value.trim().toLowerCase().replaceAll('ё','е');
  const compact=value=>lower(value).normalize('NFKD').replace(/[^\p{L}\p{N}]+/gu,'');
  const letters={а:'a',б:'b',в:'v',г:'g',д:'d',е:'e',ж:'zh',з:'z',и:'i',й:'y',к:'k',л:'l',м:'m',н:'n',о:'o',п:'p',р:'r',с:'s',т:'t',у:'u',ф:'f',х:'kh',ц:'ts',ч:'ch',ш:'sh',щ:'sch',ъ:'',ы:'y',ь:'',э:'e',ю:'yu',я:'ya'};
  const latin=value=>value.replace(/[а-я]/g,ch=>letters[ch]);
  const keys=name=>{const key=compact(name);return [...new Set([key,latin(key)])].filter(Boolean);};

  const words=name=>lower(name).match(/[\p{L}\p{N}]+/gu)?.filter(w=>!['и','and','i'].includes(w)).map(w=>latin(compact(w))).sort().join(' ')||'';
  const covers=new Map();
  function online(name){
    const key=lower(name);
    if(!covers.has(key)){
      const request=fetch('/panel/music?artists=1&catalog-search='+encodeURIComponent(name))
        .then(r=>r.json()).then(data=>data.artists||[]).catch(()=>[]);
      covers.set(key,request);
      if(covers.size>80)covers.delete(covers.keys().next().value);
    }
    return covers.get(key);
  }
  let attempts=[];
  const artwork=new IntersectionObserver(entries=>{
    for(const {target,isIntersecting} of entries){
      if(!isIntersecting)continue;
      artwork.unobserve(target);
      const img=target.querySelector('img');
      const name=img.dataset.artist;
      attempts=attempts.filter(t=>Date.now()-t<60000);
      if(!covers.has(lower(name))){
        if(attempts.length>=(img.dataset.priority?14:6))continue;
        attempts.push(Date.now());
      }
      online(name).then(items=>{
        const hit=items.find(item=>item.cover && compact(item.name)===compact(name));
        if(hit && target.isConnected && img.src!==hit.cover){
          img.onerror=()=>{img.hidden=true;};
          img.src=hit.cover;img.hidden=false;
        }
      });
    }
  });
  // Bounded edit distance with adjacent transpositions. Only used after exact and partial matches.
  function closeTo(a,b,limit){
    if(Math.abs(a.length-b.length)>limit)return false;
    let before,prev=Array.from({length:b.length+1},(_,i)=>i);
    for(let i=1;i<=a.length;i++){
      const row=[i];
      let best=i;
      for(let j=1;j<=b.length;j++){
        let cost=Math.min(prev[j]+1,row[j-1]+1,prev[j-1]+Number(a[i-1]!==b[j-1]));
        if(i>1 && j>1 && a[i-1]===b[j-2] && a[i-2]===b[j-1])cost=Math.min(cost,before[j-2]+1);
        row.push(cost);
        best=Math.min(cost,best);
      }
      if(best>limit)return false;
      before=prev;
      prev=row;
    }
    return prev[b.length]<=limit;
  }
  function rank(entry,queries){
    let best=Infinity;
    for(const word of entry.keys){
      for(const q of queries){
        if(word===q)return 0;
        if(word.startsWith(q))best=Math.min(best,1);
        else if(word.includes(q))best=Math.min(best,2);
        else if(best>2 && q.length>=4 && q.length<=64 && closeTo(word,q,q.length>=8?2:1))best=3;
      }
    }
    return best;
  }
  const element=(tag,cls,text)=>{
    const node=document.createElement(tag);
    if(cls)node.className=cls;
    if(text)node.textContent=text;
    return node;
  };
  let directory;
  function loadDirectory(){
    return directory??=fetch('/assets/music/russian.v1.json?v=182').then(response=>{
      if(!response.ok)throw Error();
      return response.json();
    }).then(list=>{
      if(!Array.isArray(list)||!list.length)throw Error();
      return list;
    }).catch(()=>{directory=null;return null;});
  }
  class ArtistPicker extends HTMLElement {
    connectedCallback(){
      if(this.pool)return;
      this.pool=JSON.parse(this.dataset.pool);
      this.tab='catalog';
      this.search=this.querySelector('[name=extra]');
      this.add=this.querySelector('[data-artist-add]');
      this.activeSearch=(term,seq)=>this.isConnected && this.closest('dialog')?.open &&
        this.search.value.trim()===term && seq===this.seq && !this.touched;
      this.findMissing=async(term,seq)=>{
        if(this.dataset.luna!=='1' || !this.activeSearch(term,seq) || this.results.length ||
           compact(term).length<3 || !/\p{L}/u.test(term))return;
        this.notice.textContent='Ищем исполнителя…';
        const form=this.closest('form');
        const body=new FormData();
        for(const key of ['csrf','context'])if(form.elements[key])body.set(key,form.elements[key].value);
        body.set('action','artist-ai');body.set('term',term);body.set('musicAjax','1');
        try{
          const result=await fetch(form.getAttribute('action'),{method:'POST',body});
          const {names}=await result.json();
          if(!this.activeSearch(term,seq))return;
          if(!names?.length)throw Error();
          this.pool.matches=names;
          this.aiTerm=term;
          this.notice.textContent='';
          this.index();this.render();
        }catch{
          if(this.activeSearch(term,seq))this.notice.textContent='Можно добавить имя вручную.';
        }finally{if(this.notice.textContent==='Ищем исполнителя…' && this.seq===seq)this.notice.textContent='';}
      };
      this.seq=0;
      this.grid=this.querySelector('.artist-grid');
      this.notice=this.querySelector('.artist-notice');
      this.values=this.querySelector('[data-artist-values]');
      this.selected=new Set([...this.values.querySelectorAll('input[type=hidden][name="artists[]"]')].map(node=>node.value));
      const summary=element('div','taste-selection');
      this.tags=element('div','taste-tags');
      this.tags.setAttribute('aria-label','Выбранные исполнители');
      this.resetList=element('button','taste-reset','Очистить');
      this.resetList.type='button';
      this.resetList.addEventListener('click',()=>{
        if(this.previous){
          this.selected=this.previous;this.previous=null;
        }else{
          this.previous=new Set(this.selected);this.selected.clear();
        }
        this.touched=true;this.notice.textContent='';this.render();
      });
      summary.append(this.tags,this.resetList);
      this.querySelector('.artist-toolbar').after(summary);
      this.lookupButton=element('button','taste-lookup','Уточнить через AI · 1 запрос');
      this.lookupButton.type='button';this.lookupButton.hidden=true;
      this.querySelector('.artist-empty').after(this.lookupButton);
      this.lookupButton.addEventListener('click',async()=>{
        this.lookupButton.hidden=true;
        await this.findMissing(this.search.value.trim(),this.seq);
      });
      this.index();
      this.render();
      loadDirectory().then(list=>{
        if(!this.isConnected)return;
        if(!list){this.notice.textContent='Доступна часть каталога. Вы можете добавить имя вручную.';return;}
        this.pool.catalog=list;
        this.index();
        this.render();
      });
      this.search.addEventListener('input',()=>{
        this.notice.textContent='';
        this.touched=false;
        this.render();
        clearTimeout(this.lookup);
        const q=this.search.value.trim(),seq=++this.seq;
        if(q.length>=3 && q.length<=64 && !/[,;:/]/.test(q) && !this.exact){
          this.lookup=setTimeout(async()=>{
            if(!this.activeSearch(q,seq) || this.exact)return;
            const [artists]=await Promise.all([online(q),loadDirectory()]);
            if(!this.activeSearch(q,seq) || this.exact)return;
            const found=artists.filter(item=>Number.isFinite(rank({keys:keys(item.name)},keys(q))) ||
              (words(q).includes(' ') && words(q)===words(item.name)));
            if(found.length){
              this.pool.online=found.map((item,i)=>({...item,term:q,order:i}));
              this.index();this.render();
            }
            this.lookupButton.hidden=!!this.results.length || this.dataset.luna!=='1' || compact(q).length<3;
          },650);
        }
      });
      this.search.addEventListener('keydown',e=>{
        if(e.isComposing)return;
        if(e.key==='ArrowDown'){e.preventDefault();this.grid.querySelector('input')?.focus();}
        if(e.key==='Enter'){e.preventDefault();this.addTyped();}
      });
      this.add.addEventListener('click',()=>this.addTyped());
      this.addEventListener('click',e=>{
        const tab=e.target.closest('[data-artists]');
        if(tab)this.switch(tab.dataset.artists);
        if(e.target.closest('[data-load-artists]'))this.appendCards();
      });
      this.grid.addEventListener('scroll',()=>{
        if(this.grid.scrollTop+this.grid.clientHeight>=this.grid.scrollHeight-60 && this.shown<this.results.length)this.appendCards();
      },{passive:true});
      this.grid.addEventListener('change',e=>{
        const field=e.target;
        if (field.type!=='checkbox' || !this.grid.contains(field) || !this.byName.has(lower(field.value))) return;
        if(!field.matches('.artist-card input'))return;
        this.previous=null;this.touched=true;
        this.notice.textContent='';
        if(field.checked){
          if(this.selected.size===20){field.checked=false;this.notice.textContent='Выбрано 20 артистов. Снимите отметку с одного, чтобы выбрать другого.';return;}
          this.selected.add(field.value);
        }else this.selected.delete(field.value);
        this.sync();
        if(!this.search.value.trim() && this.tab==='mine')this.render();
      });
    }
    index(){
      this.entries=new Map();
      this.byName=new Map();
      this.groups={};
      const collect=(group,value)=>{
        const item=typeof value==='string'?{name:value}:value;
        const key=lower(item.name);
        let entry=this.byName.get(key);
        if(!entry){
          entry={name:item.name,records:{},words:[item.name,...(item.aliases||[])].map(words),keys:[...new Set([item.name,...(item.aliases||[])].flatMap(keys))]};
          this.entries.set(key,entry);
          this.byName.set(key,entry);
          for(const alias of item.aliases||[])this.byName.set(lower(alias),entry);
        }
        entry.records[group]=item;
        return entry;
      };
      for(const [group,items] of Object.entries(this.pool)){
        this.groups[group]=[...new Set(items.map(item=>collect(group,item)))];
      }
      this.selected=new Set([...this.selected].map(name=>collect('mine',name).name));
    }
    sync(){
      this.tags.replaceChildren();
      if(!this.selected.size)this.tags.textContent='Пока никто не выбран';
      for(const name of this.selected){
        const tag=element('button','taste-tag',name+' ×');
        tag.type='button';tag.setAttribute('aria-label','Убрать '+name);
        tag.addEventListener('click',()=>{
          this.selected.delete(name);this.previous=null;this.touched=true;
          this.notice.textContent='';this.render();this.search.focus();
        });
        this.tags.append(tag);
      }
      this.resetList.hidden=!this.selected.size&&!this.previous;
      this.resetList.textContent=this.previous?'Отменить очистку':'Очистить';

      this.querySelector('[data-artist-count]').textContent=this.selected.size;
      this.closest('form').querySelector('[data-artist-summary]').textContent='Выбрано '+this.selected.size+' из 20';
      this.values.replaceChildren(...[...this.selected].map(name=>{
        const input=document.createElement('input');
        input.type='hidden';input.name='artists[]';input.value=name;
        return input;
      }));
    }
    switch(group){
      this.seq++;clearTimeout(this.lookup);
      this.tab=group;
      this.search.value='';
      this.touched=false;
      this.notice.textContent='';
      this.render();
    }
    render(){
      const query=this.search.value.trim();
      this.lookupButton.hidden=true;
      const terms=keys(query);
      const sorted=words(query);
      this.exact=false;

      let caption='';
      for(const tab of this.querySelectorAll('[data-artists]')){
        const active=tab.dataset.artists===this.tab;
        tab.setAttribute('aria-pressed',String(active && !query));
        if(active)caption=tab.dataset.caption;
      }
      if(query){
        const matched=[];
        if(terms.length && !/[,;]/.test(query)){
          for(const entry of this.entries.values()){
            const score=sorted.includes(' ') && entry.words.includes(sorted)?0:rank(entry,terms);
            if(Number.isFinite(score))matched.push({entry,score});
          }
        }
        const popular=({records:r})=>Math.min(r.ru?.rank??Infinity,r.us?.rank??Infinity,
          r.online?.order!=null?200+r.online.order:Infinity,r.catalog?300:500);
        matched.sort((a,b)=>a.score-b.score || popular(a.entry)-popular(b.entry));
        this.results=matched.map(match=>match.entry);
        for(const entry of this.groups.online||[]){
          if(entry.records.online.term===query && !this.results.includes(entry))this.results.push(entry);
        }
        const exact=this.exact=matched[0]?.score===0;
        caption=exact?'Точное совпадение':matched.length?'Поиск по всем спискам · найдено '+matched.length:'Поиск по всем спискам';
        if(exact && matched.length>1)caption+=' и похожие имена';
        this.suggested=matched[0]?.entry;
        this.alternatives=[];
        if(exact){
          const tokens=new Set(this.suggested.words.flatMap(v=>v.split(' ')).filter(t=>t.length>=4));
          this.alternatives=[...this.entries.values()].filter(e=>!this.results.includes(e) &&
            e.words.some(v=>v.split(' ').some(t=>tokens.has(t)))).sort((a,b)=>popular(a)-popular(b)).slice(0,6);
        }
        if(this.aiTerm===query && this.groups.matches?.length){
          this.suggested=this.groups.matches[0];
          this.results=[this.suggested];
          this.alternatives=this.groups.matches.slice(1).sort((a,b)=>popular(a)-popular(b));
          caption='Возможно, вы искали';
        }
      }else{
        this.results=this.tab==='mine'?[...this.selected].map(name=>this.byName.get(lower(name))):this.groups[this.tab];
        if(this.tab==='catalog')caption+=' · всего '+this.results.length;
        this.suggested=null;
      }
      this.querySelector('.artist-caption').textContent=caption;
      this.add.hidden=!query;
      this.add.textContent=this.exact?'Выбрать':'Добавить имя';
      this.add.title=this.exact?'Выбрать '+this.suggested.name:'Добавить своё имя';
      const empty=this.querySelector('.artist-empty');
      empty.hidden=this.results.length>0;
      empty.textContent=query?'Нажмите «Добавить», чтобы сохранить своё имя или несколько имён через запятую.':'Выберите артистов из каталога или добавьте их через поиск.';
      this.grid.hidden=!this.results.length;
      this.releaseImages();
      this.grid.replaceChildren();
      this.grid.scrollTop=0;
      this.shown=0;
      this.appendCards();
      this.sync();
    }
    appendCards(){
      this.grid.querySelector('[data-load-artists]')?.remove();
      const fragment=document.createDocumentFragment();
      for(const entry of this.results.slice(this.shown,this.shown+36)){
        fragment.append(this.card(entry));
        this.shown++;
      }
      if(this.shown<this.results.length){
        const more=element('button','button artist-more','Показать ещё');
        more.type='button';more.dataset.loadArtists='';
        fragment.append(more);
      }else if(this.suggested && (this.exact || this.results.length<=3)){
        if(this.alternatives?.length){
          fragment.append(element('div','artist-also','Похожие имена'));
          for(const entry of this.alternatives)fragment.append(this.card(entry));
        }
        const also=(this.suggested.records.catalog?.related||[]).map(name=>this.byName.get(lower(name)))
          .filter(item=>item && !this.results.includes(item) && !this.alternatives.includes(item)).slice(0,6);
        if(also.length){
          fragment.append(element('div','artist-also','Похожие исполнители · '+this.suggested.name));
          for(const entry of also)fragment.append(this.card(entry));
        }
      }
      this.grid.append(fragment);
    }
    releaseImages(){this.grid.querySelectorAll('.artist-record').forEach(art=>artwork.unobserve(art));}
    disconnectedCallback(){clearTimeout(this.lookup);this.releaseImages();}
    card(entry){
      const {name,records}=entry;
      const record=(!this.search.value.trim() && records[this.tab])||records.catalog||records.ru||records.us||records.online||{};
      const label=element('label','artist-card');
      label.title=name;
      const field=document.createElement('input');
      field.type='checkbox';field.value=name;field.checked=this.selected.has(name);
      field.setAttribute('aria-label',name);
      const poster=element('span','artist-poster');
      const letter=element('i','',[...name][0]?.toUpperCase());
      letter.setAttribute('aria-hidden','true');
      poster.append(letter);
      const photo=records.catalog?.photo;
      const url=record.cover||records.online?.cover||records.ru?.cover||records.us?.cover||(photo?'https://is1-ssl.mzstatic.com/image/thumb/'+photo+'/300x300bb.jpg':'');
      {
        const art=element('span','artist-record');
        const image=new Image(300,300);
        image.alt='';image.loading='lazy';image.decoding='async';image.referrerPolicy='no-referrer';
        image.dataset.artist=name;
        if(records.matches || this.suggested===entry)image.dataset.priority='1';
        image.onerror=()=>{image.hidden=true;if(art.isConnected)artwork.observe(art);};
        if(url)image.src=url;
        else {image.hidden=true;artwork.observe(art);}
        art.append(image);
        if(record.rank)art.append(element('span','artist-rank','#'+record.rank));
        poster.append(art);
      }
      const text=element('span','artist-label');
      const longest=Math.max(...name.split(/\s+/u).map(part=>part.length));
      if(longest>=11)text.classList.add('artist-long');
      text.append(element('b','',name));
      const extra=record.track||records.catalog?.aliases?.[0];
      if(extra && compact(extra)!==compact(name))text.append(element('span','',extra));
      poster.append(text);
      label.append(field,poster);
      return label;
    }
    addTyped(){
      const query=this.search.value.trim();
      if(!query)return true;
      const names=this.exact && this.suggested?[this.suggested.name]:query.split(/[,;\n]+/).map(s=>s.trim()).filter(Boolean);
      const next=new Set(this.selected);
      for(const name of names)next.add(this.byName.get(lower(name))?.name||name);
      if(!names.length || names.some(n=>[...n].length>64 || n.includes('://')) || next.size>20){
        this.notice.textContent=next.size>20?'Можно выбрать до 20 артистов.':'Укажите имя до 64 символов без ссылок.';
        this.search.focus();return false;
      }
      this.previous=null;
      this.selected=next;
      this.index();
      this.switch('catalog');this.search.focus();
      return true;
    }
    prepare(body){
      if(this.search.value.trim() && !this.touched){
        this.notice.textContent='Выберите исполнителя, добавьте имя или очистите поиск перед сохранением.';
        this.search.focus();return false;
      }
      body.delete('extra');
      body.delete('artists[]');
      for(const name of this.selected)body.append('artists[]',name);
      return true;
    }
  }
  customElements.define('streops-artists',ArtistPicker);
})();
