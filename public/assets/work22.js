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
 const f=document.querySelector('.editor22');
 if(!f)return;
 const themes=f.querySelectorAll('[data-theme22]');
 const render=()=>{
    const d=Object.fromEntries(new FormData(f));
    paint(document.querySelector('#sample22'),d);
    themes.forEach(t=>t.setAttribute('aria-pressed',String(Object.entries(JSON.parse(t.dataset.theme22)).every(([k,v])=>String(d[k]??0)===String(v)))));
 };
 themes.forEach(t=>t.onclick=()=>{
    for(const [k,v] of Object.entries(JSON.parse(t.dataset.theme22))){
      const el=f.elements.namedItem(k);
      if(el.type==='checkbox')el.checked=!!v;else el.value=v;
    }
    render();
 });
 f.addEventListener('reset',()=>requestAnimationFrame(render));
 f.addEventListener('input',render);render();
})();
