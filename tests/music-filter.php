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
    global $videos;
    parse_str(parse_url($url,PHP_URL_QUERY),$params);
    if (str_contains($url,'/search?')) {
        check(str_contains($params['q'],'OST'),'OST missing');
        return [200,['items'=>array_map(fn($v)=>['id'=>['videoId'=>$v['id']]],$videos)]];
    }
    if (str_contains($url,'/oembed?'))return [200,['title'=>'Track by Artist','html'=>'/tracks/123']];
    return [200,['items'=>$videos]];
}
function video($id,$title,$category=10,$duration='PT3M',$views=5000){
    return ['id'=>str_repeat($id,11),'snippet'=>['title'=>$title,'categoryId'=>(string)$category,'description'=>'Music in this video'],
        'status'=>['embeddable'=>true],'contentDetails'=>['duration'=>$duration],'statistics'=>['viewCount'=>$views]];
}
$key='test';
$limits=['autocheck'=>true,'minutes'=>7,'views'=>1000];
$videos=[video('a','Minecraft Gameplay Music'),video('b','Прохождение Minecraft с музыкой',20),
    video('c','Minecraft OST Full Album',10,'PT2H'),video('d','Minecraft OST',10,'PT3M',15),
    video('e','Minecraft OST - Sweden',20)];
check(resolveSongOrder('Minecraft','',$limits)[1]===str_repeat('e',11),'rank');
foreach (['Ведьмак 3','GTA 6','Cyberpunk 2077','Hollow Knight','Unknown game OST'] as $game)check(gameRequest($game),$game);
foreach (['Обзор игры','Game play','Walkthrough music','Подкаст','Реакция на трек','Let’s play','Геймплей с музыкой','Трейлер OST'] as $name)
    check(musicScore(['title'=>$name,'categoryId'=>10])<0,$name);
check(musicScore(['title'=>'Music','description'=>'прохождение игры','categoryId'=>10])<0,'description');
check(musicScore(['title'=>'Testing','description'=>'music'])===0,'weak evidence');
check(musicScore(['title'=>'Artist - Song','liveBroadcastContent'=>'live'])<0,'live');
check(musicScore(['title'=>'Song','genre'=>'Podcast'])<0,'podcast');
check(musicScore(['title'=>'Sweden','genre'=>'Ambient'])>0,'SC music');
$url='https://youtu.be/aaaaaaaaaaa';
try {resolveSongOrder($url,'',$limits);throw new Exception('gameplay direct');}catch(UserError){}
check(resolveSongOrder($url)[1]===str_repeat('a',11),'owner');
check(soundOrder('https://soundcloud.com/test/track',0,$limits)[1]===null,'SC review');
$key='';
check(resolveSongOrder($url,'',$limits)[1]===null,'no key');
$key='test';
$limits['autocheck']=false;
check(resolveSongOrder('Minecraft','',$limits)[1]===null,'manual');
echo "Music filter OK\n";
