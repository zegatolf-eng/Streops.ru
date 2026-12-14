<?php
declare(strict_types=1);
require __DIR__.'/../app/panel.php';
require __DIR__.'/../app/jobs.php';
class UserError extends RuntimeException {}
if (!function_exists('mb_substr')) {
    function mb_substr($s,$a,$b){return implode('',array_slice(preg_split('//u',$s,-1,PREG_SPLIT_NO_EMPTY),$a,$b));}
    function mb_strlen($s){return strlen($s);}
}
function cfg($name){global $key;return $key;}
function check($ok,$case){if (!$ok)throw new Exception($case);}
function twitchHttp($url,$method){
    if (str_contains($url,'/oembed?'))return [200,['title'=>'Track by Artist','html'=>'/tracks/123']];
    if (str_contains($url,'api.song.link')) return [200,['entityUniqueId'=>'song','entitiesByUniqueId'=>['song'=>['type'=>'song','artistName'=>'Artist','title'=>'Song']]]];
    throw new Exception('Unexpected external call');
}
$limits=['autocheck'=>true,'minutes'=>7];
check(str_contains(songSearchText('Minecraft'),'OST'),'OST missing');
check(musicScore(['title'=>'Minecraft OST - Sweden'],'Minecraft')>0,'soundtrack');
check(musicScore(['title'=>'Minecraft Gameplay Music'],'Minecraft')<0,'gameplay');
foreach (['Ведьмак 3','GTA 6','Cyberpunk 2077','Hollow Knight','Unknown game OST'] as $game)check(gameRequest($game),$game);
foreach (['Обзор игры','Game play','Walkthrough music','Подкаст','Реакция на трек','Let’s play','Геймплей с музыкой','Трейлер OST'] as $name)
    check(musicScore(['title'=>$name,'categoryId'=>10])<0,$name);
check(musicScore(['title'=>'Music','description'=>'прохождение игры','categoryId'=>10])<0,'description');
check(musicScore(['title'=>'Testing','description'=>'music'])===0,'weak evidence');
check(musicScore(['title'=>'Artist - Song','liveBroadcastContent'=>'live'])<0,'live');
check(musicScore(['title'=>'Song','genre'=>'Podcast'])<0,'podcast');
check(musicScore(['title'=>'Sweden','genre'=>'Ambient'])>0,'SC music');
$url='https://soundcloud.com/test/track';
check(soundOrder($url,0,$limits)[1]===null,'SC review');
check(soundOrder($url)[1]!==null,'SC owner');
check(externalSongTitle('https://open.spotify.com/track/123')==='Artist Song','external song metadata');
try {externalSongTitle('https://youtu.be/aaaaaaaaaaa');throw new Exception('video accepted');} catch(UserError){}
echo "Music filter OK\n";
