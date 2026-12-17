'use strict';
(() => {
 const account=document.querySelector('.air-account');
 if(account){
   document.addEventListener('click',e=>{if(!account.contains(e.target))account.open=false});
   document.addEventListener('keydown',e=>{if(e.key==='Escape'&&account.open){account.open=false;account.querySelector('summary').focus()}});
   const current=document.querySelector('.airbar nav [aria-current]');
   if(current)current.parentElement.scrollLeft=Math.max(0,current.offsetLeft-current.parentElement.offsetLeft-24);
 }
 const chat=document.getElementById('chat-lines'), field=document.getElementById('air-find'),pause=document.getElementById('air-pause'),hits=document.getElementById('air-hits');
 if(!field||!chat||!pause||!hits)return;
 let paused=false;
 function refresh(){
   const q=field.value.trim().toLocaleLowerCase('ru');
   chat.toggleAttribute('data-paused',paused||!!q);
   let count=0;
   for(const el of chat.children){
     const match=!q||(el.matches('.chat-line')&&(el.textContent+' '+(el.dataset.text||'')).toLocaleLowerCase('ru').includes(q));
     el.hidden=!match;
     if(match)count++;
   }
   hits.hidden=!q;
   hits.textContent=q?'В загруженном чате найдено сообщений — '+count:'';
   pause.textContent=paused||q?'К новым ↓':'Пауза прокрутки';
   pause.setAttribute('aria-pressed',String(paused||!!q));
 }
 field.addEventListener('input',refresh);
 pause.addEventListener('click',()=>{
   paused=!(paused||field.value.trim());field.value='';refresh();
   if(!paused)chat.scrollTop=chat.scrollHeight;
 });
 new MutationObserver(refresh).observe(chat,{childList:true});
})();
