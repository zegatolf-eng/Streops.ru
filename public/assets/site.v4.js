'use strict';

function retryImage(img) {
  if(img.matches?.('.artist-record img')){img.hidden=true;return;}
  if (!img.matches?.('img[data-image-fallback]')) return;
  const fallback = img.dataset.imageFallback;
  if(img.matches('.track-art') && fallback!=='/assets/music/record.svg')img.dataset.imageFallback='/assets/music/record.svg';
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
    } catch {delete frame.dataset.ended;}
  });
}
let musicRevision=0;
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

async function refreshMixPicks(revision) {
  const target=document.getElementById('mix-picks');
  if(!target) return;
  try {
    const response=await fetch('/panel/music?picks=1',{cache:'no-store'});
    if(!response.ok) return;
    const data=await response.json();
    if(revision===musicRevision && data.channel===document.getElementById('music-player')?.dataset.channel && data.html) {
      target.outerHTML=data.html;
    }
  } catch { /* The manual refresh remains available. */ }
}
async function poll() {
  if (!active) return;
  if (!document.hidden || obs || music) {
    try {
      const stream = chat ? 'stream' : moderation ? 'mod' : music ? 'music' : location.pathname === '/panel/notifications' ? 'notices' : '';
      const url = obs ? location.pathname + '?'+new URLSearchParams({data:'1',client:obsClient,state:obs.dataset.state||'loading',position:obs.querySelector('[data-song]')?.dataset.position||'',duration:obs.querySelector('[data-song]')?.dataset.duration||'',listened:obs.querySelector('[data-song]')?.dataset.listened||'',song:obs.querySelector('[data-song]')?.dataset.song||''}) : '/api/live?' + new URLSearchParams({ mode: stream, after: cursor, activity: activityFilter, catalog: picker?.dataset.catalog || '', before: new URLSearchParams(location.search).get('before') || '' });
      const revision = musicRevision;
      const response = await fetch(url, { cache: 'no-store', signal: globalThis.AbortSignal?.timeout?.(30000) });
      if (response.status === 401 || (obs && response.status === 404)) {
        active = false;
        if (chatDelivery) chatDelivery.textContent='Сессия истекла. Войдите снова.';
        if (obs) obs.textContent = 'Виджет недоступен';
        else if (sidebarNotifications) sidebarNotifications.textContent = '—';
        return;
      }
      if (!response.ok) throw new Error(String(response.status));
      const data = await response.json();
      if (sidebarNotifications) sidebarNotifications.textContent = String(data.unread || 0);
      if (obs) { obsSeen=Date.now(); obs.dataset.autoSong=String(!!data.autoSong); replaceIfChanged(obs, data.html); if(data.audio) window.dispatchEvent(new CustomEvent('streops-widget-audio',{detail:data.audio})); }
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
        if (nearBottom) chat.scrollTop = chat.scrollHeight;
        cursor = Number(data.cursor || cursor);
        replaceIfChanged(document.querySelector('#home-music'), data.homeMusic);
        replaceIfChanged(document.querySelector('#stream-status'), data.stream);
        replaceIfChanged(document.querySelector('#activity'), data.activity);
        updateClock();
      }
      if (notices && !notices.contains(document.activeElement)) replaceIfChanged(notices, data.notices);
      if (music && revision===musicRevision && typeof data.music === 'string') {
        const updated = new DOMParser().parseFromString(data.music, 'text/html');
        const switched=document.getElementById('music-player')?.dataset.track!==updated.getElementById('music-player')?.dataset.track;
        for (const id of ['music-player','music-queue','mix-strip','history']) {
          const current = document.getElementById(id);
          const next = updated.getElementById(id);
          if (id === 'music-player' && current && next) {
            if (current.dataset.track !== next.dataset.track) current.replaceWith(next);
            else for (const selector of ['.fade-plan','.deck-state','.song-output','.song-route-note','.deck-next']) {
              if(selector==='.deck-state' && current.dataset.route==='browser')continue;
              const old=current.querySelector(selector), fresh=next.querySelector(selector);
              if (old && fresh && old.outerHTML!==fresh.outerHTML) old.replaceWith(fresh);
            }
          } else if (current && next && !current.querySelector('details[open]') && current.innerHTML !== next.innerHTML) current.innerHTML = next.innerHTML;
        }
        if (switched) refreshMixPicks(revision);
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
    if(!['mix-ai','mix-profile','mix-later','mix-hide','mix-next','mix-refresh','mix-preview','track-add','track-change','track-source','song-favorite','song-ended','song-options','song-auto','music-output','library'].includes(body.get('action'))) return;
    event.preventDefault();
    if(form.dataset.sending) return;
    if(['mix-next','mix-hide'].includes(body.get('action'))){
      const player=document.getElementById('music-player');
      const elapsed=player.querySelector('[data-listened]')?.dataset.listened;
      if(player.dataset.track.startsWith(body.get('id')+'-') && elapsed)body.set('listened',elapsed);
    }
    if(body.get('action')==='mix-profile'){
      const picker=form.querySelector('streops-artists');
      if(!picker?.prepare || !picker.prepare(body))return;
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
    status.textContent=body.get('action').startsWith('mix-')||body.get('action')==='song-auto'?'Обновляем подборку…':'Сохранение…';
    commands=commands.then(async()=>{
      if(body.get('action')==='music-output' && body.get('mode')==='obs' && document.querySelector('#music-player[data-route=browser]')){
        document.querySelector('#music-player audio')?.pause();
        document.querySelector('#music-player iframe')?.remove();
        document.querySelector('#music-player').dataset.track='switching';
      }
      try {
        const response=await fetch(form.getAttribute('action'),{method:'POST',body});
        if(response.headers.get('content-type')?.includes('application/json')) {
          const data=await response.json();status.textContent=data.error||'Проверьте заказ.';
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
        musicRevision++;
        const current=document.getElementById('music-player');
        if(current.dataset.track!==fresh.dataset.track) current.replaceWith(fresh);
        else {
          const deck=current.querySelector('.song-deck');
          const freshDeck=fresh.querySelector('.song-deck');
          if(current.dataset.route==='browser') freshDeck.querySelector('[data-playback]').textContent=deck.querySelector('[data-playback]').textContent;
          if(deck) deck.replaceWith(freshDeck);
          current.querySelector('.fade-plan')?.replaceWith(fresh.querySelector('.fade-plan'));
          window.dispatchEvent(new Event('streops-redraw'));
        }
        document.getElementById('music-queue').replaceWith(doc.getElementById('music-queue'));
        if(dialog?.open) dialog.close();
        for(const selector of ['#mix-strip','#mix-picks','#mix-dialog','.library-bar','#library-dialog','.panel-aside']) {
          if(selector==='#mix-picks' && !doc.querySelector('#mix-picks'))continue;
          if(selector==='.library-bar' && !form.closest('.library-bar') && body.get('action')!=='library')continue;
          const old=document.querySelector(selector), replacement=doc.querySelector(selector);
          if(old && replacement && !old.matches('dialog[open]') && !old.querySelector('dialog[open]')) old.replaceWith(replacement);
        }
        feedback.textContent=body.get('op')==='cover'?'Обложка обновлена.':body.get('action')==='track-add'?'Заказ принят.':'';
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
    if(follow) chat.scrollTop=chat.scrollHeight;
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
  form.elements.folder.required=aiProvider.value==='yandex';
  const keep=aiProvider.value===aiProvider.dataset.activeProvider && aiProvider.dataset.configured==='1';
  const field=form.elements.api_key;
  field.value='';
  field.required=!keep;
  field.placeholder=keep?'Оставьте пустым, чтобы сохранить ключ':'Введите ключ проекта';
});

if(music){
  let controller,timer;
  const field=()=>document.querySelector('.unified-search [name=query]');
  const note=()=>document.querySelector('.search-note');
  const results=()=>document.querySelector('#ru-results');
  const isLink=text=>/^(?:https?:\/\/|(?:[\w-]+\.)+[a-z]+\/|spotify:)/i.test(text);
  function external(text){
    let url;
    try{url=new URL(text.startsWith('spotify:track:')?text.replace('spotify:track:','https://open.spotify.com/track/'):text.includes('://')?text:'https://'+text);}
    catch{return false;}
    if(!['https:','http:'].includes(url.protocol)||url.username||url.password||url.port)return false;
    const path=url.pathname.replace(/\/$/,'');
    const spotify=path.match(/^\/(?:intl-[a-z]+\/)?track\/([a-zA-Z0-9]{22})$/);
    let src,who;
    if(url.hostname==='open.spotify.com' && spotify){
      src='https://open.spotify.com/embed/track/'+spotify[1]+'?autoplay=1';who='Spotify';
    }else if(/^music\.yandex\.(ru|com|kz|by)$/.test(url.hostname) && /^\/(?:album\/\d+\/)?track\/\d+$/.test(path)){
      src='https://music.yandex.ru/iframe'+path+'?autoplay=1';who='Яндекс Музыка';
    }else if(url.hostname==='music.apple.com' && /^\/[a-z]{2}\/(album|song)\/(?:[^/]+\/)?\d+$/.test(path)){
      const id=url.searchParams.get('i');
      if(path.includes('/album/')&&!/^\d+$/.test(id||''))return false;
      src='https://embed.music.apple.com'+path+(id?'?i='+encodeURIComponent(id):'');who='Apple Music';
    }else if(url.protocol==='https:' && /\.mp3$/i.test(path)){
      src=url.href;who='MP3';
    }else return false;
    const dialog=document.querySelector('#service-player');
    const direct=who==='MP3';
    const media=document.createElement(direct?'audio':'iframe');
    media.title=who;
    if(direct){
      media.controls=true;media.autoplay=true;
    }else{
      media.allow='autoplay; encrypted-media; fullscreen';media.referrerPolicy='strict-origin';
      url.protocol='https:';url.search='';url.hash='';
      if(who==='Apple Music' && src.includes('?'))url.search=new URL(src).search;
    }
    dialog.querySelector('a').href=url.href;
    dialog.querySelector('h2').textContent=who+' · В браузере';
    dialog.querySelector('.service-frame').replaceChildren(media);
    dialog.onclose=()=>{
      if(direct){media.pause();media.removeAttribute('src');media.load();}
      media.remove();window.dispatchEvent(new Event('service-close'));
    };
    window.dispatchEvent(new Event('service-open'));
    dialog.showModal();media.src=src;
    if(direct)media.play().catch(()=>{});
    return true;
  }
  function resetSearch(){
    clearTimeout(timer);controller?.abort();
    results()?.replaceChildren();if(note())note().textContent='';
  }
  async function search(){
    resetSearch();
    const term=field().value.trim();
    if(term.length<2 || isLink(term))return;
    const active=controller=new AbortController();
    const scope=document.querySelector('[data-scope][aria-pressed=true]').dataset.scope;
    note().textContent='Ищем треки…';
    try{
      const res=await fetch('/panel/music?'+new URLSearchParams({'catalog-search':term,scope}),{signal:active.signal});
      const data=await res.json();
      if(active.signal.aborted||!field()||field().value.trim()!==term)return;
      note().textContent=data.error||data.hint||'Выберите трек · '+data.count;
      results().innerHTML=data.html||'';
    }catch(e){if(!active.signal.aborted)note().textContent='Поиск недоступен. Повторите через минуту.';}
  }
  document.addEventListener('input',e=>{
    if(!e.target.matches('.unified-search input'))return;
    resetSearch();
    const q=e.target.value.trim();
    e.target.form.querySelector('button').textContent=isLink(q)?'Включить':'Найти';
    if(!isLink(q))timer=setTimeout(search,550);
    else if(e.inputType==='insertFromPaste' && /^(?:https?:\/\/)?(?:music\.yandex\.(?:ru|com|kz|by)|open\.spotify\.com|music\.apple\.com)\//i.test(q))external(q);
  });
  document.addEventListener('submit',e=>{
    if(!e.target.matches('.unified-search'))return;
    const q=field().value.trim();
    resetSearch();
    if(/^(?:https?:\/\/)?(?:(?:m|www)\.)?soundcloud\.com\//i.test(q))return;
    e.preventDefault();
    if(isLink(q)){
      if(!external(q))note().textContent='Вставьте полную ссылку на отдельный трек Spotify, Яндекс Музыки, Apple Music, SoundCloud или HTTPS-ссылку на MP3.';
    }else if(q.length<2)note().textContent='Введите хотя бы два символа.';
    else search();
  },true);
  document.addEventListener('click',e=>{
    const button=e.target.closest('button');if(!button)return;
    if(button.dataset.openDialog==='song-add'){
      field().scrollIntoView({block:'center'});field().focus();field().select();
    }
    if(button.dataset.scope){
      for(const tab of document.querySelectorAll('[data-scope]'))tab.setAttribute('aria-pressed',String(tab===button));
      field().focus();search();
    }
    if(button.dataset.playLink)external(button.dataset.playLink);
    if(button.dataset.taste){
      const dialog=document.querySelector('#mix-dialog'), picker=dialog.querySelector('streops-artists');
      dialog.showModal();
      picker.search.value=button.dataset.taste;
      picker.search.dispatchEvent(new Event('input'));
      picker.suggested=picker.byName.get(button.dataset.taste.toLowerCase());
      picker.addTyped();
    }
  });
}
