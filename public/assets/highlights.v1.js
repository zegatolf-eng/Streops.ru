'use strict';
(()=>{
 const $=id=>document.getElementById(id), v=$('hl-video'), c=$('hl-canvas'), file=$('hl-file'), status=$('hl-status'), start=$('hl-start'), end=$('hl-end'), format=$('hl-format'), caption=$('hl-caption'), preview=$('hl-preview'), exp=$('hl-export');
 if(!v||!c)return;
 let objectUrl='',running=false,ctx=c.getContext('2d'),audioCtx,source,dest;
 const bounds=()=>{const a=Number(start.value),b=Number(end.value);if(!Number.isFinite(a)||!Number.isFinite(b)||a<0||b<=a||b>v.duration+.05||b-a>60)throw Error('Выберите отрезок до 60 секунд в пределах видео.');return[a,b]};
 function size(){[c.width,c.height]=format.value==='portrait'?[720,1280]:format.value==='square'?[720,720]:[1280,720]}
 function draw(){const sx=v.videoWidth,sy=v.videoHeight;if(!sx||!sy)return;const ratio=Math.max(c.width/sx,c.height/sy),w=c.width/ratio,h=c.height/ratio;ctx.drawImage(v,(sx-w)/2,(sy-h)/2,w,h,0,0,c.width,c.height);
 const words=caption.value.trim().split(/\s+/),lines=[];ctx.font='bold 34px sans-serif';let line='';for(const word of words){if(ctx.measureText(line+' '+word).width>c.width-80&&line){lines.push(line);line=word}else line+=(line?' ':'')+word}if(line)lines.push(line);const shown=lines.slice(0,3);ctx.textAlign='center';ctx.textBaseline='middle';if(shown.length){ctx.fillStyle='rgba(0,0,0,.75)';ctx.fillRect(20,c.height-115-shown.length*40,c.width-40,shown.length*40+24);ctx.fillStyle='#fff';shown.forEach((s,i)=>ctx.fillText(s,c.width/2,c.height-83-shown.length*40+i*40,c.width-70))}}
 function seek(t){return new Promise((resolve,reject)=>{if(Math.abs(v.currentTime-t)<.04)return resolve();v.addEventListener('seeked',resolve,{once:true});v.addEventListener('error',reject,{once:true});v.currentTime=t})}
 file.addEventListener('change',()=>{if(running)return;if(objectUrl)URL.revokeObjectURL(objectUrl);const f=file.files[0];if(!f)return;objectUrl=URL.createObjectURL(f);v.src=objectUrl;v.hidden=false;status.textContent='Загружаем видео…'});
 v.addEventListener('loadedmetadata',()=>{end.value=Math.min(30,v.duration).toFixed(1);start.value=0;preview.disabled=exp.disabled=false;status.textContent='Видео готово.'});
 v.addEventListener('error',()=>{status.textContent='Не удалось открыть видео в браузере.';preview.disabled=exp.disabled=true});
 preview.addEventListener('click',async()=>{try{const[a]=bounds();v.pause();await seek(a);size();draw();c.hidden=false}catch(e){status.textContent=e.message}});
 exp.addEventListener('click',async()=>{if(running)return;let raf=0,stream,rec;try{
 const[a,b]=bounds();if(!window.MediaRecorder||!c.captureStream)throw Error('Экспорт не поддерживается браузером.');
 running=true;file.disabled=preview.disabled=exp.disabled=true;size();c.hidden=false;v.pause();await seek(a);draw();
 audioCtx??=new AudioContext();if(!source){source=audioCtx.createMediaElementSource(v);dest=audioCtx.createMediaStreamDestination();source.connect(dest);source.connect(audioCtx.destination)}await audioCtx.resume();
 stream=c.captureStream(30);dest.stream.getAudioTracks().forEach(t=>stream.addTrack(t));
 const mime=['video/mp4','video/webm;codecs=vp9,opus','video/webm;codecs=vp8,opus','video/webm'].find(t=>MediaRecorder.isTypeSupported(t));if(!mime)throw Error('Не найден формат записи.');
 rec=new MediaRecorder(stream,{mimeType:mime,videoBitsPerSecond:2200000,audioBitsPerSecond:96000});const chunks=[];rec.ondataavailable=e=>{if(e.data.size)chunks.push(e.data)};
 const finish=new Promise((res,rej)=>{rec.onstop=res;rec.onerror=()=>rej(Error('Ошибка кодирования видео'))});
 v.playbackRate=1;rec.start(500);await v.play();status.textContent='Экспорт в реальном времени…';
 await new Promise((res,rej)=>{const timeout=setTimeout(()=>rej(Error('Видео не удалось воспроизвести полностью.')),((b-a)+15)*1000);function tick(){draw();if(v.currentTime>=b||v.ended){clearTimeout(timeout);res()}else{status.textContent='Экспорт '+Math.floor((v.currentTime-a)/(b-a)*100)+'%';raf=requestAnimationFrame(tick)}}tick()});
 v.pause();rec.stop();await finish;const blob=new Blob(chunks,{type:rec.mimeType});if(!blob.size)throw Error('Пустой результат.');const url=URL.createObjectURL(blob),link=document.createElement('a');link.href=url;link.download='streops-cut.'+(rec.mimeType.includes('mp4')?'mp4':'webm');link.click();setTimeout(()=>URL.revokeObjectURL(url),30000);status.textContent='Экспорт завершён. Файл готов к публикации.';
 }catch(e){status.textContent=e.message}finally{cancelAnimationFrame(raf);v.pause();if(rec?.state==='recording')rec.stop();stream?.getVideoTracks().forEach(t=>t.stop());running=false;file.disabled=preview.disabled=exp.disabled=false}});
})();
