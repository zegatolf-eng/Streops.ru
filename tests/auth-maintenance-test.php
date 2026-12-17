<?php
declare(strict_types=1);
// Isolated tests of the deployed v1 code paths. No bootstrap, database, network or real sessions.
if (PHP_SAPI!=='cli') exit(1);
define('ROOT',sys_get_temp_dir().'/streops-auth-'.bin2hex(random_bytes(10)));
class UserError extends RuntimeException {}
class Redirected extends RuntimeException {}
function go(string $url): never { throw new Redirected($url); }
function query(string $name): string { return $_GET[$name]??''; }
function post(string $name): string { return $_POST[$name]??''; }
function cfg(string $name): string { return 'local-placeholder'; }
function token(): string { return bin2hex(random_bytes(32)); }
function appUrl(): string { return 'https://stage.example.invalid'; }
function row(string $q,array $args=[]): ?array {
    if (!str_contains($q,'FROM twitch_accounts WHERE user_id=?')) throw new LogicException('Unexpected SQL');
    return $GLOBALS['accounts'][$args[0]]??null;
}
require __DIR__.'/../app/control_v1.php';
require __DIR__.'/../app/twitch.php';
require __DIR__.'/../app/twitch_login_v1.php';

function expect(bool $ok,string $case): void {
    if (!$ok) throw new RuntimeException('Failed: '.$case);
    echo 'PASS '.$case.PHP_EOL;
}
function denied(callable $fn): bool {
    try { $fn(); } catch (UserError $e) { return true; }
    return false;
}
function newLogin(bool $owner): string {
    try { twitchLoginStart($owner); }
    catch (Redirected $e) {
        parse_str((string)parse_url($e->getMessage(),PHP_URL_QUERY),$params);
        return $params['state'];
    }
}
$accounts=[
    1=>['id'=>OPS_OWNER,'login'=>OPS_LOGIN],
    2=>['id'=>'123','login'=>OPS_LOGIN],
    3=>['id'=>OPS_OWNER,'login'=>'someone_else'],
];
expect(!opsOwner(null) && !opsOwner(['id'=>4]),'missing identity');
expect(opsOwner(['id'=>1]) && !opsOwner(['id'=>2]) && !opsOwner(['id'=>3]),'both Twitch identifiers required');
$other=['id'=>2];
expect(opsMaintenancePass('/','GET',null) && !opsMaintenancePass('/panel','GET',$other),'maintenance landing and panel');
expect(!opsMaintenancePass('/api/live','GET',null) && !opsMaintenancePass('/login/twitch','GET',null),'maintenance API and ordinary login denied');
$_POST=['action'=>'logout'];
expect(opsMaintenancePass('/panel/action','POST',$other) && !opsMaintenancePass('/panel/action','GET',$other),'signed-in logout only via POST');
$_POST=['action'=>'twitch-connect'];
expect(!opsMaintenancePass('/panel/action','POST',$other),'other panel mutations denied');
$_SESSION=['ops_login'=>time()+50,'pending'=>[1,time()+50,$accounts[1]]];
$old=newLogin(false);
$_GET=['state'=>$old];
$callback='/oauth/twitch/callback';
expect(!isset($_SESSION['pending']) && !isset($_SESSION['ops_login']) && !opsMaintenancePass($callback,'GET',null),'regular login clears stale owner challenge');
$current=newLogin(true);
expect(!opsMaintenancePass($callback,'GET',null) && denied('twitchLoginFinish') && $_SESSION['twitch_login_state'][0]===$current,'old callback cannot erase new state');
$_GET=['state'=>$current];
expect(opsMaintenancePass($callback,'GET',null) && !opsMaintenancePass($callback,'POST',null),'owner callback is bound to state and GET');
expect(denied('twitchLoginFinish') && !isset($_SESSION['twitch_login_state']) && !opsLoginCallback(),'cancellation consumes matching state');
$_SESSION['twitch_login_state']=[$current,time()-1,true];
expect(!opsLoginCallback(),'expired owner callback rejected');
$_SESSION=['pending'=>[1,time()+60,$accounts[1]]];
expect(!opsPendingOwner(),'normal challenge cannot open maintenance path');
$_SESSION['ops_login']=time()+60;
expect(opsMaintenancePass('/two-factor','POST',null),'owner second step admitted');
$_SESSION['pending'][2]=$accounts[2];
expect(!opsPendingOwner(),'another Twitch account denied');
$_SESSION['pending']=[1,time()-1,$accounts[1]];
expect(!opsPendingOwner(),'expired pending grant denied');

$_SESSION=['twitch_state'=>[$current,time()+60,1,0]];
$_GET=['state'=>$old];
$owner=['id'=>1,'auth_version'=>0];
$channel=['owner_id'=>1];
expect(denied(fn()=>twitchFinish($owner,$channel)) && isset($_SESSION['twitch_state']),'old connection callback preserves newer request');
twitchDisconnect(['credentials'=>null]);
expect(!isset($_SESSION['twitch_state']),'disconnect cancels outstanding connection');

mkdir(ROOT.'/var',0700,true);
try {
    expect(opsRead()['version']===0,'first-run state allowed');
    file_put_contents(OPS_PATH,'{"mode":"closed","version":1,"text":"","audit":[]}');
    $invalid=false;
    try { opsRead(); } catch (RuntimeException $e) { $invalid=true; }
    expect($invalid,'incomplete saved state cannot reset second factor');
} finally {
    if (is_file(OPS_PATH)) unlink(OPS_PATH);
    rmdir(ROOT.'/var'); rmdir(ROOT);
}
