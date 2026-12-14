'use strict';
(() => {
  const panel = document.querySelector('#music-player');
  const widget = document.querySelector('#obs');
  if (!panel && !widget) return;
  const remote = () => document.querySelector('#music-player[data-route="obs"]');
  let player, frame, ready=false, suspended=false, resume=false, latestRemote;
  let volume=75, timer, lastRequest=Promise.resolve();
  try {
    const saved=localStorage.getItem('streops-music-volume');
    if (saved!==null && Number.isFinite(Number(saved))) volume=Math.max(0,Math.min(100,Number(saved)));
  } catch {}
  const savedOutput=document.querySelector('.music-audio');
  if (savedOutput) {
    volume=Number(savedOutput.elements.volume.value);
    suspended=savedOutput.elements.quiet.value==='1';
  }
  function draw() {
    const slider=document.querySelector('[data-volume]');
    if (slider && document.activeElement!==slider) slider.value=volume;
    const button=document.querySelector('[data-player="imgSound"]');
    if (button) {
      button.setAttribute('aria-pressed',String(suspended));
      button.setAttribute('aria-label',suspended?'Восстановить звук':'Выключить звук');
    }
  }
  function apply(volumeValue,quiet) {
    volume=volumeValue;
    if (ready) {
      player.setVolume(volume);
      if (quiet && !suspended) {
        resume=[1,3].includes(player.getPlayerState());
        player.mute(); player.pauseVideo();
      } else if (!quiet && suspended) {
        player.unMute();
        if (resume) player.playVideo();
        resume=false;
      } else if (!quiet && volume>0) player.unMute();
    }
    suspended=quiet;
    draw();
  }
  function saveRemote() {
    const form=document.querySelector('.music-audio');
    if (!remote() || !form) return;
    const body=new URLSearchParams(new FormData(form));
    body.set('volume',String(volume)); body.set('quiet',suspended?'1':'0');
    lastRequest=lastRequest.then(async()=>{
      const response=await fetch(form.getAttribute('action'),{method:'POST',body});
      if (!response.ok || !(await response.json()).ok) throw Error();
    }).catch(()=>{const note=document.querySelector('.song-route-note');if(note) note.textContent='Не удалось изменить звук в OBS. Повторите действие.';});
  }
  window.addEventListener('streops-widget-audio',e=>{
    latestRemote=e.detail;
    apply(e.detail.volume,e.detail.quiet);
  });
  const timestamp=v=>Math.floor(v/60)+':'+String(Math.floor(v%60)).padStart(2,'0');
  let started=0, alternate=false, failure=false;
  function embed(host) {
    const url=new URL('/embed/'+frame.dataset.youtube,host);
    url.search=new URLSearchParams({enablejsapi:'1',autoplay:'1',playsinline:'1',origin:location.origin});
    frame.src=url.href;
    ready=false; player=null; started=Date.now();
  }
  function report(message) {
    const status=frame?.parentElement?.querySelector('.youtube-status');
    if (!status) return;
    const link=document.createElement('a');
    link.href='https://www.youtube.com/watch?v='+frame.dataset.youtube;
    link.target='_blank'; link.rel='noopener noreferrer'; link.textContent='Открыть на YouTube';
    status.replaceChildren(document.createTextNode(message+' '),link);
    status.hidden=false;
  }
  function playbackError(code) {
    if (!alternate && [5,153,0].includes(code)) {
      alternate=true;
      const replacement=frame.cloneNode(false);
      replacement.removeAttribute('src');
      frame.replaceWith(replacement); frame=replacement;
      embed('https://www.youtube.com');
      return;
    }
    failure=true;
    const reason={2:'Некорректный идентификатор видео.',5:'Браузер не смог запустить видеоплеер.',100:'Видео удалено или доступно только авторизованным зрителям.',101:'Автор запретил встраивание этого видео.',150:'Автор запретил встраивание этого видео.',153:'YouTube не получил подтверждение адреса сайта.'};
    report(code?'YouTube, ошибка '+code+'. '+(reason[code]||'Воспроизведение недоступно.'):'Плеер не ответил. Проверьте доступ к YouTube в этом браузере.');
  }
  function mountAudio(audio) {
    const status=audio.parentElement.querySelector('.audio-status');
    const start=audio.parentElement.querySelector('.song-start');
    const play=()=>audio.play().catch(error=>{
      if (audio!==frame || error.name==='AbortError') return;
      if (start) start.hidden=false;
      status.textContent=error.name==='NotAllowedError'?'Нажмите «Включить трек», чтобы разрешить звук.':'Не удалось воспроизвести MP3. Проверьте файл или выберите следующий трек.';
    });
    player={
      playVideo:play, pauseVideo:()=>audio.pause(), setVolume:v=>audio.volume=v/100,
      mute:()=>audio.muted=true, unMute:()=>audio.muted=false,
      getDuration:()=>Number.isFinite(audio.duration)?audio.duration:0,
      getCurrentTime:()=>audio.currentTime, getPlayerState:()=>audio.paused?2:1,
      seekTo:t=>{if(audio.readyState) audio.currentTime=t;}
    };
    audio.onplaying=()=>{status.textContent='';if(start)start.hidden=true;};
    audio.onended=()=>{
      if (frame!==audio || !audio.isConnected) return;
      if(widget) window.dispatchEvent(new CustomEvent('streops-widget-ended',{detail:audio.dataset.song}));
      else audio.parentElement.querySelector('.song-ended')?.requestSubmit();
    };
    ready=true;
    const quiet=widget?!!latestRemote?.quiet:suspended;
    suspended=false;
    apply(widget?(latestRemote?.volume??75):volume,quiet);
    if(!quiet) play(); else resume=true;
  }
  function mount() {
    const next=document.querySelector('#music-player iframe,#obs iframe[data-song],#music-player audio[data-song],#obs audio[data-song]');
    if (next!==frame) {
      if(frame?.tagName==='AUDIO'){frame.pause();frame.removeAttribute('src');frame.load();}
      frame=next; player=null; ready=false; failure=false; alternate=false;
      if(frame?.tagName==='AUDIO') return mountAudio(frame);
      if (frame) embed('https://www.youtube-nocookie.com');
    }
    if(frame?.tagName==='AUDIO') return;
    if (frame && !ready && !failure && Date.now()-started>15000) playbackError(0);
    if (!frame || player || failure || !window.YT?.Player) return;
    player=new YT.Player(frame,{host:new URL(frame.src).origin,events:{
      onReady(e){
        if (e.target!==player) return;
        ready=true; failure=false;
        const status=frame.parentElement?.querySelector('.youtube-status');
        if(status) status.hidden=true;
        const quiet=widget?!!latestRemote?.quiet:suspended;
        suspended=false; apply(widget?(latestRemote?.volume??75):volume,quiet);
      },
      onAutoplayBlocked(){
        const start=document.querySelector('.song-start');
        if(start) start.hidden=false;
      },
      onError(e){
        if (e.target===player) playbackError(Number(e.data));
      },
      onStateChange(e){
        if(e.target!==player || !ready) return;
        const start=document.querySelector('.song-start');
        if(start && e.data===1) start.hidden=true;
        if(suspended && e.data===1){player.pauseVideo();return;}
        if(e.data!==0) return;
        if(widget) window.dispatchEvent(new CustomEvent('streops-widget-ended',{detail:frame.dataset.song}));
        else document.querySelector('.song-ended')?.requestSubmit();
      }
    }});
  }
  const api=document.createElement('script');
  api.src='https://www.youtube.com/iframe_api';
  let loaded=false;
  setInterval(()=>{
    if(!loaded && document.querySelector('#music-player iframe,#obs iframe[data-song]')) {loaded=true;document.head.append(api);}
    mount();
    if (!ready || !panel) return;
    const pause=document.querySelector('[data-player="imgPause"]');
    if(pause) {
      const playing=player.getPlayerState()===1;
      pause.classList.toggle('is-paused',!playing);
      pause.setAttribute('aria-label',playing?'Пауза':'Воспроизвести');
    }
    const d=player.getDuration()||0,t=player.getCurrentTime()||0;
    const seek=document.querySelector('[data-seek]');
    if(!seek) return;
    seek.disabled=!d;
    if (d && !seek.matches(":active")) seek.value=t/d*100;
    document.querySelector('[data-clock]').value=timestamp(t);
    document.querySelector('[data-length]').value=timestamp(d);
  },350);
  document.addEventListener('input',e=>{
    if(!e.target.matches('[data-volume]')) return;
    apply(Number(e.target.value),suspended);
    try {localStorage.setItem('streops-music-volume',String(volume));} catch {}
    clearTimeout(timer); timer=setTimeout(saveRemote,160);
  });
  document.addEventListener('change',e=>{
    if(ready && e.target.matches('[data-seek]')) player.seekTo(player.getDuration()*Number(e.target.value)/100,true);
  });
  document.addEventListener('click',e=>{
    if (e.target.closest('.song-start') && ready) { player.playVideo(); return; }
    const button=e.target.closest('[data-player]');
    if(!button) return;
    if(button.dataset.player==='imgSound'){apply(volume,!suspended);clearTimeout(timer);saveRemote();return;}
    if(!ready) return;
    const t=player.getCurrentTime();
    switch(button.dataset.player){
      case 'imgPrev':player.seekTo(0,true);break;
      case 'imgBack':player.seekTo(Math.max(0,t-10),true);break;
      case 'imgForward':player.seekTo(Math.min(player.getDuration(),t+10),true);break;
      case 'imgPause':if(suspended)apply(volume,false);else if(player.getPlayerState()===1)player.pauseVideo();else player.playVideo();break;
    }
  });
  window.addEventListener('streops-redraw',draw);
  new MutationObserver(()=>{mount();draw();}).observe(widget||panel.parentElement,{childList:true});
  mount();
  draw();
})();
