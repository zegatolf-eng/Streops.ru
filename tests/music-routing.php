<?php
declare(strict_types=1);
require __DIR__.'/../app/panel.php';
class UserError extends RuntimeException {}
function data(?string $value):array{return json_decode($value??'[]',true);}
function row(string $sql,array $args):array{
    global $prefs;
    if (count($args)===1) return ['hash'=>'widget'];
    return ['value'=>json_encode($prefs[$args[1]]??[])];
}
function expectMode(string $expected):void{
    $result=musicOutput(['id'=>1]);
    if ($expected!==$result['mode']) throw new Exception("Expected $expected, got ".$result['mode']);
}
expectMode('browser');
$prefs['music-output']=['hash'=>'widget','client'=>'a'];
expectMode('offline');
$prefs['music-widget-seen']=['hash'=>'widget','client'=>'b','time'=>time()];
expectMode('offline');
$prefs['music-widget-seen']['client']='a';
expectMode('obs');
$prefs['music-widget-seen']['time']-=30;
expectMode('offline');
$prefs['music-widget-seen']['time']=time();
$prefs['music-output']=['until'=>time()+25,'previous'=>'a'];
$prefs['music-widget-seen']['song']='42';
expectMode('handoff');
$prefs['music-widget-seen']['song']='';
expectMode('browser');
if (soundUrl('https://m.soundcloud.com/forss/flickermood?si=test')!=='https://soundcloud.com/forss/flickermood') throw new Exception('URL mismatch');
try {soundUrl('https://m.soundcloud.com/cloudflare');throw new Exception('Profile accepted');} catch (UserError) {}
echo "Music routing OK\n";
