<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||getenv('GITHUB_ACTIONS')!=='true'||file_exists(__DIR__.'/../.env'))exit(2);
require __DIR__.'/../app/bootstrap.php';
$config=['DB_HOST'=>'127.0.0.1','DB_DATABASE'=>'owner_ci','DB_USERNAME'=>'root','DB_PASSWORD'=>'root','APP_KEY'=>base64_encode(random_bytes(32))];
require ROOT.'/app/control_v1.php';
require ROOT.'/app/auth_v1.php';
require ROOT.'/app/access.php';
require ROOT.'/app/panel.php';
class Done extends Exception {}
function infoPage($title,$html,$u){throw new Done($html);}
function check($ok,$msg){if(!$ok)throw new Exception($msg);}
function deny($fn){try{$fn();}catch(UserError){return;}throw new Exception('expected rejection');}
function page($uid){
    $_GET=['uid'=>(string)$uid];
    try{ownerUI(opsRead(),['id'=>1]);}catch(Done $e){return $e->getMessage();}
}
session_start();
$_SESSION=['uid'=>1,'sid'=>token(),'csrf'=>token()];
foreach([1,2] as $id) {
    sql('INSERT INTO users(id,name,email,password) VALUES(?,?,?,?)',[$id,'<img>','user'.$id.'@example.invalid','do-not-display']);
    sql('INSERT INTO channels(id,owner_id) VALUES(?,?)',[$id,$id]);
    sql('INSERT INTO sessions(id,user_id) VALUES(?,?)',[$id===1?$_SESSION['sid']:token(),$id]);
}
sql('INSERT INTO twitch_accounts VALUES (?,?,?)',[OPS_OWNER,1,OPS_LOGIN]);
function change($op,$extra=[]){
    $seed=totpSecret()[0];
    $s=opsRead();
    $s['seed']=seal($seed);
    $s['step']=0;
    opsSave($s);
    $h=hash_hmac('sha1',pack('N2',0,intdiv(time(),30)),base64_decode($seed),true);
    $code=sprintf('%06d',(unpack('N',substr($h,ord($h[19])&15,4))[1]&0x7fffffff)%1000000);
    $_POST=$extra+['op'=>$op,'version'=>(string)$s['version'],'csrf'=>$_SESSION['csrf'],'code'=>$code,'uid'=>'2','channel'=>'2','reason'=>'<script>','confirm'=>'yes','revision'=>(string)(pref(['id'=>2],'owner-policy')['revision']??0)];
    try {opsUpdate();} catch(Done $e){return;}
}
$ch=['id'=>2];
check(!str_contains(page(2),'user2@'),'locked');
deny(fn()=>change('block'));
change('unlock');
check(ownerUnlocked()&&str_contains(page(0),'&lt;img&gt;'),'unlock');
$_POST['version']=(string)opsRead()['version'];
deny(fn()=>opsUpdate());
deny(fn()=>change('block',['uid'=>'1','channel'=>'1']));
change('block');
check(!row('SELECT id FROM sessions WHERE user_id=2') && pref($ch,'owner-policy')['blocked'],'block');
change('unblock');
check(!pref($ch,'owner-policy')['blocked'],'unblock');
change('plan',['plan'=>'start','until'=>gmdate('Y-m-d',time()+172800)]);
check(plan($ch)==='start','override');
sql('UPDATE channel_access SET expires_at=UTC_TIMESTAMP()');
check(plan($ch)==='pro','expiry');
sql('DELETE FROM rate_limits');
change('quota',['daily'=>'2','monthly'=>'3']);
deny(fn()=>change('quota',['daily'=>'2','monthly'=>'1']));
deny(fn()=>change('quota',['daily'=>'1','monthly'=>'3','revision'=>'0']));
$oct=['provider'=>'octav'];
$id=mixCharge($ch,$oct,'first');
deny(fn()=>mixCharge($ch,$oct,'first'));
check(mixCharge($ch,$oct,null)===$id,'artist preserves ID');
deny(fn()=>mixCharge($ch,$oct,null));
check(mixWindow(['day'=>'2026-12-15','count'=>2],'2026-12-16')===[0,2],'legacy usage');
check(mixWindow(['day'=>'2026-12-15','count'=>2],'2027-01-01')===[0,0],'reset');
setPref($ch,'mix-ai-usage',['month'=>gmdate('Y-m'),'total'=>3]);
deny(fn()=>mixCharge($ch,$oct,'monthly'));
$html=page(2);
check(str_contains($html,'user2@')&&!str_contains($html,'do-not-display')&&!str_contains($html,'<script>')&&str_contains($html,'&lt;script&gt;'),'safe view');
function sampleView($name,$html) {
    check(str_contains($html,'owner-v1.css')&&str_contains($html,'aria-current="page"'),'shell');
    echo 'VIEW-'.$name.' '.base64_encode(gzencode($html))."\n";
}
sampleView('profile',$html);
sampleView('list',page(0));
foreach(['home','site','log'] as $view) {
    $_GET=['view'=>$view];
    try { opsPage(opsRead(),['id'=>1]); } catch(Done $e){sampleView($view,$e->getMessage());}
}
check(!pref(['id'=>1],'owner-policy'),'isolated channels');
$_SESSION['owner_read_until']=0;
check(!ownerUnlocked(),'timeout');sampleView('gate',page(2));
echo "Owner controls passed\n";
