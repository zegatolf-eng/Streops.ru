<?php
declare(strict_types=1);

// Artwork stays in the private media directory. Never serve an unverified tag or upload.
function coverMime(string $bytes): ?string {
    if ($bytes==='' || strlen($bytes)>4194304) return null;
    $info=@getimagesizefromstring($bytes);
    if (!$info || $info[0]<1 || $info[1]<1 || $info[0]>6000 || $info[1]>6000 || $info[0]*$info[1]>20000000) return null;
    return in_array($info['mime'],['image/jpeg','image/png','image/webp'],true)?$info['mime']:null;
}
function id3Size(string $s): int {
    if (strlen($s)!==4 || preg_match('/[\x80-\xff]/',$s)) return -1;
    return (ord($s[0])<<21)|(ord($s[1])<<14)|(ord($s[2])<<7)|ord($s[3]);
}
function mp3Tags(string $path): array {
    $out=['title'=>'','artist'=>'','image'=>''];
    $h=@file_get_contents($path,false,null,0,10);
    if (!$h || strlen($h)<10 || substr($h,0,3)!=='ID3') return $out;
    $v=ord($h[3]); $flags=ord($h[5]); $size=id3Size(substr($h,6));
    if ($v<2 || $v>4 || $size<6 || $size>8388608 || ($v===2 && $flags&64)) return $out;
    $block=file_get_contents($path,false,null,10,$size);
    if (!$block || strlen($block)!==$size) return $out;
    if (($flags&128) && $v<4) $block=str_replace("\xff\0","\xff",$block);
    $i=0;
    if ($flags&64) {
        $i=$v===4?id3Size(substr($block,0,4)):4+unpack('N',substr($block,0,4))[1];
        if ($i<4) return $out;
    }
    $width=$v===2?6:10; $fallback='';
    for ($n=0;$n<512 && $i+$width<=strlen($block);$n++) {
        $tag=substr($block,$i,$v===2?3:4);
        if (!preg_match('/^[A-Z0-9]+$/D',$tag)) break;
        $len=match($v) {
            2=>unpack('N',"\0".substr($block,$i+3,3))[1],3=>unpack('N',substr($block,$i+4,4))[1],
            default=>id3Size(substr($block,$i+4,4)),
        };
        $bits=$v===2?0:ord($block[$i+9]);
        $i+=$width;
        if ($len<=0 || $i+$len>strlen($block)) break;
        $start=$i; $i+=$len;
        if (!in_array($tag,['APIC','PIC','TIT2','TT2','TPE1','TP1'],true) || $bits&($v===4?0x4c:0xe0)) continue;
        $frame=substr($block,$start,$len);
        if ($v===4 && (($flags&128)||($bits&2))) $frame=str_replace("\xff\0","\xff",$frame);
        if ($v===4 && ($bits&1)) $frame=substr($frame,4);
        if (strlen($frame)<2) continue;
        $encoding=ord($frame[0]);
        if ($encoding>3) continue;
        if ($tag!=='APIC' && $tag!=='PIC') {
            if ($len>2048) continue;
            $value=mb_convert_encoding(substr($frame,1),'UTF-8',['ISO-8859-1','UTF-16','UTF-16BE','UTF-8'][$encoding]);
            $value=trim(preg_replace('/[\x00-\x1f\x7f]|\x{feff}/u',' ',$value));
            $out[in_array($tag,['TIT2','TT2'],true)?'title':'artist']=mb_substr($value,0,160);
            continue;
        }
        $end=$v===2?3:strpos($frame,"\0",1);
        if ($end===false || $end+2>=strlen($frame)) continue;
        $type=ord($frame[$end+1]);
        $j=$end+2;
        $step=in_array($encoding,[1,2],true)?2:1;
        $stop=str_repeat("\0",$step);
        while ($j<min(strlen($frame),65536) && substr($frame,$j,$step)!==$stop) $j+=$step;
        $bytes=substr($frame,$j+$step);
        if (!coverMime($bytes)) continue;
        if ($type===3) $out['image']=$bytes;
        elseif ($fallback==='') $fallback=$bytes;
    }
    if ($out['image']==='') $out['image']=$fallback;
    return $out;
}
function coverUpload(): ?string {
    $file=$_FILES['artwork']??[];
    if (!$file || ($file['error']??null)===UPLOAD_ERR_NO_FILE) return null;
    if (!is_string($file['tmp_name']??null) || !is_string($file['name']??null) ||
        !in_array(strtolower(pathinfo($file['name'],PATHINFO_EXTENSION)),['png','jpg','jpeg','webp'],true) ||
        ($file['error']??null)!==UPLOAD_ERR_OK || $file['size']>4194304 || !is_uploaded_file($file['tmp_name']) ||
        !coverMime($bytes=file_get_contents($file['tmp_name']))) throw new UserError('Для обложки выберите JPG, PNG или WebP до 4 МБ и 20 мегапикселей.');
    return $bytes;
}
function storeCover(string $path,string $image): void {
    $tmp=tempnam(dirname($path),'album-');
    if (!$tmp || file_put_contents($tmp,$image,LOCK_EX)!==strlen($image) || !rename($tmp,$path)) {
        if ($tmp && is_file($tmp)) unlink($tmp);
        throw new UserError('Не удалось сохранить обложку в каталоге var.');
    }
}
function libraryCover(array $ch,string $id): never {
    $audio=libraryPath($ch,$id);
    if (!isset(pref($ch,'library')[$id]) || !is_file($audio)) { http_response_code(404); exit; }
    if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
    $path=$audio.'.cover';
    if (!is_file($path)) {
        $image=mp3Tags($audio)['image'];
        $file=@fopen($path,'x');
        if ($file) { fwrite($file,$image); fclose($file); }
    } else $image=file_get_contents($path);
    $type=coverMime($image);
    header('Cache-Control: private, no-cache');
    if (!$type) {header('Location: /assets/music/note-d99c28a867.webp',true,302);exit;}
    header('Content-Type: '.$type);
    header('X-Content-Type-Options: nosniff');
    header('Content-Length: '.strlen($image));
    echo $image;
    exit;
}
function scPicture(mixed $url): string {
    return is_string($url) && preg_match('~^https://i[0-9]+\.sndcdn\.com/[a-zA-Z0-9._/-]{1,400}$~D',$url)?$url:'';
}
function cacheSoundCover(string $url,mixed $raw): void {
    $pic=scPicture($raw);
    if (!$pic) return;
    $path=ROOT.'/var/sc-covers-'.substr(hash('sha256',$url),0,1).'.json';
    $file=@fopen($path,'c+');
    if (!$file) return;
    try {
        if (!flock($file,LOCK_EX)) return;
        $cache=data(stream_get_contents($file));
        $key=hash('sha256',$url);
        unset($cache[$key]); $cache[$key]=$pic;
        rewind($file); ftruncate($file,0);
        fwrite($file,j(array_slice($cache,-256,null,true)));
    } finally {fclose($file);}
}
function coverSource(array $ch,array $track,string $widget=''): string {
    $url=$track['url']??'';
    if (preg_match('/^yt:([a-zA-Z0-9_-]{11})$/D',$url,$m)) return 'https://i.ytimg.com/vi/'.$m[1].'/mqdefault.jpg';
    if (str_starts_with($url,'jamendo:')) return jamendoIndex(substr($url,8))['art']??'/assets/music/note-d99c28a867.webp';
    if (str_starts_with($url,'audius:')) {
        $entry=audiusRead(substr($url,7));
        return audiusImage($entry['item']['cover']??'');
    }
    if (str_starts_with($url,'library:')) {
        $id=substr($url,8);
        if (!preg_match('/^m[a-f0-9]{11}$/D',$id)) return '/assets/music/note-d99c28a867.webp';
        $path=libraryPath($ch,$id).'.cover';
        if (is_file($path) && !filesize($path)) return '/assets/music/note-d99c28a867.webp';
        $stamp=is_file($path)?filemtime($path).'-'.filesize($path):0;
        $base=$widget===''?'/panel/music?':'?client='.$widget.'&';
        return $base.'cover='.$id.'&v='.$stamp;
    }
    return '/assets/music/note-d99c28a867.webp';
}
function coverTag(array $ch,array $track,string $widget='',bool $main=false): string {
    $src=coverSource($ch,$track,$widget);
    return '<img class="track-art" src="'.h($src).'" data-image-fallback="/assets/music/note-d99c28a867.webp" alt="" width="56" height="56" referrerpolicy="no-referrer"'.($main?'':' loading="lazy"').'>';
}
function audioTrack(array $track): bool {
    if (preg_match('/^yt:[a-zA-Z0-9_-]{11}$/D',$track['url'])) return true;
    return preg_match('/^jamendo:[0-9]{1,18}$/D',$track['url']) || (bool)preg_match('/^audius:[a-zA-Z0-9]{3,16}$/D',$track['url']) || str_starts_with($track['url'],'library:');
}
function trackParts(array $track): array {
    $title=$track['title'];
    if (str_starts_with($track['url'],'https://soundcloud.com/') && preg_match('/^(.+) by (.+)$/iD',$title,$m)) return [$m[1],$m[2]];
    $bits=preg_split('/\s+[—–-]\s+/u',$title,2);
    return count($bits)===2?[$bits[1],$bits[0]]:[$title,''];
}
