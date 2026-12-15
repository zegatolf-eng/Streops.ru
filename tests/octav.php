<?php
declare(strict_types=1);
require __DIR__.'/../app/mix_ai.php';
class UserError extends RuntimeException {}
function atomic($fn){return $fn();}
function row(...$args){}
function pref($ch,$name){return $GLOBALS['prefs'][$name]??[];}
function setPref($ch,$name,$value){$GLOBALS['prefs'][$name]=$value;}
function j($v){return json_encode($v);}
function token(){return 'request-id';}
function post($key){return 'octav';}
function seal($key){return 'fixture:'.$key;}
function mixProfile($ch){return ['artists'=>['Дора'],'genres'=>[],'style'=>'balanced'];}
function expectBlocked($fn){
    try {$fn();} catch(UserError){return;}
    throw new RuntimeException('Expected request to be blocked');
}
$ch=['id'=>1];
mixAiConfigure($ch,'sk-octava-'.str_repeat('x',30),10,false,'octav','');
if(pref($ch,'mix-ai')['limit']!==1)throw new RuntimeException('Economy limit');
expectBlocked(fn()=>mixAiConfigure($ch,'',1,false,'openai',''));
setPref($ch,'mix-ai-picks',['taste'=>artistTasteId(mixProfile($ch)),'created'=>time(),'names'=>['Другой']]);
expectBlocked(fn()=>mixAiReserve($ch));
if(mixAiUsed($ch))throw new RuntimeException('Cache spent a request');
setPref($ch,'mix-ai-picks',[]);
mixAiReserve($ch);
expectBlocked(fn()=>mixAiReserve($ch));
echo "OctavAPI cache, provider isolation and daily budget OK\n";
