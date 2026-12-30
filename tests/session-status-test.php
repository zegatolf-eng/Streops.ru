<?php
declare(strict_types=1);
define('ROOT',sys_get_temp_dir().'/streops-session-test-'.bin2hex(random_bytes(6)));
mkdir(ROOT.'/var/session-meta',0700,true);
mkdir(ROOT.'/var/php-sessions',0700,true);
function data(?string $v):array{return json_decode($v??'',true)?:[];}
function unseal(string $v):string{return base64_decode($v,true);}
function seal(string $v):string{return base64_encode($v);}
function j($v):string{return json_encode($v,JSON_THROW_ON_ERROR);}
function sql($q,$p){$GLOBALS['query']=[$q,$p];}
function check(bool $v,string $label):void{if(!$v)throw new RuntimeException($label);echo "PASS $label\n";}
require __DIR__.'/../app/session_status.php';
$sid=str_repeat('a',64);$phpid=str_repeat('b',32);
$marker=sessionMarker($sid);$file=ROOT.'/var/php-sessions/sess_'.$phpid;
file_put_contents($marker,j(['uid'=>7,'ref'=>seal($phpid),'device'=>'Chrome · Windows']));
file_put_contents($file,'fixture');
check(sessionInfo($sid,7)['device']==='Chrome · Windows','verified live backing session');
check(sessionInfo($sid,8)===null,'other account denied');
unlink($file);
check(sessionInfo($sid,7)===null,'missing PHP session excluded');
check(sessionInfo(str_repeat('c',64),7)===null,'legacy row excluded');
$_SESSION=['uid'=>7,'sid'=>$sid];
retireCurrentSession();
check(!file_exists($marker)&&$query[1]===[7,$sid],'logout deletes scoped row and marker');
check(sessionMarker('../test')===null,'invalid session path denied');
rmdir(ROOT.'/var/php-sessions');rmdir(ROOT.'/var/session-meta');rmdir(ROOT.'/var');rmdir(ROOT);
