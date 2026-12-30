<?php
declare(strict_types=1);
function pref($ch,$key): array {return $GLOBALS['prefs'][$ch['id']][$key]??[];}
function row($sql,$p): ?array {return in_array((string)$p[0],['1','2'],true)?['id'=>(int)$p[0],'owner_id'=>(int)$p[0]]:null;}
function ok($result,$case):void {if(!$result)throw new RuntimeException($case);echo "PASS $case\n";}
require __DIR__.'/../app/highlights.php';
$key=str_repeat('a',64);
$prefs=[1=>['highlight-token'=>['hash'=>hash('sha256',$key)],'highlights'=>['enabled'=>true,'duration'=>45,'sensitivity'=>'high'],'highlight-files'=>['items'=>[['id'=>str_repeat('b',32)],['id'=>'../test']]]]];
ok(highlightsSettings(['id'=>1])===['enabled'=>true,'duration'=>45,'sensitivity'=>'high'],'settings');
ok(highlightsSettings(['id'=>2])===['enabled'=>false,'duration'=>30,'sensitivity'=>'balanced'],'disabled by default');
ok(highlightsAuth('Bearer 1.'.$key)['id']===1,'valid channel key');
ok(highlightsAuth('Bearer 2.'.$key)===null,'foreign channel denied');
ok(highlightsAuth('Bearer 1.'.str_repeat('c',64))===null,'wrong key denied');
ok(highlightsAuth('Bearer 01.'.$key)===null,'malformed key denied');
ok(count(highlightsFiles(['id'=>1]))===1 && highlightsFiles(['id'=>2])===[],'file list scoped and validated');
unset($prefs[1]['highlight-token']);ok(highlightsAuth('Bearer 1.'.$key)===null,'revoked key denied');
