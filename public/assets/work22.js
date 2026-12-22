(()=>{
 const scale=document.getElementById('ui-scale');
 if(scale){
   function apply(v){
     scale.value=['80','90','100'].includes(v)?v:'80';
     document.body.dataset.scale=scale.value;
   }
   apply('80');
   try{apply(localStorage.getItem('streops-scale'))}catch{}
   scale.onchange=()=>{apply(scale.value);try{localStorage.setItem('streops-scale',scale.value)}catch{}};
   window.addEventListener('storage',e=>{if(e.key==='streops-scale')apply(e.newValue)});
 }
 function paint(root,d){
   const set=(k,v)=>root.style.setProperty('--w-'+k,v);
   for(const k of ['fg','bg','nick','border'])set(k,d[k]);
   for(const k of ['size','stroke','gap','radius','badgeSize'])set(k,d[k]+'px');
   set('fill',d.bg+Math.round(d.alpha*2.55).toString(16).padStart(2,'0'));
   set('font',({mono:'monospace',serif:'Georgia,serif',sans:'Manrope,Arial,sans-serif'})[d.font]);
   root.dataset.edge=d.edge;
   for(const k of ['names','badges','clock','inline','shadow'])root.classList.toggle('w-'+k,!!Number(d[k]));
   const lines=root.querySelectorAll('.chat-line');
   lines.forEach((line,i)=>{
     line.hidden=i<lines.length-d.lines;
     const c=line.dataset.nick22;
     line.style.setProperty('--w-name',Number(d.native)&&/^#[0-9a-f]{6}$/i.test(c)?c:d.nick);
   });
 }
 const obs=document.querySelector('#obs[data-kind="chat"]');
 if(obs){
   const render=()=>{
      const spec=obs.querySelector('[data-design22]');
      if(spec){obs.classList.add('chat22');paint(obs,JSON.parse(spec.dataset.design22))}
   };
   new MutationObserver(render).observe(obs,{childList:true});
   render();
 }
 function card(el,d){
   paint(el,d);
   for(const k of ['padding','art'])el.style.setProperty('--w-'+k,(Number(d[k])||0)+'px');
   el.dataset.layout=d.layout;
   el.dataset.align=d.align;
   el.hidden=el.dataset.idle==='1' && !!Number(d.hideIdle);
   for(const part of el.querySelectorAll('[data-part]')){
     const key=part.dataset.part;
     part.hidden=key==='label' && (el.dataset.idle==='1'||!el.querySelector('strong'))?false:
       key==='title'&&el.classList.contains('obs-track')?false:!Number(d[key]);
   }
   for(const block of el.querySelectorAll('.studioStats,.studioTag'))
     block.hidden=!block.querySelector('[data-part]:not([hidden])');
 }
 const overlay=document.querySelector('#obs:not([data-kind="chat"])');
 if(overlay){
   const sync=()=>{
     const el=overlay.querySelector('[data-studio]');
     if(el)card(el,JSON.parse(el.dataset.studio));
   };
   new MutationObserver(sync).observe(overlay,{childList:true});
   sync();
 }
 const sample=document.querySelector('#sample22');
 if(sample?.dataset.preview)paint(sample,JSON.parse(sample.dataset.preview));
 const example=document.querySelector('.preview22 [data-studio]');
 if(example)card(example,JSON.parse(example.dataset.studio));
 if(example||overlay?.dataset.kind==='stream'){
   let prev,start;
   setInterval(()=>{
     const node=document.querySelector('[data-elapsed]');
     if(!node||node.hidden)return;
     if(node!==prev){prev=node;start=performance.now()}
     const t=Number(node.dataset.elapsed)+Math.floor((performance.now()-start)/1000);
     node.textContent=[Math.floor(t/3600),Math.floor(t/60)%60,t%60].map(n=>String(n).padStart(2,'0')).join(':');
   },500);
 }
 const f=document.querySelector('.editor22');
 if(!f)return;
 const render=()=>{
    const d=Object.fromEntries(new FormData(f));
    if(example)card(example,d);else if(sample)paint(sample,d);
 };
 f.addEventListener('reset',()=>requestAnimationFrame(render));
 f.addEventListener('input',render);render();
})();
document.getElementById('obsCopy')?.addEventListener('click',async()=>{
 const box=document.getElementById('obsAddress');
 const input=box.querySelector('input');
 const status=document.getElementById('obsCopyStatus');
 try {
   await navigator.clipboard.writeText(input.value);
   status.textContent='Ссылка скопирована';
 } catch {
   box.open=true;
   input.focus();
   input.select();
   status.textContent='Скопируйте выделенный адрес вручную';
 }
});

(()=>{const form=document.querySelector('.telegram-draft-form'),card=document.querySelector('.telegram-card');if(!form||!card)return;const vars=JSON.parse(card.dataset.sample);const render=()=>{document.getElementById('telegram-preview-text').textContent=form.elements.message.value.replace(/\{[^{}]+\}/g,key=>vars[key]??key);document.getElementById('telegram-preview-button').textContent=form.elements.button.value+' ↗'};form.addEventListener('input',render);})();
