#!/usr/bin/env python3
"""Streops OBS assistant. Analyzes user-owned OBS replay files locally."""
import argparse, base64, getpass, hashlib, json, math, os, statistics, subprocess, sys, time, uuid
from pathlib import Path
import array
import requests
import websocket

API = "https://streops.ru/api/highlights"
def hash64(v):
    return base64.b64encode(hashlib.sha256(v.encode()).digest()).decode()
class OBS:
    def __init__(self, password, port):
        self.ws=websocket.create_connection(f"ws://127.0.0.1:{port}",timeout=10)
        hello=json.loads(self.ws.recv())
        if hello.get("op")!=0: raise RuntimeError("OBS WebSocket hello missing")
        d=hello["d"]; identify={"rpcVersion":1,"eventSubscriptions":0}
        if "authentication" in d:
            a=d["authentication"];identify["authentication"]=hash64(hash64(password+a["salt"])+a["challenge"])
        self.ws.send(json.dumps({"op":1,"d":identify}))
        if json.loads(self.ws.recv()).get("op")!=2: raise RuntimeError("OBS authentication failed")
    def call(self,name):
        i=uuid.uuid4().hex; self.ws.send(json.dumps({"op":6,"d":{"requestType":name,"requestId":i}}))
        while True:
            msg=json.loads(self.ws.recv());d=msg.get("d",{})
            if msg.get("op")==7 and d.get("requestId")==i:
                if not d["requestStatus"]["result"]: raise RuntimeError(name+" failed: "+str(d["requestStatus"].get("comment","")))
                return d.get("responseData",{})
    def close(self): self.ws.close()
def run(cmd, timeout=100):
    p=subprocess.run(cmd,stdout=subprocess.PIPE,stderr=subprocess.PIPE,timeout=timeout,check=True)
    return p.stdout
def probe(p):
    j=json.loads(run(["ffprobe","-v","error","-show_entries","format=duration:stream=codec_type","-of","json",str(p)],20))
    return float(j["format"]["duration"]),any(s["codec_type"]=="audio" for s in j.get("streams",[]))
def activity(p,duration,has_audio):
    # Low-resolution motion and audio amplitude, no video transmitted to AI.
    raw=run(["ffmpeg","-v","error","-threads","1","-i",str(p),"-map","0:v:0","-vf","fps=2,scale=64:36,format=gray","-an","-f","rawvideo","-"],90)
    size=64*36; frames=[raw[i:i+size] for i in range(0,len(raw)-size+1,size)]
    motion=[sum(abs(a-b) for a,b in zip(frames[i-1],frames[i]))/(size*255) for i in range(1,len(frames))]
    loud=[]
    if has_audio:
        pcm=run(["ffmpeg","-v","error","-threads","1","-i",str(p),"-map","0:a:0","-vn","-ac","1","-ar","8000","-f","s16le","-"],60)
        samples=array.array("h");samples.frombytes(pcm)
        if sys.byteorder!="little":samples.byteswap()
        for i in range(0,len(samples)-7999,8000):
            loud.append(math.sqrt(sum(x*x for x in samples[i:i+8000])/8000)/32768)
    n=max(1,int(duration)); return [sum(motion[i*2:i*2+2])/max(1,len(motion[i*2:i*2+2])) for i in range(n)], loud+[0.0]*max(0,n-len(loud))
def choose(motion,loud,length,sensitivity):
    n=min(len(motion),len(loud))
    if n<length:return None
    mbase=max(.012,statistics.median(motion[:n])); abase=max(.015,statistics.median(loud[:n]))
    values=[min(5,m/mbase)*.48+min(5,a/abase)*.52 for m,a in zip(motion[:n],loud[:n])]
    threshold={"high":1.35,"balanced":1.8,"low":2.4}.get(sensitivity,1.8)
    peak=max(range(n),key=lambda i:sum(values[max(0,i-2):i+3])/len(values[max(0,i-2):i+3]))
    score=sum(values[max(0,peak-2):peak+3])/len(values[max(0,peak-2):peak+3])
    if score<threshold or max(motion[max(0,peak-2):peak+3],default=0)<.025 and max(loud[max(0,peak-2):peak+3],default=0)<.035:return None
    start=max(0,min(n-length,peak-int(length*.65)))
    return start,min(100,round(score*20))
def replay(obs):
    try:prev=obs.call("GetLastReplayBufferReplay").get("savedReplayPath","")
    except RuntimeError:prev=""
    previous_stamp=Path(prev).stat().st_mtime_ns if prev and Path(prev).is_file() else 0
    obs.call("SaveReplayBuffer");end=time.monotonic()+25
    while time.monotonic()<end:
        time.sleep(1)
        try:new=obs.call("GetLastReplayBufferReplay").get("savedReplayPath","")
        except RuntimeError:continue
        if new and Path(new).is_file():
            p=Path(new);stat=p.stat()
            if (new!=prev or stat.st_mtime_ns!=previous_stamp) and stat.st_size>0:
                time.sleep(1)
                if p.stat().st_size==stat.st_size:return p
    raise RuntimeError("OBS did not finish a fresh replay")
def encode(p,out,start,length):
    run(["ffmpeg","-v","error","-nostdin","-threads","1","-ss",str(start),"-i",str(p),"-t",str(length),"-map","0:v:0","-map","0:a:0?","-vf","scale=-2:min(720\\,ih)","-r","30","-c:v","libx264","-preset","veryfast","-threads","2","-b:v","1600k","-maxrate","1800k","-bufsize","3600k","-pix_fmt","yuv420p","-c:a","aac","-b:a","96k","-movflags","+faststart",str(out)],150)
def main():
    parser=argparse.ArgumentParser(description=__doc__);parser.add_argument("--port",type=int,default=4455);parser.add_argument("--folder",default=str(Path.home()/"StreopsHighlights"));parser.add_argument("--interval",type=int,default=100);args=parser.parse_args()
    folder=Path(args.folder).expanduser().resolve();folder.mkdir(parents=True,exist_ok=True)
    password=getpass.getpass("OBS WebSocket password: ");key=getpass.getpass("Streops helper key: ").strip()
    if not key:raise SystemExit("Create a key in Streops → Прочее → Нарезки.")
    headers={"X-Streops-Key":"Bearer "+key};last_end=0;started=0;next_scan=0;obs=None
    print("Waiting for stream. Local MP4 folder:",folder,flush=True)
    while True:
        try:
            if obs is None:obs=OBS(password,args.port)
            t=time.monotonic();state=obs.call("GetStreamStatus")
            if not state.get("outputActive") or state.get("outputReconnecting"):
                started=0;next_scan=0;time.sleep(8);continue
            if started==0:started=t;next_scan=t+90
            if not obs.call("GetReplayBufferStatus").get("outputActive"):obs.call("StartReplayBuffer");next_scan=t+90;print("Replay buffer started; warming up.",flush=True)
            if t<next_scan:time.sleep(min(8,next_scan-t));continue
            next_scan=t+max(95,args.interval)
            cfg=requests.get(API,headers=headers,timeout=10)
            if cfg.status_code in (401,403):print("Helper disabled or key invalid. Waiting.",flush=True);continue
            cfg.raise_for_status();conf=cfg.json()
            if not conf.get("enabled"):continue
            p=replay(obs);captured=time.time();dur,audio=probe(p);length=int(conf["duration"])
            if dur<length:continue
            motion,loud=activity(p,dur,audio);found=choose(motion,loud,length,conf["sensitivity"])
            if not found:print("No strong local peak.",flush=True);continue
            start,score=found;clip_end=captured-dur+start+length
            if clip_end-last_end<length:continue
            out=folder/("streops-"+time.strftime("%Y%m%d-%H%M%S")+"-"+uuid.uuid4().hex[:6]+".mp4")
            encode(p,out,start,length);last_end=clip_end;print("Saved",out,"score",score,flush=True)
            if out.stat().st_size>20*1024*1024:print("Too large for site; kept locally.",flush=True);continue
            try:
                with out.open("rb") as f: r=requests.post(API,headers=headers,data={"score":score},files={"video":(out.name,f,"video/mp4")},timeout=60)
                if r.status_code==201:print("Uploaded to Streops.",flush=True)
                else:print("Upload not accepted:",r.status_code,"local MP4 retained.",flush=True)
            except requests.RequestException:print("Upload unavailable; local MP4 retained.",flush=True)
        except KeyboardInterrupt:break
        except (RuntimeError,ValueError,OSError,subprocess.SubprocessError,requests.RequestException,websocket.WebSocketException) as exc:
            print("Waiting / retry:",type(exc).__name__,flush=True)
            if obs:
                try:obs.close()
                except Exception:pass
                obs=None
            time.sleep(12)
    if obs:obs.close()
if __name__=="__main__":main()
