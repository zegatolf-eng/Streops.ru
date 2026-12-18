'use strict';

function retryImage(img) {
  if(img.matches?.('.artist-record img')){img.hidden=true;return;}
  if (!img.matches?.('img[data-image-fallback]')) return;
  const fallback = img.dataset.imageFallback;
  if(img.matches('.track-art') && fallback!=='/assets/music/note-d99c28a867.webp')img.dataset.imageFallback='/assets/music/note-d99c28a867.webp';
  else delete img.dataset.imageFallback;
  img.src = fallback;
}
document.addEventListener('error', event => retryImage(event.target), true);
for (const img of document.querySelectorAll('img[data-image-fallback],.artist-record img')) {
  if (img.complete && !img.naturalWidth) retryImage(img);
}

const dashboard = document.querySelector('.dashboard');
const toggle = document.querySelector('#sidebar-toggle');
if (dashboard && toggle) {
  const applyMenu = (collapsed) => {
    dashboard.classList.toggle('collapsed', collapsed);
    toggle.setAttribute('aria-expanded', String(!collapsed));
    toggle.setAttribute('aria-label', collapsed ? 'Развернуть меню' : 'Свернуть меню');
  };
  try { applyMenu(localStorage.getItem('streops-menu') === 'collapsed'); } catch {}
  toggle.addEventListener('click', () => {
    const collapsed = !dashboard.classList.contains('collapsed');
    applyMenu(collapsed);
    try { localStorage.setItem('streops-menu', collapsed ? 'collapsed' : 'expanded'); } catch {}
  });
}

document.addEventListener('submit', (event) => {
  const prompt = event.target.dataset.confirm;
  if (prompt && !window.confirm(prompt)) event.preventDefault();
});

const widgetCopy = document.querySelector('#copy-widget');
widgetCopy?.addEventListener('click', async () => {
  const input = document.querySelector('#widget-url');
  try {
    await navigator.clipboard.writeText(input.value);
    widgetCopy.textContent = 'Скопировано';
  } catch {
    input.select();
  }
});

const chat = document.querySelector('#chat-lines');
const picker = document.querySelector('#chat-emote-picker');
const chatDelivery = document.querySelector('#chat-delivery-status');
const chatInput = document.querySelector('.chat-form input[name="message"]');
if (chat) chat.scrollTop = chat.scrollHeight;
const sidebarNotifications = document.querySelector('#unread');
const moderation = document.querySelector('#mod-live');
const obs = document.querySelector('#obs');
const obsClient = obs && window.obsstudio ? Array.from(crypto.getRandomValues(new Uint8Array(16)), n => n.toString(16).padStart(2,'0')).join('') : '';
let obsSeen=Date.now();
if (obsClient) {
  setInterval(()=>{
    if (Date.now()-obsSeen>22000) {
      obs.querySelector('[data-song]')?.remove();
      delete obs.dataset.snapshot;
    }
  },1000);
  window.addEventListener('streops-widget-ended',async event=>{
    const frame=obs.querySelector('[data-song]');
    if(!frame || frame.dataset.song!==event.detail || frame.dataset.ended) return;
    frame.dataset.ended='1';
    try {
      const result=await fetch(location.pathname+'?client='+obsClient,{method:'POST',body:new URLSearchParams({ended:event.detail,failed:obs.dataset.state==='failed'?'1':'0'})});
      if(!result.ok) throw Error();
    } catch {
      delete frame.dataset.ended;
      const retry=Number(frame.dataset.retry||0)+1;
      frame.dataset.retry=String(retry);
      if(retry<=3)setTimeout(()=>{
        if(frame.isConnected)window.dispatchEvent(new CustomEvent('streops-widget-ended',{detail:event.detail}));
      },1500*retry);
    }
  });
}
let musicRevision=0, musicVersion='';
const music = document.querySelector('#music-player');
const notices = document.querySelector('#notice-content');
let cursor = chat ? Number(chat.querySelector('[data-id]:last-child')?.dataset.id || 0) : 0;
let delay = 3500;
let active = Boolean(dashboard || obs);
let firstChat = true;
let activityFilter = '';
const activityButtons = document.querySelectorAll('[data-activity-filter]');
for (const button of activityButtons) {
  button.addEventListener('click', () => {
    activityFilter = button.dataset.activityFilter;
    document.querySelector('#activity')?.setAttribute('aria-busy', 'true');
    for (const other of activityButtons) other.setAttribute('aria-pressed', String(other === button));
  });
}

function updateClock() {
  const counter = document.querySelector('#duration');
  if (!counter?.dataset.start) return;
  const duration = Date.now() - Date.parse(counter.dataset.start);
  if (!Number.isFinite(duration)) return;
  const seconds = Math.max(0, Math.floor(duration / 1000));
  counter.textContent = [Math.floor(seconds / 3600), Math.floor(seconds / 60) % 60, seconds % 60]
    .map((part) => String(part).padStart(2, '0')).join(':');
}
if (document.querySelector('#stream-status')) {
  updateClock();
  setInterval(updateClock, 1000);
}

function replaceIfChanged(element, html) {
  if (element && typeof html === 'string' && element.dataset.snapshot !== html) {
    // A changed cover or title must never remount the same playing OBS source.
    const activeMedia=element===obs && element.querySelector('[data-song]');
    if(activeMedia){
      const updated=new DOMParser().parseFromString(html,'text/html');
      const info=updated.querySelector('.obs-track');
      if(info && activeMedia.dataset.song===updated.querySelector('[data-song]')?.dataset.song){
        element.querySelector('.obs-track')?.replaceWith(info);
        const plan=updated.querySelector('.fade-plan');
        if(plan)element.querySelector('.fade-plan')?.replaceWith(plan);
        element.dataset.snapshot=html;
        return;
      }
    }
    element.innerHTML = html;
    element.dataset.snapshot = html;
  }
}

let syncingTaste=false;
async function syncTaste(){
  const form=document.querySelector('#mix-picks form.mix-sync');
  if(!form || syncingTaste)return;
  syncingTaste=true;
  try{
    const response=await fetch(form.getAttribute('action'),{method:'POST',body:new FormData(form)});
    if(!response.ok || !(await response.json()).ok)throw Error();
    await refreshMixPicks(musicRevision);
  }catch{
    // Pending feedback is also processed by the worker.
  }
  finally{
    syncingTaste=false;
    const next=document.querySelector('#mix-picks form.mix-sync');
    if(next && next.elements.batch.value!==form.elements.batch.value)setTimeout(syncTaste,300);
  }
}
if(music)syncTaste();
async function refreshMixPicks(revision) {
  const target=document.getElementById('mix-picks');
  if(!target) return;
  try {
    const response=await fetch('/panel/music?picks=1',{cache:'no-store'});
    if(!response.ok) return;
    const data=await response.json();
    if(revision===musicRevision && data.channel===document.getElementById('music-player')?.dataset.channel && data.html) {
      target.outerHTML=data.html;
      syncTaste();
    }
  } catch { /* The manual refresh remains available. */ }
}
let signalFailures=0;
function connectionNotice(state){
  if(!location.pathname.startsWith('/panel'))return;
  let el=document.getElementById('connection-state');
  if(!state){el?.remove();return;}
  if(!el){
    el=document.createElement('aside');el.id='connection-state';el.setAttribute('role','status');
    el.innerHTML='<i class="signal-art cable" aria-hidden="true"></i><span></span>';
    document.body.append(el);
  }
  el.lastElementChild.textContent=state;
}
window.addEventListener('offline',()=>connectionNotice('Нет сети. Проверьте подключение.'));
window.addEventListener('online',()=>connectionNotice(''));
if(!navigator.onLine)connectionNotice('Нет сети. Проверьте подключение.');
async function poll() {
  if (!active) return;
  if (!document.hidden || obs || music) {
    try {
      const requestedActivity = activityFilter;
      const stream = chat ? 'stream' : moderation ? 'mod' : music ? 'music' : location.pathname === '/panel/notifications' ? 'notices' : '';
      const url = obs ? location.pathname + '?'+new URLSearchParams({data:'1',obsVersion:obs.dataset.version||'',client:obsClient,state:obs.dataset.state||'loading',position:obs.querySelector('[data-song]')?.dataset.position||'',duration:obs.querySelector('[data-song]')?.dataset.duration||'',listened:obs.querySelector('[data-song]')?.dataset.listened||'',song:obs.querySelector('[data-song]')?.dataset.song||''}) : '/api/live?' + new URLSearchParams({ mode: stream, homeVersion: document.querySelector('#home-music')?.dataset.version || '', after: cursor, activity: requestedActivity, catalog: picker?.dataset.catalog || '', before: new URLSearchParams(location.search).get('before') || '' });
      const revision = musicRevision;
      const version=music && !obs && musicVersion && !document.querySelector('#wave-live details[open],#music-player[data-local]')?'&musicVersion='+musicVersion:'';
      const response = await fetch(url+version, { cache: 'no-store', signal: globalThis.AbortSignal?.timeout?.(30000) });
      if (response.status === 401 || (obs && response.status === 404)) {
        active = false;
        if(!obs)connectionNotice('Сессия истекла. Войдите снова.');
        if (chatDelivery) chatDelivery.textContent='Сессия истекла. Войдите снова.';
        if (obs) obs.textContent = 'Виджет недоступен';
        else if (sidebarNotifications) sidebarNotifications.textContent = '—';
        return;
      }
      if (!response.ok) throw new Error(String(response.status));
      const data = await response.json();
      signalFailures=0;connectionNotice('');
      if (sidebarNotifications) sidebarNotifications.textContent = String(data.unread || 0);
      if (obs) {
        obsSeen=Date.now();
        // Keep playing media mounted until the player becomes idle.
        if (data.obsVersion && data.obsVersion!==obs.dataset.version &&
            !obs.querySelector('[data-song]') && !data.autoSong) {
          location.reload();
          return;
        }
        obs.dataset.autoSong=String(!!data.autoSong);
        replaceIfChanged(obs, data.html);
        if(data.audio) window.dispatchEvent(new CustomEvent('streops-widget-audio',{detail:data.audio}));
      }
      if (chatDelivery && typeof data.delivery === 'string') chatDelivery.textContent = data.delivery;
      if (picker && data.picker && data.catalog !== picker.dataset.catalog && !picker.contains(document.activeElement) && !picker.querySelector('details[open]')) {
        picker.innerHTML = data.picker;
        picker.dataset.catalog = data.catalog;
        setupEmotePicker();
      }
      if (chat) {
        const nearBottom = firstChat || chat.scrollHeight - chat.scrollTop - chat.clientHeight < 42;
        firstChat = false;
        if (data.chat) {
          if (!cursor) chat.replaceChildren();
          chat.insertAdjacentHTML('beforeend', data.chat);
          while (chat.childElementCount > 140) chat.firstElementChild.remove();
        }
        if (Array.isArray(data.deleted)) {
          const deleted = new Set(data.deleted);
          for (const line of chat.querySelectorAll('[data-message]')) {
            if (deleted.has(line.dataset.message)) line.remove();
          }
        }
        if (nearBottom && !chat.hasAttribute("data-paused")) chat.scrollTop = chat.scrollHeight;
        cursor = Number(data.cursor || cursor);
        replaceIfChanged(document.querySelector('#stream-status'), data.stream);
        const home=document.querySelector('#home-music'); if(home && data.homeMusic!==undefined && !home.matches(':active')){replaceIfChanged(home,data.homeMusic);home.dataset.version=data.homeVersion;}
        if (requestedActivity === activityFilter) {
          const activity = document.querySelector('#activity');
          replaceIfChanged(activity, data.activity);
          activity?.removeAttribute('aria-busy');
        }
        updateClock();
      }
      if (notices && !notices.contains(document.activeElement)) replaceIfChanged(notices, data.notices);
      if (music && revision===musicRevision && typeof data.music === 'string') {
        musicVersion=data.musicVersion||'';
        const updated = new DOMParser().parseFromString(data.music, 'text/html');
        const switched=document.getElementById('music-player')?.dataset.track!==updated.getElementById('music-player')?.dataset.track;
        for (const id of ['music-player','music-queue','mix-strip','wave-live','history']) {
          const current = document.getElementById(id);
          const next = updated.getElementById(id);
          if(id==='wave-live' && current?.querySelector('details[open]') && current.querySelector('[name=id]')?.value===next?.querySelector('[name=id]')?.value)continue;
          if (id === 'music-player' && current && next) {
            if(current.dataset.local && current.dataset.track===next.dataset.track)continue;
            if (current.dataset.track !== next.dataset.track) {
              window.dispatchEvent(new Event('listen-clear'));
              current.replaceWith(next);
            }
            else for (const selector of ['.fade-plan','.deck-state','.song-output','.song-route-note','.deck-next']) {
              if(selector==='.deck-state' && current.dataset.route==='browser')continue;
              const old=current.querySelector(selector), fresh=next.querySelector(selector);
              if (old && fresh && old.outerHTML!==fresh.outerHTML) old.replaceWith(fresh);
            }
          } else if (current && next && (id==='wave-live' || !current.querySelector('details[open]')) && current.innerHTML !== next.innerHTML) current.innerHTML = next.innerHTML;
        }
        const feedback=updated.querySelector('#mix-strip')?.dataset.feedback;
        if (switched || (feedback && feedback!==document.getElementById('mix-picks')?.dataset.feedback))
          refreshMixPicks(revision);
      }
      if (Array.isArray(data.seen)) {
        const seen = new Set(data.seen);
        for (const form of document.querySelectorAll('[data-notice]')) {
          if (seen.has(Number(form.dataset.notice))) {
            const label = document.createElement('small');
            label.textContent = 'Прочитано';
            form.replaceWith(label);
          }
        }
      }
      if (moderation && !moderation.contains(document.activeElement)) replaceIfChanged(moderation, data.moderation);
      delay = obs?.dataset.kind==='track' || document.querySelector('#music-player[data-route=obs]') ? 1600 : stream === 'stream' || stream === 'mod' || stream === 'music' || obs ? 3500 : 7000;
    } catch {
      if(!obs && ++signalFailures>=2)connectionNotice('Связь с сервером прервана. Пробуем снова…');
      if (chatDelivery) chatDelivery.textContent = 'Связь с сайтом прервана. Повторяем подключение…';
      delay = Math.min(delay * 2, 30000);
    }
  }
  setTimeout(poll, document.hidden && !obs && !music ? 12000 : delay);
}
if (active) setTimeout(poll, delay);

const mute = document.querySelector('#mute-ordinary');
if (mute && chat) {
  try { mute.checked = localStorage.getItem('streops-chat-muted') === '1'; } catch {}
  chat.classList.toggle('muted-chat', mute.checked);
  mute.addEventListener('change', () => {
    chat.classList.toggle('muted-chat', mute.checked);
    try { localStorage.setItem('streops-chat-muted', mute.checked ? '1' : '0'); } catch {}
  });
}
function insertEmote(name, from = chatInput.selectionStart, to = chatInput.selectionEnd) {
  const prefix = chatInput.value.slice(0, from);
  const suffix = chatInput.value.slice(to);
  const gap = prefix && !/\s$/u.test(prefix) ? ' ' : '';
  const trailing = !suffix || !/^\s/u.test(suffix) ? ' ' : '';
  const token = gap + name + trailing;
  if (prefix.length + token.length + suffix.length > chatInput.maxLength) return false;
  chatInput.setRangeText(token, from, to, 'end');
  chatInput.focus();
  return true;
}

function setupEmotePicker() {
  const search = picker?.querySelector('#emote-search');
  if (!search || !chatInput) return;
  const buttons = [...picker.querySelectorAll('[data-emote]')];
  const tabs = [...picker.querySelectorAll('[data-emote-set]')];
  const more = picker.querySelector('.emote-more');
  const empty = picker.querySelector('.emote-empty');
  let limit = 32;
  let set = 'all';

  let emoji;
  const grid=picker.querySelector('.emote-grid');
  const unicodeGrid=document.createElement('div');
  unicodeGrid.className='emote-grid';
  unicodeGrid.hidden=true;
  unicodeGrid.style.display="none";
  grid.after(unicodeGrid);
  function render() {
    const term = search.value.trim().toLowerCase();
    grid.hidden=set==='emoji';
    grid.style.display=set==='emoji'?'none':'';
    unicodeGrid.style.display=set==='emoji'?'':'none';
    unicodeGrid.hidden=set!=='emoji';
    if (set==='emoji') {
      const found=(emoji||[]).filter(([symbol,name])=>symbol.includes(term)||name.toLowerCase().includes(term));
      unicodeGrid.replaceChildren();
      for(const [symbol,name] of found.slice(0,limit)){
        const button=document.createElement('button');
        button.type='button';
        button.textContent=symbol;
        button.title=name;
        button.onclick=()=>insertEmote(symbol);
        unicodeGrid.append(button);
      }
      more.hidden=found.length<=limit;
      empty.hidden=found.length>0;
      empty.textContent=emoji?'Эмодзи не найдены.':'Загрузка эмодзи…';
      return;
    }
    empty.textContent='Эмоции не найдены.';
    let matches = 0;
    for (const button of buttons) {
      const matching = (set === 'all' || set === button.dataset.set || set === button.dataset.provider) && button.dataset.emote.toLowerCase().includes(term);
      button.hidden = !matching || matches++ >= limit;
    }
    empty.hidden = matches !== 0;
    more.hidden = matches <= limit;
  }

  search.addEventListener('input', () => { limit = 32; render(); });
  more.addEventListener('click', () => { limit += 32; render(); });
  for (const tab of tabs) {
    tab.addEventListener('click', () => {
      set = tab.dataset.emoteSet;
      if (set==='emoji' && !emoji) {
        fetch('/assets/emoji.v1.json').then(r=>r.json()).then(data=>{emoji=data;render();}).catch(()=>{
          if(set==='emoji') empty.textContent='Не удалось загрузить эмодзи. Нажмите вкладку повторно.';
        });
      }
      limit = 32;
      for (const other of tabs) other.setAttribute('aria-pressed', String(other === tab));
      render();
    });
  }
  for (const button of buttons) button.addEventListener('click', () => insertEmote(button.dataset.emote));
}
setupEmotePicker();

chatInput?.addEventListener('keydown', (event) => {
  if (event.key !== 'Tab' || event.shiftKey || chatInput.selectionStart !== chatInput.selectionEnd) return;
  const position = chatInput.selectionStart;
  const prefix = /(?:^|\s):([^\s:]+)$/u.exec(chatInput.value.slice(0, position));
  if (!prefix) return;
  const needle = prefix[1].toLowerCase();
  const suggestion = [...(picker?.querySelectorAll('[data-emote]') || [])]
    .find((button) => button.dataset.emote.toLowerCase().startsWith(needle));
  if (suggestion && insertEmote(suggestion.dataset.emote, position - prefix[1].length - 1, position)) event.preventDefault();
});

document.addEventListener('click',event=>{
  const opener=event.target.closest('[data-open-dialog]');
  if (!opener) return;
  const dialog=document.getElementById(opener.dataset.openDialog);
  if (dialog && !dialog.open) dialog.showModal();
});
if (music) {
  let commands=Promise.resolve();
  document.addEventListener('click',event=>{
    if(event.target.closest('[data-show-ai]'))document.querySelector('[data-artists="ai"]')?.click();
  });
  function showTastePane(name) {
    const modal=document.getElementById('mix-dialog');
    if(!modal)return;
    for(const pane of modal.querySelectorAll('[data-pane]'))pane.hidden=pane.dataset.pane!==name;
    for(const tab of modal.querySelectorAll('.taste-nav button'))tab.setAttribute('aria-pressed',String(tab.dataset.mixPane===name));
    modal.scrollTop=0;
  }
  document.addEventListener('click',event=>{
    const tab=event.target.closest('[data-mix-pane],[data-open-dialog="mix-dialog"]');
    if(tab)showTastePane(tab.dataset.mixPane||'artists');
  });
  document.addEventListener('invalid',event=>{
    const pane=event.target.closest('#mix-dialog [data-pane]');
    if(pane?.hidden)showTastePane(pane.dataset.pane);
  },true);
  const welcome=document.querySelector('#mix-dialog[data-welcome]');
  if(welcome){
    welcome.addEventListener('cancel',event=>{
      event.preventDefault();
      welcome.querySelector('header form').requestSubmit();
    });
    welcome.showModal();
  }
  document.addEventListener('submit',event=>{
    const form=event.target;
    if(event.defaultPrevented || !form.matches('.dashboard-music form[action="/panel/action"]')) return;
    const body=new FormData(form);
    if(event.submitter?.name==='intent')body.set('intent',event.submitter.value);
    const replacementId=document.querySelector('.recording-tools')?.dataset.review;
    if(replacementId && form.matches('.listen-actions')){
      body.set('action','track-source');body.set('id',replacementId);
      body.set('url',body.get('query'));body.delete('intent');
    }else if(form.matches('.listen-actions') && body.get('intent')==='now' && document.querySelector('[data-remember]:checked')){
      const edition=document.querySelector('.recording-tools')?.dataset.edition;
      if(edition)body.set('edition',edition);
    }
    if(!['mix-ai','mix-profile','mix-later','mix-hide','mix-next','mix-refresh','mix-preview','track-add','track-change','track-source','song-favorite','song-ended','song-options','song-auto','music-output','library'].includes(body.get('action'))) return;
    event.preventDefault();
    if(form.dataset.sending) return;
    if(['mix-next','mix-hide','song-ended','song-favorite','track-change'].includes(body.get('action'))){
      const player=document.getElementById('music-player');
      const length=player.querySelector('[data-duration]')?.dataset.duration;
      if(length)body.set('duration',length);
      const elapsed=player.querySelector('[data-listened]')?.dataset.listened;
      if(player.dataset.track.startsWith(body.get('id')+'-') && elapsed)body.set('listened',elapsed);
    }
    if(body.get('action')==='mix-profile'){
      const picker=form.querySelector('streops-artists');
      if(!picker?.prepare || !picker.prepare(body)){showTastePane('artists');return;}
    }
    form.dataset.sending='1';
    body.set('musicAjax','1');
    const dialog=form.closest('dialog');
    const feedback=document.querySelector('#song-feedback');
    let status=feedback;
    if(dialog) {
      status=dialog.querySelector('.music-status')||document.createElement('p');
      status.className='music-status';status.setAttribute('role','status');form.after(status);
    }
    if(body.get('action')==='mix-ai'){
      status=document.createElement('span');
      status.setAttribute('role','status');
      form.after(status);
      form.querySelector('button').disabled=true;
    }
    if(form.matches('.edition-replay,.listen-actions'))status=document.querySelector('.search-note');
    status.textContent=body.get('action').startsWith('mix-')||body.get('action')==='song-auto'?'Обновляем подборку…':'Сохранение…';
    commands=commands.then(async()=>{
      if(body.get('action')==='music-output' && body.get('mode')==='obs' && document.querySelector('#music-player[data-route=browser]')){
        document.querySelector('#music-player audio')?.pause();
        window.dispatchEvent(new Event('listen-clear'));
        document.querySelector('#music-player').dataset.track='switching';
      }
      try {
        const response=await fetch(form.getAttribute('action'),{method:'POST',body});
        if(response.headers.get('content-type')?.includes('application/json')) {
          const data=await response.json();status.textContent=data.error||'Проверьте заказ.';
          if(form.matches('.edition-replay'))status.textContent+=' Чтобы сбросить выбор, откройте «Фонотека» → «Запомненные ссылки».';
          if(body.get('action')==='mix-ai'){
            const block=form.closest('.artist-ai');
            await refreshMixPicks(musicRevision);
            if(!block.isConnected)document.querySelector('.artist-ai')?.append(status);
          }
          return;
        }
        const doc=new DOMParser().parseFromString(await response.text(),'text/html');
        const fresh=doc.getElementById('music-player');
        if(!response.ok || !fresh) throw Error();
        musicRevision++;musicVersion='';
        const current=document.getElementById('music-player');
        const same=current.dataset.track===fresh.dataset.track;
        const playNow=body.get('intent')==='now';
        if(document.querySelector('#music-player[data-local]') || playNow || ['mix-next','music-output','track-source'].includes(body.get('action')) || (body.get('action')==='track-change' && (!same || body.get('operation')==='play'))){
          window.dispatchEvent(new CustomEvent('listen-clear',{detail:{resume:same&&!playNow}}));
        }
        if(current.dataset.track!==fresh.dataset.track) {
          if(body.get('action')!=='song-ended')await current.querySelector('.yt-stage')?.fadeBeforeChange?.();
          current.replaceWith(fresh);
        }
        else {
          const deck=current.querySelector('.song-deck');
          const freshDeck=fresh.querySelector('.song-deck');
          if(current.dataset.route==='browser') freshDeck.querySelector('[data-playback]').textContent=deck.querySelector('[data-playback]').textContent;
          if(deck) deck.replaceWith(freshDeck);
          current.querySelector('.fade-plan')?.replaceWith(fresh.querySelector('.fade-plan'));
          window.dispatchEvent(new Event('streops-redraw'));
        }
        document.getElementById('music-queue').replaceWith(doc.getElementById('music-queue'));
        if(dialog?.open && dialog.id==='song-favorites' && body.get('action')==='song-favorite'){
          const top=dialog.scrollTop;
          dialog.innerHTML=doc.getElementById(dialog.id).innerHTML;
          dialog.scrollTop=top;
        } else if(dialog?.open) dialog.close();
        for(const selector of ['#mix-strip','.wave-live','#mix-picks','#mix-dialog','.library-bar','.panel-aside']) {
          if(selector==='#mix-picks' && !doc.querySelector('#mix-picks'))continue;
          if(selector==='.library-bar' && body.get('action')!=='library')continue;
          const old=document.querySelector(selector), replacement=doc.querySelector(selector);
          if(old && replacement && !old.matches('dialog[open]') && !old.querySelector('dialog[open]')) old.replaceWith(replacement);
        }
        syncTaste();
        if(body.get('action')==='library')window.dispatchEvent(new Event('library-update'));
        if(body.get('edition')){
          document.querySelector('.recording-tools').dataset.bindings=doc.querySelector('.recording-tools').dataset.bindings;
        }
        if(status!==feedback)status.textContent='';
        if(replacementId && body.get('action')==='track-source'){
          window.dispatchEvent(new Event('listen-chosen'));
          document.getElementById('ru-results').replaceChildren();
          document.querySelector('.search-note').textContent='Заказ заменён.';
        }
        if(playNow){
          window.dispatchEvent(new CustomEvent('listen-chosen',{detail:{id:fresh.dataset.id,query:body.get('query')}}));
          if(same)window.dispatchEvent(new Event('listen-replay'));
          window.dispatchEvent(new Event('listen-focus'));
        }
        feedback.textContent=playNow?'':body.get('op')==='cover'?'Обложка обновлена.':body.get('action')==='track-add'?'Заказ принят.':'';
        if(body.get('op')==='upload'){
          const library=document.getElementById('library-dialog');
          const row=library.querySelector('.event-row');
          if(row){
            const saved=document.createElement('p');
            saved.textContent='Трек сохранён. Нажмите «В очередь», чтобы добавить его в плеер.';
            saved.setAttribute('role','status');
            row.before(saved);
            library.showModal();
            row.querySelector('button')?.focus();
            row.scrollIntoView({block:'center'});
          }
        }
      } catch {
        if(body.get('action')==='song-ended'){
          const retry=Number(form.dataset.retry||0)+1;
          form.dataset.retry=String(retry);
          if(retry<=3)setTimeout(()=>{if(form.isConnected)form.requestSubmit();},1500*retry);
        }
        status.textContent='Не удалось подтвердить действие. Проверьте очередь, подключение и лимит загрузки.';
      } finally {delete form.dataset.sending;if(body.get('action')==='mix-ai') form.querySelector('button').disabled=false;}
    });
  });
}
for (const [id, cssClass] of [['show-chat-badges','hide-chat-badges'],['show-chat-time', 'hide-chat-time'], ['show-chat-7tv', 'hide-chat-7tv']]) {
  const input = document.getElementById(id);
  if (!input || !chat || input.disabled) continue;
  const key = 'streops-' + id;
  try { input.checked = localStorage.getItem(key) !== '0'; } catch {}
  chat.classList.toggle(cssClass, !input.checked);
  input.addEventListener('change', () => {
    chat.classList.toggle(cssClass, !input.checked);
    try { localStorage.setItem(key, input.checked ? '1' : '0'); } catch {}
  });
}

const viewerDialog = document.querySelector('#viewer-dialog');
if (viewerDialog) {
  const slot = viewerDialog.querySelector('#viewer-slot');
  let request;
  let opener;

  function viewerStatus(text, fallback = '') {
    const section = document.createElement('div');
    section.className = 'viewer-card';
    const heading = document.createElement('div');
    heading.className = 'section-head';
    const title = document.createElement('h2');
    title.textContent = 'Карточка зрителя';
    const close = document.createElement('button');
    close.type = 'button';
    close.className = 'button viewer-close';
    close.dataset.closeViewer = '';
    close.setAttribute('aria-label', 'Закрыть карточку');
    close.textContent = '×';
    heading.append(title, close);
    const message = document.createElement('p');
    message.setAttribute('role', 'status');
    message.textContent = text;
    section.append(heading, message);
    if (fallback) {
      const link = document.createElement('a');
      link.className = 'button';
      link.href = fallback;
      link.textContent = 'Открыть карточку отдельно';
      section.append(link);
    }
    slot.replaceChildren(section);
  }

  document.addEventListener('click', async (event) => {
    const target = event.target.closest('[data-viewer-link]');
    if (!target || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
    event.preventDefault();
    request?.abort();
    const pending = new AbortController();
    request = pending;
    opener = target;
    const url = new URL(target.href);
    url.searchParams.set('fragment', '1');
    viewerStatus('Загрузка…');
    if (!viewerDialog.open) viewerDialog.showModal();
    try {
      const response = await fetch(url, { signal: pending.signal, headers: { Accept: 'application/json' } });
      const result = await response.json();
      if (pending.signal.aborted || !viewerDialog.open) return;
      if (response.ok && typeof result.html === 'string') {
        slot.innerHTML = result.html;
        initHistory(slot);
        slot.querySelector('[data-close-viewer]')?.focus();
      } else {
        viewerStatus(result.error || 'Карточка недоступна.', target.href);
      }
    } catch {
      if (!pending.signal.aborted) viewerStatus('Не удалось загрузить карточку.', target.href);
    }
  });
  viewerDialog.addEventListener('click', (event) => {
    if (event.target === viewerDialog || event.target.closest('[data-close-viewer]')) viewerDialog.close();
  });
  viewerDialog.addEventListener('close', () => {
    request?.abort();
    slot.replaceChildren();
    if (opener?.isConnected) opener.focus();
  });
}
document.addEventListener('click', (event) => {
  const button = event.target.closest('[data-viewer-action]');
  if (!button) return;
  const details = button.closest('.viewer-card')?.querySelector('.viewer-form');
  if (!details) return;
  details.open = true;
  details.querySelector('select[name="operation"]').value = button.dataset.viewerAction;
  details.querySelector(button.dataset.viewerAction === 'timeout' ? 'input[name="seconds"]' : 'input[name="reason"]').focus();
});

function initHistory(root) {
  const box = root.querySelector('.viewer-messages[data-older]');
  if (!box) return;
  const more = box.querySelector('.history-more');
  box.scrollTop = box.scrollHeight;
  let busy = false, failed = false;
  async function older() {
    if (busy || !box.dataset.older) return;
    busy = true;
    more.disabled = true;
    more.textContent = 'Загрузка…';
    const params = new URLSearchParams({fragment:'1', id:box.dataset.user,
      context:box.dataset.channel, before:box.dataset.older});
    try {
      const res = await fetch('/panel/viewer?' + params, {cache:'no-store'});
      const page = await res.json();
      if (!res.ok || typeof page.lines !== 'string') throw Error();
      if (!box.isConnected) return;
      const top = box.scrollTop, height = box.scrollHeight;
      more.insertAdjacentHTML('afterend', page.lines);
      box.dataset.older = page.older;
      more.hidden = !page.older;
      more.textContent = 'Загрузить более ранние';
      box.scrollTop = top + box.scrollHeight - height;
      failed = false;
    } catch {
      failed = true;
      more.textContent = 'Ошибка загрузки · Повторить';
    } finally {
      busy = false;
      more.disabled = false;
    }
  }
  more.onclick = older;
  box.addEventListener('scroll', () => { if (!failed && box.scrollTop < 90) older(); });
}
initHistory(document);

document.addEventListener('submit', async event => {
  const form = event.target;
  if (!form.matches('.quick-mute')) return;
  event.preventDefault();
  const button = event.submitter;
  if (!button || form.dataset.busy) return;
  const body = new FormData(form);
  body.set('seconds', button.value);
  body.set('quick','1');
  const out = form.querySelector('output');
  form.dataset.busy = '1';
  form.querySelectorAll('button').forEach(b => b.disabled = true);
  out.textContent = 'Отправка в Twitch…';
  try {
    const res = await fetch(form.action, {method:'POST',body,redirect:'error'});
    const result = await res.json();
    out.textContent = res.ok && result.ok ? 'Мут выдан на ' + button.textContent :
      result.error || 'Не удалось подтвердить мут.';
  } catch {
    out.textContent = 'Нет подтверждения. Проверьте статус в Twitch.';
  } finally {
    delete form.dataset.busy;
    form.querySelectorAll('button').forEach(b => b.disabled = false);
  }
});

const chatFont=document.getElementById('chat-font');
if(chat && chatFont){
  function applyFont(){
    const follow=chat.scrollHeight-chat.scrollTop-chat.clientHeight<50;
    chat.dataset.font=chatFont.value;
    if(follow && !chat.hasAttribute("data-paused")) chat.scrollTop=chat.scrollHeight;
  }
  try {
    const value=localStorage.getItem('streops-chat-font');
    if(['14','16','18','20'].includes(value)) chatFont.value=value;
  } catch {}
  applyFont();
  chatFont.onchange=()=>{
    applyFont();
    try {localStorage.setItem('streops-chat-font',chatFont.value);}catch{}
  };
}
const helpSearch=document.getElementById('help-query');
if(helpSearch){
  const normalize=text=>text.toLowerCase().replaceAll('ё','е');
  const filterHelp=()=>{
    const words=normalize(helpSearch.value).trim().split(/\s+/);
    let found=0;
    for(const link of document.querySelectorAll('.help-link')){
      const text=normalize(link.textContent+' '+link.dataset.keywords);
      link.hidden=!words.every(word=>text.includes(word));
      if(!link.hidden)found++;
    }
    document.getElementById('help-empty').hidden=found>0;
  };
  helpSearch.oninput=filterHelp;
  window.addEventListener('pageshow',filterHelp);
}
const detectZone=document.getElementById('local-timezone');
if(detectZone){
  const zone=Intl.DateTimeFormat().resolvedOptions().timeZone;
  const select=detectZone.form.elements.timezone;
  if([...select.options].some(item=>item.value===zone)){
    detectZone.hidden=false;
    detectZone.textContent='Использовать '+zone;
    detectZone.onclick=()=>{select.value=zone;select.focus();};
  }
}
const checkBlock=document.getElementById('stream-checks');
if(checkBlock){
  const button=document.getElementById('refresh-checks');
  const message=document.getElementById('check-notice');
  async function check(){
    if(button.disabled || document.hidden)return;
    button.disabled=true;
    try{
      const response=await fetch('/panel/settings?tab=check&fragment=1',{cache:'no-store',signal:globalThis.AbortSignal?.timeout?.(10000)});
      const data=await response.json();
      if(!response.ok || !data.html || data.channel!==checkBlock.dataset.channel)throw Error();
      if(checkBlock.contains(document.activeElement))return;
      replaceIfChanged(checkBlock,data.html);
      message.textContent='Проверено в '+new Date().toLocaleTimeString('ru-RU');
    }catch{message.textContent='Проверка недоступна. Показаны прежние данные. Обновите страницу.';}
    finally{button.disabled=false;}
  }
  button.onclick=check;
  setInterval(check,15000);
  document.addEventListener('visibilitychange',check);
  const copy=document.getElementById('copy-worker');
  copy.onclick=async()=>{
    const input=document.getElementById('worker-command');
    try{await navigator.clipboard.writeText(input.value);copy.textContent='Скопировано';}
    catch{input.select();copy.textContent='Скопируйте выделенную команду';}
  };
}

// Switching services always requires another credential. Never carry a typed key across providers.
const aiProvider=document.querySelector('#mix-ai [name=provider]');
aiProvider?.addEventListener('change',()=>{
  const form=aiProvider.form;
  for(const block of form.querySelectorAll('[data-provider-for]')) block.hidden=block.dataset.providerFor!==aiProvider.value;
  form.querySelector('[data-daily]').hidden=aiProvider.value==='octav';
  form.elements.daily.disabled=aiProvider.value==='octav';
  if(form.elements.daily.disabled)form.elements.daily.value='1';
  form.elements.folder.required=aiProvider.value==='yandex';
  const keep=aiProvider.value===aiProvider.dataset.activeProvider && aiProvider.dataset.configured==='1';
  const field=form.elements.api_key;
  field.value='';
  field.required=!keep;
  field.placeholder=keep?'Оставьте пустым, чтобы сохранить ключ':'Введите ключ проекта';
});

;(() => {
  if (customElements.get('streops-wave')) return;
  customElements.define('streops-wave', class extends HTMLElement {
    connectedCallback() {
      this.addEventListener('input', this.update);
      this.addEventListener('change', this.update);
      if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', () => this.update(), {once:true});
      }
      this.update();
    }
    update() {
      const field = key => this.querySelector('[name="wave[' + key + ']"]');
      const discovery = field('discovery');
      if (!discovery || !this.querySelector('[data-wave-seed]')) return;
      const mode = field('mode').value;
      const radio = mode === 'artist' || mode === 'track';
      const seed = field('seed');
      this.querySelector('[data-wave-seed]').textContent = mode === 'artist' ? 'Имя исполнителя' : 'Исполнитель и название песни';
      seed.closest('label').hidden = !radio;
      seed.required = radio;
      seed.setCustomValidity(radio && !seed.value.trim() ? 'Введите название для радио.' : '');
      const codes = field('languages');
      const selected = field('language').value === 'selected';
      codes.closest('label').hidden = !selected;
      codes.required = selected;
      codes.setCustomValidity(selected && !codes.value.trim() ? 'Введите коды языков, например ru, en.' : '');
      this.querySelector('output').value = discovery.value;
    }
  });
})();

function setupDashboardAudio(){
  const home=document.querySelector('#home-music');
  if(!home)return;
  const box=()=>home.querySelector('[data-hm]');
  const deck=()=>parent.document.getElementById('music-player');
  const audio=()=>deck()?.querySelector('audio');
  const control=()=>deck()?.querySelector('[data-player="imgPause"]');
  let timer, pending=Promise.resolve();
  function sync(){
    const el=box();
    if(!el || el.dataset.hm!=='browser')return;
    const slider=el.querySelector('input[type=range]');
    const volume=deck()?.querySelector('[data-volume]')?.value ?? localStorage.getItem('streops-music-volume') ?? 75;
    slider.value=volume;
    el.querySelector('output').textContent=volume+'%';
    const playing=audio()?!audio().paused:control()?.classList.contains('is-playing');
    const play=el.querySelector('[data-hm-play]');
    play.setAttribute('aria-pressed',String(!!playing));
    play.setAttribute('aria-label',playing?'Пауза':'Воспроизвести');
    play.title=control()?play.getAttribute('aria-label'):'Воспроизвести в разделе «Музыка»';
  }
  sync();
  new MutationObserver(sync).observe(home,{childList:true});
  if(parent!==window){
    const observer=new MutationObserver(sync);
    observer.observe(parent.document.querySelector('.dashboard-music'),{subtree:true,childList:true,attributes:true,attributeFilter:['class']});
    window.addEventListener('pagehide',()=>observer.disconnect(),{once:true});
  }
  async function send(el,command){
    const data=new FormData(el.querySelector('form'));
    data.set('volume',el.querySelector('input[type=range]').value);
    data.set('quiet','0');
    data.set('command',command);
    if(command==='next'){data.set('action','mix-next');data.set('musicAjax','1');}
    pending=pending.then(async()=>{
      const res=await fetch('/panel/action',{method:'POST',body:data});
      if(!res.ok || (command!=='next' && !(await res.json()).ok))throw Error();
    }).catch(()=>el.querySelector('small').textContent='Команда не выполнена. Повторите попытку.');
    await pending;
  }
  home.addEventListener('input',e=>{
    if(e.target.type!=='range')return;
    const el=box(),v=e.target.value;
    el.querySelector('output').textContent=v+'%';
    if(el.dataset.hm==='obs'){
      clearTimeout(timer);timer=setTimeout(()=>send(el,''),180);
    }else{
      localStorage.setItem('streops-music-volume',v);
      const range=deck()?.querySelector('[data-volume]');
      if(range){range.value=v;range.dispatchEvent(new parent.Event('input',{bubbles:true}));}
    }
  });
  home.addEventListener('click',async e=>{
    const btn=e.target.closest('button');
    if(!btn)return;
    const el=box();
    if(btn.hasAttribute('data-hm-next')){
      btn.disabled=true;
      await send(el,'next');
      setTimeout(()=>btn.disabled=false,1800);
    }else if(el.dataset.hm==='obs'){
      const on=btn.getAttribute('aria-pressed')==='true';
      await send(el,on?'pause':'play');
    }else if(control() && deck().dataset.id===el.dataset.id){
      deck().querySelector('[data-player="imgPause"]').click();setTimeout(sync,150);
    }else{
      const original=deck();
      el.closest('section').querySelector('a').click();
      if(original && original.dataset.id===el.dataset.id)original.querySelector('.song-start')?.click();
    }
  });
}
setupDashboardAudio();
