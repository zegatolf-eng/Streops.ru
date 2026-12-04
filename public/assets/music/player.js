'use strict';
const frame = () => document.querySelector('#music-player iframe');
const origin = 'https://www.youtube-nocookie.com';
let duration = 0, position = 0, playing = false, muted = false, readyFrame = null;
function send(message) {
  frame()?.contentWindow?.postMessage(JSON.stringify(message), origin);
}
function command(func, ...args) { send({event:'command',func,args}); }
function clock(value) { return Math.floor(value/60)+':'+String(Math.floor(value%60)).padStart(2,'0'); }
setInterval(() => {
  if (frame() && readyFrame !== frame()) send({event:'listening', id:'streops'});
}, 500);
window.addEventListener('message', event => {
  if (event.origin !== origin || !frame() || event.source !== frame().contentWindow) return;
  let data;
  try { data = JSON.parse(event.data); } catch { return; }
  if (data.event === 'onReady' || data.event === 'initialDelivery' || data.event === 'infoDelivery') {
    if (readyFrame !== frame()) {
      readyFrame = frame();
      command('addEventListener','onStateChange');
      command('setVolume',Number(document.querySelector('[data-volume]').value));
    }
  }
  const info = data.info;
  const state = data.event === 'onStateChange' ? info : info?.playerState;
  if (state !== undefined) playing = state === 1;
  if (state === 0) {
    const form=document.querySelector('.song-ended');
    if (form && !form.dataset.done) { form.dataset.done='1'; form.requestSubmit(); }
    return;
  }
  if (!info || typeof info !== 'object') return;
  duration = info.duration ?? duration;
  position = info.currentTime ?? position;
  const seek = document.querySelector('[data-seek]');
  seek.disabled = !duration;
  if (duration && document.activeElement !== seek) seek.value = position/duration*100;
  document.querySelector('[data-clock]').value = clock(position);
  document.querySelector('[data-length]').value = clock(duration);
});
document.addEventListener('click', event => {
  const button=event.target.closest('[data-player]');
  if (!button || !frame()) return;
  switch (button.dataset.player) {
    case 'imgPrev': command('seekTo',0,true); break;
    case 'imgBack': command('seekTo',Math.max(0,position-10),true); break;
    case 'imgForward': command('seekTo',Math.min(duration,position+10),true); break;
    case 'imgPause': command(playing?'pauseVideo':'playVideo'); break;
    case 'imgSound': muted=!muted; command(muted?'mute':'unMute'); break;
  }
});
document.addEventListener('input', event => {
  if (event.target.matches('[data-volume]')) command('setVolume',Number(event.target.value));
});
document.addEventListener('change', event => {
  if (event.target.matches('[data-seek]')) command('seekTo',duration*event.target.value/100,true);
});
