<?php
declare(strict_types=1);
require __DIR__.'/../app/covers.php';

function checkAudio(bool $ok,string $label): void {
    if (!$ok) throw new Exception($label);
}
function packedSize(int $n): string {
    return pack('C4',($n>>21)&127,($n>>14)&127,($n>>7)&127,$n&127);
}
function tagFrame(int $version,string $name,string $value): string {
    $len=strlen($value);
    if ($version===2) return $name.substr(pack('N',$len),1).$value;
    return $name.($version===3?pack('N',$len):packedSize($len))."\0\0".$value;
}
$png=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
$file=tempnam(sys_get_temp_dir(),'streops-audio-');
try {
    foreach ([2,3,4] as $v) {
        $frames=tagFrame($v,$v===2?'TT2':'TIT2',"\x03Группа крови").
            tagFrame($v,$v===2?'TP1':'TPE1',"\x01\xff\xfe".mb_convert_encoding('Кино','UTF-16LE','UTF-8')).
            tagFrame($v,$v===2?'PIC':'APIC',($v===2?"\0PNG":"\0image/png\0")."\x03".str_repeat('a',140)."\0".$png);
        file_put_contents($file,"ID3".chr($v)."\0\0".packedSize(strlen($frames)).$frames);
        $tags=mp3Tags($file);
        checkAudio($tags['title']==='Группа крови' && $tags['artist']==='Кино' && $tags['image']===$png,'ID3 version '.$v);
    }
    foreach (['',"ID3\4\0\0\xff\xff\xff\xff","ID3\3\0\0".packedSize(200).'bad',"ID3\3\0\0".packedSize(10)."APIC\x7f\xff\xff\xff\0\0"] as $invalid) {
        file_put_contents($file,$invalid);
        checkAudio(mp3Tags($file)['image']==='','truncated ID3');
    }
    checkAudio(coverMime('<svg></svg>')===null && coverMime($png.str_repeat('x',4194304))===null,'unsafe image');
    checkAudio(scPicture('https://i1.sndcdn.com/art-123.jpg')!=='' && scPicture('https://i1.sndcdn.com.example.com/a.jpg')==='','allowed cover host');
    checkAudio(!audioTrack(['url'=>'https://www.youtube.com/watch?v=abcdefghijk']),'legacy video');
    checkAudio(trackParts(['url'=>'https://soundcloud.com/test/track','title'=>'Song by Artist'])===['Song','Artist'],'SoundCloud metadata');
    checkAudio(trackParts(['url'=>'library:m0123456789a','title'=>'Кино — Группа крови'])===['Группа крови','Кино'],'MP3 metadata');
} finally { unlink($file); }
echo "Audio tags, covers and sources OK\n";

require_once __DIR__.'/../app/library.php';
function h(mixed $v): string { return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8'); }
function songOptions(array $ch): array { return $ch; }
$one=['id'=>1,'url'=>'library:m00000000001','video_id'=>'m00000000001'];
$two=['id'=>2,'url'=>'library:m00000000002','video_id'=>'m00000000002'];
$sc=['id'=>3,'url'=>'https://soundcloud.com/test/track','video_id'=>'sc0000000001'];
checkAudio(str_contains(fadePlan([],$one,$two),'data-seconds="4" data-next="2"'),'default overlap');
checkAudio(str_contains(fadePlan(['fade'=>6],$one,$two,'abc'),'?audio=m00000000002&amp;client=abc'),'OBS preloading');
foreach ([[$one,null],[$one,$sc],[$sc,$two],[null,$one]] as [$from,$to])
    checkAudio(str_contains(fadePlan([],$from,$to),'data-src=""'),'unsupported transition');
checkAudio(str_contains(fadePlan(['fade'=>0],$one,$two),'data-src=""'),'disabled overlap');
echo "Crossfade planning OK\n";
$video=['url'=>'yt:abcdefghijk','id'=>7];
checkAudio(str_contains(fadePlan(['fade'=>0],$video,null),'data-seconds="4"'),'legacy forced zero migrated');
checkAudio(str_contains(fadePlan(['fade'=>0,'yt_fade'=>true],$video,null),'data-seconds="0"'),'user can disable transitions');
checkAudio(str_contains(fadePlan(['fade'=>6,'yt_fade'=>true],$video,null,'obs'),'data-seconds="6"'),'OBS transition');
