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
  let browserVolume=volume;
  const savedOutput=document.querySelector('.music-audio');
  if (savedOutput) {
    volume=Number(savedOutput.elements.volume.value);
    suspended=savedOutput.elements.quiet.value==='1';
  }
  function draw() {
    const slider=document.querySelector('[data-volume]');
    if (slider) slider.value=volume;
    const percent=document.querySelector('[data-percent]');
    if(percent)percent.value=(suspended?0:volume)+'%';
    const button=document.querySelector('[data-player="imgSound"]');
    if (button) {
      button.setAttribute('aria-pressed',String(suspended));
      button.title=suspended?'Восстановить звук':'Выключить звук';
      button.setAttribute('aria-label',button.title);
    }
  }
  function apply(volumeValue,quiet) {
    volume=volumeValue;
    if (ready) {
      player.setVolume(volume);
      if (quiet && !suspended) {
        resume=[1,3].includes(player.getPlayerState());
        player.mute(); player.pause();
      } else if (!quiet && suspended) {
        player.unMute();
        if (resume) player.play();
        resume=false;
      } else if (!quiet && volume>0) player.unMute();
    }
    suspended=quiet;
    draw();
  }
  function saveRemote(command='',target=0) {
    const form=document.querySelector('.music-audio');
    if (!remote() || !form) return;
    const body=new URLSearchParams(new FormData(form));
    body.set('volume',String(volume)); body.set('quiet',suspended?'1':'0');
    body.set('command',command);body.set('target',String(target));
    lastRequest=lastRequest.then(async()=>{
      const response=await fetch(form.getAttribute('action'),{method:'POST',body});
      if (!response.ok || !(await response.json()).ok) throw Error();
    }).catch(()=>{const note=document.querySelector('.song-route-note');if(note) note.textContent='Не удалось изменить звук в OBS. Повторите действие.';});
  }
  const lastCommand={};
  function applyRemote(){
    if(!widget || !ready || !latestRemote || !frame?.isConnected)return;
    for(const slot of ['transport','seek']){
      const command=latestRemote[slot];
      if(!command || String(command.song)!==frame.dataset.song || lastCommand[slot]===command.id)continue;
      if(slot==='seek' && !player.getDuration())continue;
      lastCommand[slot]=command.id;
      if(command.cmd==='pause'){resume=false;player.pause();}
      if(command.cmd==='play' && !suspended)player.play();
      if(command.cmd==='seek')player.seekTo(command.target);
    }
  }
  window.addEventListener('streops-widget-audio',e=>{
    latestRemote=e.detail;
    if(widget && frame?.isConnected){apply(e.detail.volume,e.detail.quiet);applyRemote();}
  });
  const timestamp=v=>Math.floor(v/60)+':'+String(Math.floor(v%60)).padStart(2,'0');
  let failure=false, failedTimer;
  function playback(state) {
    if (state==='failed'){
      clearTimeout(failedTimer);
      const failedFrame=frame;
      failedTimer=setTimeout(()=>{
        if(!failedFrame?.isConnected || frame!==failedFrame)return;
        if(widget){
          if(widget.dataset.autoSong==='true') window.dispatchEvent(new CustomEvent('streops-widget-ended',{detail:frame.dataset.song}));
        }else if(document.querySelector('#mix-strip.mix-on input[value="mix-hide"]')){
          const form=failedFrame.closest('#music-player')?.querySelector('.song-ended');
          if(form){form.elements.failed.value='1';form.requestSubmit();}
        }
      },2300);
    }else if(state==='playing' || state==='blocked') clearTimeout(failedTimer);
    const labels={loading:'Загрузка',playing:'Играет',paused:'Пауза',blocked:'Нажмите «Включить трек»',failed:'Ошибка воспроизведения'};
    if(widget) widget.dataset.state=state;
    if(state==='playing' && serviceOpen){interrupted=frame;player.pause();return;}
    if(state==='playing')failure=false;
    const label=document.querySelector('#music-player[data-route="browser"] [data-playback]');
    if(label && label.textContent!==labels[state]) label.textContent=labels[state];
  }
  let interrupted=null,serviceOpen=false;
  window.addEventListener('service-open',()=>{
    serviceOpen=true;
    if(panel && ready && player.getPlayerState()===1){interrupted=frame;player.pause();}
    if('mediaSession' in navigator){
      navigator.mediaSession.metadata=null;
      for(const action of ['play','pause','nexttrack','previoustrack','seekto','seekbackward','seekforward']){
        try{navigator.mediaSession.setActionHandler(action,null);}catch{}
      }
    }
  });
  window.addEventListener('service-close',e=>{
    serviceOpen=false;
    if(e.detail?.resume && interrupted && interrupted===frame && ready && !suspended && frame.isConnected)player.play();
    interrupted=null;
    metadata();
  });
  window.addEventListener('listen-replay',()=>{
    if(ready && !serviceOpen && frame?.isConnected){changePosition(0);playOrPause(true);}
  });
  let soundScript;
  function mountSound(node) {
    const parent=node.closest('#music-player,#obs');
    const status=parent.querySelector('.audio-status');
    const start=parent.querySelector('.song-start');
    const active=()=>node===frame && node.isConnected;
    const fail=()=>{
      if(!active())return;
      failure=true;ready=false;playback('failed');
      status.textContent='SoundCloud недоступен. Проверьте доступ к треку или выберите другой заказ.';
    };
    if(!soundScript) soundScript=new Promise((resolve,reject)=>{
      if(window.SC?.Widget) return resolve();
      const script=document.createElement('script');
      script.onload=resolve;script.onerror=()=>{soundScript=null;reject();};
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
        getPlayerState:()=>playing?1:2,play:()=>sc.play(),pause:()=>sc.pause(),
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
        else parent.querySelector('.song-ended')?.requestSubmit();
      });
      bind('READY',()=>{
        clearTimeout(timeout);
        ready=true;failure=false;status.textContent='';
        sc.getDuration(ms=>duration=ms/1000);
        sc.getCurrentSound?.(track=>{
          const cover=parent.querySelector('.track-art');
          if(active() && cover && /^https:\/\/i[0-9]+\.sndcdn\.com\/[a-zA-Z0-9._/-]+$/.test(track?.artwork_url||'')){
            cover.src=track.artwork_url.replace('-large.','-t500x500.');
            cover.dataset.imageFallback=track.artwork_url;
          }
        });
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
  // Keep the next element detached until the server confirms the new queue head.
  let incoming=null;
  function clearFade(){
    if(!incoming)return;
    const {audio,owner}=incoming;
    incoming=null;
    audio.pause();audio.removeAttribute('src');audio.load();
    if(owner===frame)owner.volume=volume/100;
  }
  function blend(){
    if(frame && !frame.isConnected && incoming){mount();return;}
    if(!ready || frame?.tagName!=='AUDIO' || !frame.isConnected || !outputGranted){clearFade();return;}
    const plan=frame.parentElement.querySelector('.fade-plan')?.dataset;
    const remaining=frame.duration-frame.currentTime;
    if(incoming && (incoming.id!==plan?.next || incoming.owner!==frame))clearFade();
    if(!plan?.next || !Number.isFinite(remaining) || remaining>Number(plan.seconds)+5){clearFade();return;}
    if(frame.ended){
      if(incoming && performance.now()-incoming.started>9000)clearFade();
      return;
    }
    if(!incoming){
      const audio=new Audio();
      audio.preload='auto';audio.volume=0;audio.src=plan.src;
      incoming={id:plan.next,audio,owner:frame,started:0};
    }
    const item=incoming, audio=item.audio;
    const length=Math.min(Number(plan.seconds),frame.duration/2,audio.duration/2);
    if(audio.error || audio.ended || !Number.isFinite(length) || !length || remaining>length || frame.seeking){
      if(item.started)clearFade();
      return;
    }
    if(frame.paused || suspended || frame.readyState<3){audio.pause();return;}
    if(audio.readyState<3 || item.failed){frame.volume=volume/100;return;}
    if(audio.paused && !item.pending){
      item.pending=true;
      audio.play().then(()=>{if(incoming!==item)audio.pause();}).catch(e=>{
        if(e.name!=='AbortError')item.failed=true;
      }).finally(()=>item.pending=false);
    }
    if(audio.paused)return;
    item.started=performance.now();
    const t=Math.max(0,Math.min(1,1-remaining/length));
    frame.volume=volume/100*Math.cos(t*Math.PI/2);
    audio.volume=volume/100*Math.sin(t*Math.PI/2);
  }
  setInterval(blend,60);
  window.addEventListener('pagehide',clearFade);
  function mountAudio(audio) {
    const status=audio.parentElement.querySelector('.audio-status');
    const start=audio.parentElement.querySelector('.song-start');
    const play=()=>audio.play().catch(error=>{
      if (audio!==frame || error.name==='AbortError') return;
      failure=error.name!=='NotAllowedError';
      playback(failure?'failed':'blocked');
      if (start) start.hidden=false;
      status.textContent=error.name==='NotAllowedError'?'Нажмите «Включить трек», чтобы разрешить звук.':'Запись недоступна. Повторите попытку или выберите другую песню.';
    });
    player={
      play:play, pause:()=>{audio.pause();incoming?.audio.pause();}, setVolume:v=>{audio.volume=v/100;if(incoming)blend();},
      mute:()=>audio.muted=true, unMute:()=>audio.muted=false,
      getDuration:()=>Number.isFinite(audio.duration)?audio.duration:0,
      getCurrentTime:()=>audio.currentTime, getPlayerState:()=>audio.paused?2:1,
      seekTo:t=>{clearFade();if(audio.readyState) audio.currentTime=t;}
    };
    audio.onpause=()=>{if(audio===frame)playback('paused');};
    audio.onwaiting=()=>{if(audio===frame)playback('loading');};
    audio.onplaying=()=>{if(audio!==frame)return;playback('playing');status.textContent='';if(start)start.hidden=true;};
    audio.onended=()=>{
      if (frame!==audio || !audio.isConnected) return;
      if(widget) window.dispatchEvent(new CustomEvent('streops-widget-ended',{detail:audio.dataset.song}));
      else audio.parentElement.querySelector('.song-ended')?.requestSubmit();
    };
    audio.onerror=()=>{
      if(frame!==audio || !audio.isConnected)return;
      failure=true;playback('failed');
      status.textContent='Не удалось загрузить запись. Проверьте соединение или выберите другую песню.';
      if(start)start.hidden=false;
    };
    ready=true;
    const quiet=widget?!!latestRemote?.quiet:suspended;
    suspended=false;
    apply(widget?(latestRemote?.volume??75):volume,quiet);
    if(!quiet) play(); else {resume=true;playback('paused');}
  }
  let outputGranted=!panel || !navigator.locks;
  if (!outputGranted) {
    const lockKey='streops-audio-'+panel.dataset.channel;
    navigator.locks.request(lockKey,async()=>{
      outputGranted=true;
      mount();draw();metadata();
      await new Promise(resolve=>window.addEventListener('pagehide',resolve,{once:true}));
      outputGranted=false;
    });
    window.addEventListener('pageshow',event=>{if(event.persisted)location.reload();});
  }
  function mount() {
    if(!outputGranted){
      const label=document.querySelector('#music-player[data-route="browser"] [data-playback]');
      if(label && label.closest('#music-player').dataset.id!=='0' && label.textContent!=='Плеер в другой вкладке') label.textContent='Плеер в другой вкладке';
      return;
    }
    let next=document.querySelector('#music-player [data-song],#obs [data-song]');
    if (next!==frame) {
      if(incoming?.started && incoming.id===next?.dataset.song && next.tagName==='AUDIO' &&
         incoming.audio.src===next.src && !incoming.audio.ended && !incoming.audio.error){
        const warmed=incoming.audio;
        incoming=null;
        warmed.dataset.song=next.dataset.song;
        next.replaceWith(warmed);
        next=warmed;
      } else clearFade();
      if(frame?.tagName==='AUDIO'){frame.pause();frame.removeAttribute('src');frame.load();}
      frame=next; player=null; ready=false; failure=false;resume=false;
      if(panel && !remote())volume=browserVolume;
      if(frame) playback('loading');
      if(frame?.dataset.sc) return mountSound(frame);
      if(frame?.tagName==='AUDIO') return mountAudio(frame);
    }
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
  function timeState(){
    if(remote()){
      const status=remote().querySelector('.deck-state').dataset;
      return {duration:Number(status.duration),position:Number(status.position),playing:status.state==='playing'};
    }
    return ready?{duration:player.getDuration()||0,position:player.getCurrentTime()||0,playing:player.getPlayerState()===1}:{duration:0,position:0,playing:false};
  }
  let seeking=false;
  function refresh(){
    mount();
    if(ready && frame?.isConnected){
      applyRemote();
      sampleListening();
      if(widget){
        frame.dataset.position=String(Math.floor(player.getCurrentTime()||0));
        frame.dataset.duration=String(Math.floor(player.getDuration()||0));
      }
    }
    if(!panel)return;
    const {duration,position,playing}=timeState();
    const pause=document.querySelector('[data-player="imgPause"]');
    if(pause){
      pause.classList.toggle('is-playing',playing && !suspended);
      pause.title=playing && !suspended?'Пауза':'Воспроизвести';
      pause.setAttribute('aria-label',pause.title);
    }
    const seek=document.querySelector('[data-seek]');
    if(!seek)return;
    seek.disabled=!duration;
    if(!seeking && !seek.matches(':active')){
      seek.value=duration?position/duration*100:0;
      document.querySelector('[data-clock]').value=timestamp(position);
    }
    seek.setAttribute('aria-valuetext',timestamp(position)+' из '+timestamp(duration));
    document.querySelector('[data-length]').value=duration?timestamp(duration):'–:––';
  }
  function changePosition(value){
    const t=Math.max(0,Math.min(timeState().duration,value));
    if(remote())saveRemote('seek',t);
    else if(ready)player.seekTo(t);
  }
  function playOrPause(play){
    if(suspended && play)apply(volume,false);
    if(remote())saveRemote(play?'play':'pause');
    else if(play && failure && frame?.dataset.sc){frame=null;mount();}
    else if(ready){
      if(play && failure && frame?.tagName==='AUDIO')frame.load();
      play?player.play():player.pause();
    }
  }
  document.addEventListener('input',e=>{
    if(e.target.matches('[data-volume]')){
      apply(Number(e.target.value),false);
      if(!remote()){
        browserVolume=volume;
        try {localStorage.setItem('streops-music-volume',String(volume));} catch {}
      }
      clearTimeout(timer); timer=setTimeout(()=>saveRemote(),160);
    }
    if(e.target.matches('[data-seek]')){
      seeking=true;
      document.querySelector('[data-clock]').value=timestamp(timeState().duration*Number(e.target.value)/100);
    }
  });
  document.addEventListener('change',e=>{
    if(!e.target.matches('[data-seek]'))return;
    seeking=false;
    changePosition(timeState().duration*Number(e.target.value)/100);
  });
  document.addEventListener('pointercancel',()=>{seeking=false;});
  document.addEventListener('click',e=>{
    if(e.target.closest('.song-start')){playOrPause(true);return;}
    const button=e.target.closest('[data-player]');
    if(!button || button.disabled)return;
    const {position,playing}=timeState();
    switch(button.dataset.player){
      case 'imgPrev':changePosition(0);break;
      case 'imgBack':changePosition(position-10);break;
      case 'imgForward':changePosition(position+10);break;
      case 'imgPause':playOrPause(suspended || !playing);break;
      case 'imgSound':apply(volume,!suspended);clearTimeout(timer);saveRemote();break;
    }
  });
  // Rebind media keys when the queue advances, without replacing an active audio element.
  function metadata(){
    if(serviceOpen || !panel || !('mediaSession' in navigator) || !window.MediaMetadata)return;
    const root=document.querySelector('#music-player');
    if(!root || root.dataset.route!=='browser' || root.dataset.id==='0' || !outputGranted){navigator.mediaSession.metadata=null;return;}
    const cover=root.querySelector('.track-art');
    navigator.mediaSession.metadata=new MediaMetadata({
      title:root.querySelector('h2').textContent,artist:root.querySelector('.deck-meta p').textContent,
      artwork:cover?[{src:cover.src}]:[]
    });
    const commands={play:()=>playOrPause(true),pause:()=>playOrPause(false),
      nexttrack:()=>root.querySelector('.deck-next button:not([disabled])')?.click(),
      previoustrack:()=>changePosition(0),seekto:e=>changePosition(e.seekTime),
      seekbackward:e=>changePosition(timeState().position-(e.seekOffset||10)),
      seekforward:e=>changePosition(timeState().position+(e.seekOffset||10))};
    for(const [command,handler] of Object.entries(commands)){
      try {navigator.mediaSession.setActionHandler(command,handler);}catch{}
    }
  }
  function redraw(){
    seeking=false;
    refresh();draw();metadata();
  }
  window.addEventListener('streops-redraw',redraw);
  const main=widget||panel.parentElement;
  new MutationObserver(records=>{
    if(widget || records.some(record=>[...record.addedNodes].some(node=>node.id==='music-player'))){
      const form=document.querySelector('.music-audio');
      if(form){volume=Number(form.elements.volume.value);suspended=form.elements.quiet.value==='1';}
      else if(main.querySelector('#music-player')?.dataset.route==='handoff')suspended=false;
      redraw();
    }
  }).observe(main,{childList:true});
  setInterval(refresh,350);
  redraw();
})();
