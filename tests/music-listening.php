<?php
declare(strict_types=1);
require_once __DIR__.'/../app/panel.php';
require_once __DIR__.'/../app/music_view.php';

class UserError extends RuntimeException {}
function verifyListening(bool $ok,string $label): void {
    if (!$ok) throw new RuntimeException($label);
}
function h(mixed $v): string {return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}
function twitchHttp($url,$method): array {
    if ($url==='https://api.music.yandex.net/tracks/345?') {
        return [200,['result'=>[['id'=>345,'title'=>'Ночь','artists'=>[['name'=>'Кино']]]]]];
    }
    if ($url==='https://itunes.apple.com/lookup?id=456&country=ru') {
        return [200,['results'=>[['kind'=>'song','trackId'=>456,'artistName'=>'Кино','trackName'=>'Ночь']]]];
    }
    throw new RuntimeException('Unexpected network request');
}
$base=['id'=>'aB123','duration'=>129,'is_streamable'=>true,'is_available'=>true,'access'=>['stream'=>true],
    'user'=>['name'=>'Дора'],'title'=>'Песня','cover_art_sizes'=>str_repeat('b',58)];
$item=audiusItem($base);
verifyListening($item && $item['song']==='Песня' && $item['duration']===129,'stream metadata');
foreach (['is_streamable'=>false,'is_available'=>false,'access'=>['stream'=>false],'is_stream_gated'=>true,
    'stream_conditions'=>['purchase'=>true],'is_delete'=>true,'is_unlisted'=>true,'is_scheduled_release'=>true,
    'stem_of'=>['id'=>12],'id'=>'../a','duration'=>0,'title'=>'Обзор игры'] as $k=>$v) {
    verifyListening(audiusItem([$k=>$v]+$base)===null,'ineligible '.$k);
}
verifyListening(matchesMusic('Дора — Чёрный список',['черный список дора']),'word order and ё');
verifyListening(!matchesMusic('Toxic',['Toxi$','Токсис']),'artist prefix');
$track=['id'=>2,'url'=>'audius:aB123','title'=>'Дора — Песня'];
verifyListening(audioTrack($track) && songLabel($track)==='Audius' && mixSource($track['url'])==='audius','queue source');
verifyListening(str_contains(songMedia($track),'<audio ') && str_contains(songMedia($track),'https://api.audius.co/v1/tracks/aB123/stream?app_name=STREOPS'),'native audio');
verifyListening(audiusSource("audius:../foo")==='' && audiusImage('../foo')==='/assets/music/record.svg','unsafe URLs');
verifyListening(externalSongTitle('https://music.yandex.ru/album/12/track/345?utm_source=bogus')==='Кино Ночь','Yandex lookup');
verifyListening(externalSongTitle('https://music.apple.com/ru/album/example/333?i=456')==='Кино Ночь','single Apple song');
foreach (['https://music.yandex.ru.fake/track/345','https://music.yandex.ru/album/12','https://user@music.yandex.ru/track/345',
          'https://music.apple.com/ru/album/name/456','https://open.spotify.com/track/invalid'] as $url) {
    try {externalSongTitle($url);throw new RuntimeException('Invalid link accepted');} catch(UserError) {}
}
$row=listeningRow('am:456','<script>','Кино','/assets/music/record.svg','Поиск полной записи',false);
verifyListening(!str_contains($row,'<script>') && !str_contains($row,'href=') && str_contains($row,'data-edition="am:456"') && !str_contains($row,'<iframe'),'safe inline play');
echo "Direct playback, search, metadata and source restrictions OK\n";

$ref=recordingMeta('Дора','Дорадура',134000);
verifyListening(sameRecording($ref,'Дора','Дорадура',134),'exact track');
verifyListening(sameRecording($ref,'Uploader','дора - Дора дура',134),'artist in title with spacing');
verifyListening(!sameRecording($ref,'Дора','Дорадура (ремикс)',134),'no remix substitution');
verifyListening(!sameRecording($ref,'Дора','Дорадура',80),'reject wrong duration');
verifyListening(!sameRecording($ref,'Другой','Дорадура',134),'reject unrelated artist');
verifyListening(!sameRecording(recordingMeta('','Дорадура'),'Дора','Дорадура',134),'insufficient metadata');
$stream='https://playback.media-streaming.soundcloud.cloud/1/playlist.m3u8?x=y';
verifyListening(scTranscoding(['hls_aac_160_url'=>$stream])===$stream,'full stream');
foreach ([['preview_mp3_128_url'=>'https://preview.sndcdn.com/preview.mp3'],['hls_aac_160_url'=>'https://cf.sndcdn.com.invalid/x']] as $bad) {
    try {scTranscoding($bad);throw new RuntimeException('Invalid stream accepted');} catch(UserError) {}
}
$sc=songMedia(['id'=>12,'url'=>'https://soundcloud.com/test/track']);
verifyListening(str_contains($sc,'<audio ') && str_contains($sc,'?sound-id=12') && !str_contains($sc,'iframe'),'SC native transport');
echo "Recording selection and native streaming OK\n";
