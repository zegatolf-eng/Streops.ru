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
    failure=true; playback('failed');
    const reason={2:'Некорректный идентификатор видео.',5:'Браузер не смог запустить видеоплеер.',100:'Видео удалено или доступно только авторизованным зрителям.',101:'Автор запретил встраивание этого видео.',150:'Автор запретил встраивание этого видео.',153:'YouTube не получил подтверждение адреса сайта.'};
    report(code?'YouTube, ошибка '+code+'. '+(reason[code]||'Воспроизведение недоступно.'):'Плеер не ответил. Проверьте доступ к YouTube в этом браузере.');
  }
  let failedTimer;
  function playback(state) {
    if (state==='failed'){
      clearTimeout(failedTimer);
      const failedFrame=frame;
      failedTimer=setTimeout(()=>{
        if(!failedFrame?.isConnected || frame!==failedFrame)return;
        if(widget){
          if(widget.dataset.autoSong==='true') window.dispatchEvent(new CustomEvent('streops-widget-ended',{detail:frame.dataset.song}));
        }else if(document.querySelector('#mix-strip.mix-on input[value="mix-hide"]')){
          const form=failedFrame.parentElement.querySelector('.song-ended');
          if(form){form.elements.failed.value='1';form.requestSubmit();}
        }
      },2300);
    }else if(state==='playing' || state==='blocked') clearTimeout(failedTimer);
    const labels={loading:'Загрузка',playing:'Играет',paused:'Пауза',blocked:'Нажмите «Включить трек»',failed:'Ошибка воспроизведения'};
    if(widget) widget.dataset.state=state;
    const label=document.querySelector('#music-player[data-route="browser"] [data-playback]');
    if(label && label.textContent!==labels[state]) label.textContent=labels[state];
  }
  let soundScript;
  function mountSound(node) {
    const status=node.parentElement.querySelector('.audio-status');
    const start=node.parentElement.querySelector('.song-start');
    const active=()=>node===frame && node.isConnected;
    const fail=()=>{
      if(!active())return;
      failure=true;ready=false;playback('failed');
      status.textContent='SoundCloud недоступен. Проверьте доступ к треку или выберите другой заказ.';
    };
    if(!soundScript) soundScript=new Promise((resolve,reject)=>{
      if(window.SC?.Widget) return resolve();
      const script=document.createElement('script');
      script.onload=resolve;script.onerror=reject;
      script.src='https://w.soundcloud.com/player/api.js';
      document.head.append(script);
    });
    const timeout=setTimeout(()=>{if(active()&&!ready)fail();},18000);
    soundScript.then(()=>{
      if(!active())return;
      node.src='https://w.soundcloud.com/player/?'+new URLSearchParams({url:node.dataset.sc,auto_play:'false',visual:'false',show_related:'false',show_comments:'false',color:'#ff784a'});
      const sc=SC.Widget(node),events=SC.Widget.Events;
      let duration=0,position=0,playing=false;
      const bind=(name,fn)=>sc.bind(events[name],event=>{if(active())fn(event);});
      player={setVolume:v=>sc.setVolume(v),getCurrentTime:()=>position,getDuration:()=>duration,
        getPlayerState:()=>playing?1:2,playVideo:()=>sc.play(),pauseVideo:()=>sc.pause(),
        mute:()=>sc.setVolume(0),unMute:()=>sc.setVolume(volume),seekTo:t=>sc.seekTo(t*1000)};
      bind('ERROR',fail);
      bind('PLAY_PROGRESS',e=>{position=e.currentPosition/1000;});
      bind('PLAY',()=>{
        playing=true;
        if(suspended){sc.pause();return;}
        if(start)start.hidden=true;
        playback('playing');
      });
      bind('PAUSE',()=>{playing=false;playback('paused');});
      bind('FINISH',()=>{
        playing=false;
        if(widget)window.dispatchEvent(new CustomEvent('streops-widget-ended',{detail:node.dataset.song}));
        else node.parentElement.querySelector('.song-ended')?.requestSubmit();
      });
      bind('READY',()=>{
        clearTimeout(timeout);
        ready=true;failure=false;status.textContent='';
        sc.getDuration(ms=>duration=ms/1000);
        const quiet=widget?!!latestRemote?.quiet:suspended;
        suspended=false;apply(widget?(latestRemote?.volume??75):volume,quiet);
        if(quiet){resume=true;playback('paused');return;}
        sc.play();
        setTimeout(()=>{
          if(active()&&!playing&&!failure&&!suspended&&position===0){
            playback('blocked');if(start)start.hidden=false;
          }
        },4000);
      });
    }).catch(fail);
  }
  function mountAudio(audio) {
    const status=audio.parentElement.querySelector('.audio-status');
    const start=audio.parentElement.querySelector('.song-start');
    const play=()=>audio.play().catch(error=>{
      if (audio!==frame || error.name==='AbortError') return;
      playback(error.name==='NotAllowedError'?'blocked':'failed');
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
    audio.onpause=()=>{if(audio===frame)playback('paused');};
    audio.onwaiting=()=>{if(audio===frame)playback('loading');};
    audio.onplaying=()=>{playback('playing');status.textContent='';if(start)start.hidden=true;};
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
  let outputGranted=!panel || !navigator.locks;
  if (!outputGranted) {
    const lockKey='streops-audio-'+panel.dataset.channel;
    navigator.locks.request(lockKey,async()=>{
      outputGranted=true;
      mount();draw();
      await new Promise(resolve=>window.addEventListener('pagehide',resolve,{once:true}));
      outputGranted=false;
    });
    window.addEventListener('pageshow',event=>{if(event.persisted)location.reload();});
  }
  function mount() {
    if(!outputGranted){
      const label=document.querySelector('#music-player[data-route="browser"] [data-playback]');
      if(label && label.textContent!=='Плеер в другой вкладке') label.textContent='Плеер в другой вкладке';
      return;
    }
    const next=document.querySelector('#music-player iframe,#obs iframe[data-song],#music-player audio[data-song],#obs audio[data-song]');
    if (next!==frame) {
      if(frame?.tagName==='AUDIO'){frame.pause();frame.removeAttribute('src');frame.load();}
      frame=next; player=null; ready=false; failure=false; alternate=false;
      if(frame) playback('loading');
      if(frame?.dataset.sc) return mountSound(frame);
      if(frame?.tagName==='AUDIO') return mountAudio(frame);
      if (frame) embed('https://www.youtube-nocookie.com');
    }
    if(frame?.dataset.sc || frame?.tagName==='AUDIO') return;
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
        playback('blocked');
        const start=document.querySelector('.song-start');
        if(start) start.hidden=false;
      },
      onError(e){
        if (e.target===player) playbackError(Number(e.data));
      },
      onStateChange(e){
        if(e.target!==player || !ready) return;
        const start=document.querySelector('.song-start');
        if(e.data===1)playback('playing');
        if(e.data===2)playback('paused');
        if(e.data===3)playback('loading');
        if(start && e.data===1) start.hidden=true;
        if(suspended && e.data===1){player.pauseVideo();return;}
        if(e.data!==0) return;
        if(widget) window.dispatchEvent(new CustomEvent('streops-widget-ended',{detail:frame.dataset.song}));
        else document.querySelector('.song-ended')?.requestSubmit();
      }
    }});
  }
  // Accumulate time only while media advances. A seek or a paused player is not a listen.
  let measuredFrame=null, previousPosition=0, measuredAt=0, listened=0;
  function sampleListening(){
    if(!frame || !player || failure)return;
    const pos=player.getCurrentTime()||0, now=performance.now();
    if(measuredFrame!==frame){
      measuredFrame=frame;
      listened=0;
    }else if(player.getPlayerState()===1){
      const seconds=(now-measuredAt)/1000, delta=pos-previousPosition;
      if(delta>0 && delta<seconds+1.5)listened+=Math.min(delta,seconds+0.5);
    }
    previousPosition=pos;
    measuredAt=now;
    frame.dataset.listened=String(Math.floor(listened));
  }
  const api=document.createElement('script');
  api.src='https://www.youtube.com/iframe_api';
  let loaded=false;
  setInterval(()=>{
    if(!loaded && document.querySelector('iframe[data-youtube]')) {loaded=true;document.head.append(api);}
    mount();
    if (!ready) return;
    sampleListening();
    if(!panel) return;
    if(player.getPlayerState()===1 && !failure && frame?.tagName!=='AUDIO') playback('playing');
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
