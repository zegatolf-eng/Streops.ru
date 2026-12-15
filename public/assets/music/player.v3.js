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
  const lastAudible={browser:volume||75,obs:75};
  function changeVolume(value){
    const output=remote()?'obs':'browser';
    const next=Math.max(0,Math.min(100,value));
    if(volume>0)lastAudible[output]=volume;
    apply(next,false);
    if(output==='browser'){
      browserVolume=volume;
      try{localStorage.setItem('streops-music-volume',String(volume));}catch{}
    }
    clearTimeout(timer);timer=setTimeout(()=>saveRemote(),160);
  }
  const savedOutput=document.querySelector('.music-audio');
  if (savedOutput) {
    volume=Number(savedOutput.elements.volume.value);
    suspended=savedOutput.elements.quiet.value==='1';
  }
  function draw() {
    const slider=document.querySelector('[data-volume]');
    if (slider){
      slider.value=volume;
      slider.setAttribute('aria-valuetext',suspended?'Звук выключен':volume+'%');
    }
    const percent=document.querySelector('[data-percent]');
    if(percent)percent.value=(suspended?0:volume)+'%';
    const button=document.querySelector('[data-player="imgSound"]');
    if (button) {
      button.setAttribute('aria-pressed',String(suspended || volume===0));
      button.title=suspended || volume===0?'Восстановить звук':'Выключить звук';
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
    if(state==='failed' && !local && panel && frame?.isConnected && !frame.fallbackChecked){
      frame.fallbackChecked=true;
      if(!window.dispatchEvent(new CustomEvent('stream-failed',{detail:frame.dataset.song,cancelable:true})))return;
    }
    if (state==='failed' && !local){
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
    if(state==='playing' && suspended){player.pause();return;}
    if(state==='playing')failure=false;
    const label=document.querySelector('#music-player[data-route="browser"] [data-playback]');
    if(label){label.textContent=labels[state];label.closest('.deck-state').dataset.state=state;}
  }
  let local=null, hlsScript;
  window.addEventListener('listen-replay',()=>{
    if(remote() || (ready && frame?.isConnected)){changePosition(0);playOrPause(true);}
  });
  function hlsLibrary(){
    if(!hlsScript)hlsScript=new Promise((resolve,reject)=>{
      const script=document.createElement('script');
      script.onload=()=>resolve(window.Hls);
      script.onerror=()=>{hlsScript=null;reject(Error('Модуль HLS не загрузился. Обновите страницу.'));};
      script.src='/assets/music/hls-1.6.15.light.min.js';
      document.head.append(script);
    });
    return hlsScript;
  }
  // A temporary signed URL is scoped to the current native audio element.
  async function attachStream(audio,start,fail){
    const id=audio.request=new AbortController();
    const active=()=>audio.isConnected && audio.request===id && !id.signal.aborted;
    try{
      const res=await fetch(audio.dataset.stream,{cache:'no-store',signal:id.signal});
      const data=await res.json();
      if(!active())return;
      if(!res.ok || !data.stream)throw Error(data.error||'Не удалось получить полный поток.');
      // Chromium reports "maybe" even on builds without working native HLS.
      const Hls=window.MediaSource?await hlsLibrary():null;
      if(!active())return;
      if(!Hls?.isSupported()){
        if(!audio.canPlayType('application/vnd.apple.mpegurl'))throw Error('Этот браузер не воспроизводит HLS.');
        audio.src=data.stream;start();return;
      }
      const hls=audio.hls=new Hls({enableWorker:false,maxBufferLength:25});
      hls.on(Hls.Events.ERROR,(_,e)=>{
        if(e.fatal && active())fail('Соединение с потоком прервано. Повторите попытку.');
      });
      hls.once(Hls.Events.MANIFEST_PARSED,()=>{if(active())start();});
      hls.loadSource(data.stream);hls.attachMedia(audio);
    }catch(error){if(active())fail(error.message);}
  }
  function dispose(audio){
    if(!audio)return;
    audio.request?.abort();audio.hls?.destroy();
    audio.pause();audio.removeAttribute('src');audio.load();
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
    if(local)return;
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
      audio.preload='auto';audio.volume=0;audio.src=plan.src;level(audio);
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
  window.addEventListener('pagehide',()=>{clearFade();frame?.pause();});
  let context,leveling=false;
  const graphs=new WeakMap();
  function level(audio){
    if(!panel||!audio||!audio.getAttribute('src')?.startsWith('?audio='))return;
    let graph=graphs.get(audio);
    try{
      if(leveling&&!graph){
        context??=new AudioContext();
        if(context.state!=='running')return;
        const compressor=context.createDynamicsCompressor();
        compressor.threshold.value=-19;compressor.ratio.value=4;
        const gain=context.createGain();gain.gain.value=1.32;
        compressor.connect(gain).connect(context.destination);
        graph={node:context.createMediaElementSource(audio),compressor};
        graphs.set(audio,graph);
      }
      if(graph){graph.node.disconnect();graph.node.connect(leveling?graph.compressor:context.destination);}
    }catch{leveling=false;const box=document.querySelector('[data-leveling]');if(box)box.checked=false;}
  }
  document.addEventListener('change',async e=>{
    if(!e.target.matches('[data-leveling]'))return;
    leveling=e.target.checked;
    if(leveling){
      try{context??=new AudioContext();await context.resume();}
      catch{leveling=false;e.target.checked=false;}
    }
    level(frame);level(incoming?.audio);
  });
  window.addEventListener('library-update',()=>{document.querySelector('[data-leveling]').checked=leveling;});
  function mountAudio(audio) {
    level(audio);
    const status=audio.parentElement.querySelector('.audio-status');
    const start=audio.parentElement.querySelector('.song-start');
    const fail=message=>{
      if(!audio.isConnected || frame!==audio)return;
      failure=true;playback('failed');
      status.textContent=message;
      if(start)start.hidden=false;
    };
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
    audio.onloadedmetadata=()=>{if(audio===frame)refresh();};
    audio.onpause=()=>{if(audio===frame && !failure)playback('paused');};
    audio.onwaiting=()=>{if(audio===frame)playback('loading');};
    audio.onplaying=()=>{if(audio!==frame)return;playback('playing');status.textContent='';if(start)start.hidden=true;};
    audio.onended=()=>{
      if (frame!==audio || !audio.isConnected) return;
      if(local){stopLocal(true);return;}
      if(widget) window.dispatchEvent(new CustomEvent('streops-widget-ended',{detail:audio.dataset.song}));
      else audio.parentElement.querySelector('.song-ended')?.requestSubmit();
    };
    audio.onerror=()=>fail('Не удалось загрузить запись. Проверьте соединение или выберите другую песню.');
    ready=true;
    const quiet=widget?!!latestRemote?.quiet:suspended;
    suspended=false;
    apply(widget?(latestRemote?.volume??75):volume,quiet);
    const begin=()=>{
      if(frame!==audio || !audio.isConnected)return;
      if(!audio.wantPlay || suspended){playback('paused');return;}
      play();
    };
    audio.wantPlay=true;
    if(quiet){resume=true;playback('paused');}
    if(audio.dataset.stream)attachStream(audio,begin,fail);
    else if(!quiet)begin();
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
  // Direct links and private reviews use the very same deck and transport.
  // Keep the queue element paused at its current position. A direct MP3 URL
  // (including any signature) must never go to the server, OBS or history.
  function stopLocal(continueQueue){
    if(!local)return;
    const previous=local;
    local=null;
    const audio=frame;
    frame=previous.frame; player=previous.player; ready=previous.ready; failure=previous.failure;
    dispose(audio);
    previous.holder.remove();previous.current.replaceWith(previous.deck);
    delete previous.root.dataset.local;
    if(ready && frame?.isConnected){
      player.setVolume(volume);
      if(suspended)player.mute();else player.unMute();
      resume=suspended && previous.playing;
      if(continueQueue && previous.playing && !suspended)player.play();
      else if(!failure)playback('paused');
    }
    redraw();
  }
  window.addEventListener('listen-clear',e=>stopLocal(!!e.detail?.resume));
  window.addEventListener('local-listen',e=>{
    const root=document.getElementById('music-player');
    if(!root)return;
    if(!outputGranted || root.dataset.route!=='browser'){
      document.querySelector('.search-note').textContent=outputGranted?'Для прослушивания в этой вкладке выберите «Браузер».':'Плеер уже открыт в другой вкладке.';
      return;
    }
    const item=e.detail;
    if(item.sound ? !/^\d+$/.test(item.sound) : !/^https:\/\//.test(item.src))return;
    const playing=local?local.playing:ready && (player.getPlayerState()===1 || resume);
    stopLocal(false);clearTimeout(failedTimer);clearFade();
    const deck=root.querySelector('.song-deck'),current=deck.cloneNode(true);
    const holder=document.createElement('div'),audio=new Audio();
    local={root,deck,current,holder,frame,player,ready,failure,playing};
    if(ready)player.pause();
    root.dataset.local='1';
    const label=current.querySelector('[data-playback]');
    current.querySelector('.deck-state').replaceChildren(label);
    const back=document.createElement('button');
    back.className='button';back.type='button';back.textContent='К очереди';
    back.onclick=()=>stopLocal(true);
    current.querySelector('.song-output').replaceChildren(back);
    current.querySelector('.deck-meta form')?.remove();
    current.querySelector('.sc-credit')?.remove();
    current.querySelector('.track-art').src=item.cover||'/assets/music/record.svg';
    current.querySelector('h2').textContent=item.title;
    current.querySelector('.deck-meta p').textContent=item.name;
    for(const form of current.querySelectorAll('.song-transport form')){
      const button=form.querySelector('button');
      button.type='button';
      button.dataset.player=button.hasAttribute('data-start-queue')?'imgPause':
        form.closest('.deck-next')?'imgNext':'imgStop';
      button.removeAttribute('data-start-queue');
      form.replaceWith(button);
    }
    for(const control of current.querySelectorAll('[data-player],[data-volume]')){
      control.disabled=control.dataset.player==='imgNext';
    }
    holder.className='local-output';
    const status=document.createElement('small');status.className='audio-status';status.role='status';
    const start=document.createElement('button');start.type='button';start.className='button song-start';start.hidden=true;
    start.textContent='Включить трек';
    audio.dataset.song='local';
    if(item.sound)audio.dataset.stream='?sound-id='+item.sound;
    else audio.src=item.src;
    holder.append(audio,start,status);
    deck.replaceWith(current);current.after(holder);
    frame=audio;failure=false;resume=false;
    playback('loading');mountAudio(audio);redraw();
    window.dispatchEvent(new Event('listen-focus'));
  });
  function mount() {
    if(local)return;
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
      const old=frame;
      frame=next; player=null; ready=false; failure=false;resume=false;
      dispose(old);
      if(panel && !remote())volume=browserVolume;
      if(frame) playback('loading');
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
    else if(ready){
      frame.wantPlay=play;
      if(play && failure){
        clearTimeout(failedTimer);failure=false;
        if(frame.dataset.stream){
          const audio=frame;
          frame=null;dispose(audio);frame=audio;
          playback('loading');mountAudio(audio);return;
        }
        frame.load();
      }
      if(play && frame.dataset.stream && !frame.src)return;
      play?player.play():player.pause();
    }
  }
  document.addEventListener('input',e=>{
    if(e.target.matches('[data-volume]')){
      changeVolume(Number(e.target.value));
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
      case 'imgStop':stopLocal(true);break;
      case 'imgSound':
        if(!volume)changeVolume(lastAudible[remote()?'obs':'browser']);
        else apply(volume,!suspended);
        clearTimeout(timer);saveRemote();break;
    }
  });
  // Rebind media keys when the queue advances, without replacing an active audio element.
  function metadata(){
    if(!panel || !('mediaSession' in navigator) || !window.MediaMetadata)return;
    const root=document.querySelector('#music-player');
    if(!root || root.dataset.route!=='browser' || (!local && root.dataset.id==='0') || !outputGranted){navigator.mediaSession.metadata=null;return;}
    const cover=root.querySelector('.track-art');
    navigator.mediaSession.metadata=new MediaMetadata({
      title:root.querySelector('h2').textContent,artist:root.querySelector('.deck-meta p').textContent,
      artwork:cover?[{src:cover.src}]:[]
    });
    const commands={play:()=>playOrPause(true),pause:()=>playOrPause(false),
      nexttrack:()=>local?stopLocal(true):root.querySelector('.deck-next button:not([disabled])')?.click(),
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
