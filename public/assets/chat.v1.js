'use strict';
(() => {
  const feed=document.querySelector('#chat-lines');
  if (!feed) return;
  const input=document.querySelector('.chat-form input[name="message"]');
  const reply=document.createElement('input');
  reply.name='reply_to';
  reply.type='hidden';
  const banner=document.createElement('button');
  banner.type='button';
  banner.className='chat-reply';
  banner.hidden=true;
  input?.form.prepend(reply,banner);
  function clearReply() { reply.value=''; banner.hidden=true; }
  banner.onclick=()=>{clearReply();input.focus();};
  const menu=document.createElement('div');
  menu.className='chat-popup';
  menu.hidden=true;
  document.body.append(menu);
  let selected, timer, suppress=false;
  function close() {menu.hidden=true;selected=null;}
  function item(label,action) {
    const button=document.createElement('button');
    button.type='button';
    button.textContent=label;
    button.onclick=()=>{close();action();};
    menu.append(button);
  }
  function open(line,x,y) {
    clearTimeout(timer);
    selected=line;
    const author=line.querySelector('b a');
    const nick=author?.textContent||line.querySelector('b').textContent;
    menu.replaceChildren();
    if (input && line.dataset.message) item('Ответить',()=>{
      reply.value=line.dataset.message;
      banner.textContent='Ответ для '+nick+' · Отменить ×';
      banner.hidden=false;
      input.focus();
    });
    if (input) item('Упомянуть',()=>{
      input.setRangeText('@'+nick+' ',input.selectionStart,input.selectionEnd,'end');
      input.focus();
    });
    item('Копировать сообщение',async()=>{
      try {await navigator.clipboard.writeText(line.dataset.text);}
      catch {
        const range=document.createRange();
        range.selectNodeContents(line.querySelector('p'));
        getSelection().removeAllRanges();getSelection().addRange(range);
      }
    });
    if (author) item('Карточка зрителя',()=>author.click());
    menu.hidden=false;
    menu.style.left=Math.max(4,Math.min(x,innerWidth-menu.offsetWidth-6))+'px';
    menu.style.top=Math.max(4,Math.min(y,innerHeight-menu.offsetHeight-6))+'px';
    menu.firstElementChild.focus({preventScroll:true});
  }
  feed.addEventListener('contextmenu',event=>{
    const line=event.target.closest('.chat-line');
    if (!line) return;
    event.preventDefault();
    open(line,event.clientX,event.clientY);
  });
  feed.addEventListener('pointerdown',event=>{
    suppress=false;
    const line=event.target.closest('.chat-line');
    if (event.pointerType==='touch' && line) timer=setTimeout(()=>{
      suppress=true;open(line,event.clientX,event.clientY);
    },520);
  });
  for (const type of ['pointerup','pointercancel','pointermove']) feed.addEventListener(type,()=>clearTimeout(timer));
  feed.addEventListener('click',event=>{
    if (suppress) {event.preventDefault();event.stopPropagation();suppress=false;}
  },true);
  document.addEventListener('pointerdown',e=>{if(!menu.contains(e.target)) close();});
  document.addEventListener('keydown',e=>{
    if(e.key==='Escape'){
      if(!menu.hidden){selected?.querySelector('a')?.focus();close();}
      else if(e.target===input) clearReply();
    }
  });
  feed.addEventListener('scroll',close);
  const palette=['#c1afff','#77dbc5','#eba5c3','#efbb78','#99caff','#b7df8b'];
  const channel=(feed.dataset.channel||'').toLowerCase();
  function prepare(line){
    const text=line.dataset.text||'';
    const author=line.querySelector('b');
    if (author) author.style.color=palette[Number(line.dataset.twitchUser)%palette.length];
    const mentions=text.toLowerCase().match(/@[a-z0-9_]+/g)||[];
    if(channel && mentions.includes('@'+channel)) line.classList.add('mention');
    const time=line.querySelector('small');
    if(time && time.textContent.length>5){time.title=time.textContent;time.textContent=time.textContent.slice(-5);}
  }
  feed.querySelectorAll('.chat-line').forEach(prepare);
  new MutationObserver(records=>{
    for(const record of records) for(const el of record.addedNodes) if(el.matches?.('.chat-line')) prepare(el);
    if(selected && !selected.isConnected) close();
  }).observe(feed,{childList:true});
})();
