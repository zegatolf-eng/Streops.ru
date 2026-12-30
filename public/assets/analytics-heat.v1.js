'use strict';
(() => {
  const targets = document.querySelectorAll('[data-stat]');
  if (!targets.length) return;
  const tip = document.createElement('div');
  tip.className = 'analytics-tooltip';
  tip.id = 'analytics-tooltip';
  tip.setAttribute('role','tooltip');
  tip.hidden = true;
  document.body.append(tip);
  let current = null, pinned = false;
  function show(el) {
    if (current && current !== el) current.removeAttribute('aria-describedby');
    current = el;
    el.setAttribute('aria-describedby',tip.id);
    tip.textContent = el.dataset.stat;
    tip.hidden = false;
    const rect = el.getBoundingClientRect();
    const left = Math.max(12, Math.min(rect.left + rect.width/2-tip.offsetWidth/2,innerWidth-tip.offsetWidth-12));
    let top = rect.top-tip.offsetHeight-9;
    if (top<8) top=rect.bottom+8;
    tip.style.left = left+'px';
    tip.style.top = Math.max(8,Math.min(top,innerHeight-tip.offsetHeight-8))+'px';
  }
  function hide() {
    current?.removeAttribute('aria-describedby');
    current=null; pinned=false; tip.hidden=true;
  }
  for (const el of targets) {
    el.removeAttribute('title');
    el.querySelector('title')?.remove();
    el.addEventListener('pointerenter',()=>{if(!pinned)show(el)});
    el.addEventListener('pointerleave',()=>{if(!pinned&&document.activeElement!==el)hide()});
    el.addEventListener('focus',()=>show(el));
    el.addEventListener('blur',()=>{if(current===el)hide()});
    el.addEventListener('click',()=>{if(pinned&&current===el)hide();else{pinned=true;show(el)}});
    el.addEventListener('keydown',e=>{if(e.key==='Escape')hide();else if(el.tagName.toLowerCase()==='rect'&&['Enter',' '].includes(e.key)){e.preventDefault();pinned=true;show(el)}});
  }
  document.addEventListener('pointerdown',e=>{if(!e.target.closest('[data-stat]'))hide()});
  addEventListener('resize',()=>{if(current)show(current)});
  addEventListener('scroll',()=>{if(current)show(current)},true);
})();
