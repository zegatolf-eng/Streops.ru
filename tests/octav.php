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
if(pref($ch,'mix-ai')['limit']!==0)throw new RuntimeException('Economy limit');
expectBlocked(fn()=>mixAiConfigure($ch,'',1,false,'openai',''));
setPref($ch,'mix-ai-picks',['taste'=>artistTasteId(mixProfile($ch)),'created'=>time(),'names'=>['Другой']]);
expectBlocked(fn()=>mixAiReserve($ch,'obsolete'));
if(mixAiUsed($ch))throw new RuntimeException('Stale profile billed');
for ($i=0;$i<12;$i++) mixAiReserve($ch);
mixAiReserve($ch,artistTasteId(mixProfile($ch)));
if(mixAiUsed($ch)!==13)throw new RuntimeException('Manual and automatic refresh');
echo "OctavAPI refresh, stale profile and provider isolation OK\n";
