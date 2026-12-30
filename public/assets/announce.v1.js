'use strict';
(()=>{
 const form=document.querySelector('.telegram-draft-form'),card=document.querySelector('.telegram-card');
 if(!form||!card)return;
 const e=form.elements, vars=JSON.parse(card.dataset.sample), text=document.querySelector('#telegram-preview-text'), button=document.querySelector('#telegram-preview-button'), photo=document.querySelector('#telegram-preview-photo');
 const refresh=()=>{
   text.textContent=e.message.value.replace(/\[\[emoji:\d{1,20}\]\]/g,'✨').replace(/\{[^{}]+\}/g,k=>vars[k]??k);
   button.textContent=(e.button_icon.value?'✨ ':'')+(e.button.value||'Смотреть эфир')+' ↗';
   button.hidden=!e.button_on.checked;
   button.dataset.style=e.button_style.value;
   photo.hidden=e.photo_mode.value==='none';
   photo.textContent=e.photo_mode.value==='stream'?'Превью трансляции Twitch':(e.photo_url.value?'Ваше изображение по ссылке':'Добавьте ссылку на изображение');
   e.photo_url.disabled=e.photo_mode.value!=='url';
   e.message.maxLength=e.photo_mode.value==='none'?1800:850;
 };
 form.addEventListener('input',refresh);form.addEventListener('change',refresh);refresh();
})();
