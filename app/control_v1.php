<?php
declare(strict_types=1);
const OPS_OWNER='818241118';
const OPS_LOGIN='zaka_00';
const OPS_PATH=ROOT.'/var/site-control.json';
function opsRead(): array {
 if (is_link(OPS_PATH)) throw new RuntimeException('Invalid site control path');
 if (!file_exists(OPS_PATH)) return ['mode'=>'open','text'=>'','version'=>0,'audit'=>[]];
 if (!is_file(OPS_PATH)||!is_readable(OPS_PATH)) throw new RuntimeException('Site control unavailable');
 $s=json_decode(file_get_contents(OPS_PATH),true,32,JSON_THROW_ON_ERROR);
 if (!is_array($s)||!in_array($s['mode']??null,['open','notice','closed'],true)||
     !is_string($s['text']??null)||!is_int($s['version']??null)||$s['version']<0||!is_array($s['audit']??null)||
     ($s['version']>0 && (!is_string($s['seed']??null)||$s['seed']===''||!is_int($s['step']??null)))) {
  throw new RuntimeException('Invalid site control state');
 }
 return $s;
}
function streopsAdminMark(bool $inChat=false):string {
 $size=$inChat?'1.16em':'28';
 $name='Администратор Streops';
 $svg='<svg class="streops-admin-mark" role="img" aria-label="'.$name.'" width="'.$size.'" height="'.$size.'" viewBox="0 0 32 32" xmlns="http://www.w3.org/2000/svg"><title>'.$name.'</title>'.
    '<path d="M16 1 30 6v8c0 8-6 14-14 17C8 28 2 22 2 14V6Z" fill="#17140f" stroke="#fff1bc" stroke-width="1.5"/>'.
    '<path d="M16 3 28 7v7c0 7-5 12-12 15C9 26 4 21 4 14V7Z" fill="#ffda77"/><path d="M16 3 28 7v7c0 7-5 12-12 15Z" fill="#ecaa3e"/>'.
    '<path fill="#18140d" d="M7 15 16 8h9l-9 7Zm0 8 9-7h9l-9 7Z"/></svg>';
 return $inChat?'<span class="twitch-badges" title="'.$name.'">'.$svg.'</span> ':$svg;
}
function opsIdentity(array $identity): bool {
 return ($identity['id']??null)===OPS_OWNER && ($identity['login']??null)===OPS_LOGIN;
}
function opsOwner(?array $u): bool {
 return $u && opsIdentity(row('SELECT twitch_id AS id,login FROM twitch_accounts WHERE user_id=?',[$u['id']])??[]);
}
function opsLoginCallback(): bool {
 $state=$_SESSION['twitch_login_state']??[];
 return ($state[2]??false)===true && ($state[1]??0)>time() && is_string($state[0]??null) &&
        $state[0]!=='' && hash_equals($state[0],query('state'));
}
function opsPendingOwner(): bool {
 $pending=$_SESSION['pending']??[];
 return ($_SESSION['ops_login']??0)>time() && ($pending[1]??0)>time() &&
        is_array($pending[2]??null) && opsIdentity($pending[2]);
}
function opsMaintenancePass(string $path,string $method,?array $u): bool {
 if ($path==='/' || $path==='/studio-preview') return true;
 // OBS reads the same private chat URL for the document and its polling requests.
 if ($method==='GET' && preg_match('~^/widget/([a-f0-9]{64})$~D',$path,$match)) {
  return (bool)row("SELECT 1 FROM widgets WHERE hash=? AND kind='chat'",[hash('sha256',$match[1])]);
 }
 // The usual CSRF and session checks still run on the allowed form submissions.
 if ($u) return $method==='POST' && $path==='/panel/action' && post('action')==='logout';
 if ($path==='/oauth/twitch/callback') return $method==='GET' && opsLoginCallback();
 return $path==='/two-factor' && opsPendingOwner();
}
function opsText(array $s): string {
 return h($s['text']?:'Идут технические работы. Пожалуйста, зайдите позже.');
}
function opsBlock(array $s,?array $u=null): never {
 http_response_code(503);
 header('Retry-After: 600');
 header('Cache-Control: no-store');
 header('X-Robots-Tag: noindex');
 if(str_starts_with($_SERVER['REQUEST_URI'],'/api/'))jsonOut(['error'=>html_entity_decode(opsText($s),ENT_QUOTES,'UTF-8')],503);
 $logout=$u?actionForm('logout',btn('Выйти из аккаунта')):'';
 htmlPage('Технические работы','<main class="public-main slim"><section class="box content"><h1>Технические работы</h1><p>'.opsText($s).'</p><a class="button" href="/">На главную</a>'.$logout.'</section></main>','public-site');
 exit;
}
function opsBanner():string {
 $s=$GLOBALS['opsState']??null;
 if(!$s)return '';
 $link=($GLOBALS['opsIsOwner']??false)?'<a href="/admin">Управление сайтом</a>':'';
 if($s['mode']==='open'&&!$link)return '';
 $note=$s['mode']==='open'?'':('<strong>'.($s['mode']==='closed'?'Технические работы':'Объявление').'</strong> '.opsText($s));
 return '<aside class="ops-notice" role="status">'.$note.$link.'</aside>';
}
function opsSave(array $s):void {
 $temp=tempnam(dirname(OPS_PATH),'ops-');
 try {
  $body=j($s);
  if(!$temp||!chmod($temp,0600)||file_put_contents($temp,$body)!==strlen($body)||!rename($temp,OPS_PATH)) throw new RuntimeException('Write failed');
 }finally{if($temp&&is_file($temp))unlink($temp);}
}
require_once __DIR__.'/owner.php';
function opsUpdate():never {
 verifyCsrf();
 if (post('op')==='search') {
  if (!ownerUnlocked() || !opsOwner($u=user())) throw new UserError('Откройте список заново.');
  header('Cache-Control: private, no-store');
  header("Content-Security-Policy: default-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");
  ownerUI(opsRead(),$u);
 }
 limit('owner-control:'.OPS_OWNER,8,600);
 $lock=fopen(ROOT.'/var/site-control.lock','c');
 if(!$lock||!flock($lock,LOCK_EX))throw new RuntimeException('Lock failed');
 try{
  // A different session may have revoked this one while we waited for the lock.
  if(!opsOwner(user()))throw new UserError('Войдите снова под аккаунтом владельца.');
  $s=opsRead();
  if(post('version')!==(string)$s['version'])throw new UserError('Настройки изменились. Откройте управление заново.');
  if(post('op')==='service')saveService($s);
  if(post('op')!=='') ownerChange($s,post('op'));
  $mode=post('mode');$text=trim(post('message'));
  if(!in_array($mode,['open','notice','closed'],true)||!mb_check_encoding($text,'UTF-8')||mb_strlen($text)>280||($mode==='notice'&&$text===''))throw new UserError('Проверьте режим и текст объявления до 280 символов.');
  if($mode==='closed'&&post('confirm')!=='yes')throw new UserError('Подтвердите закрытие разделов сайта.');
  $seed=null;
  if(isset($s['seed']))$seed=$s['seed'];
  elseif(($_SESSION['ops_until']??0)>time())$seed=$_SESSION['ops_seed']??null;
  if(!$seed)throw new UserError('Срок настройки истёк. Откройте управление заново.');
  $step=totpMatch(unseal($seed),post('code'));
  if(!$step||$step<=($s['step']??0))throw new UserError('Неверный или уже использованный код. Дождитесь нового кода.');
  $s['audit'][]=['at'=>gmdate('Y-m-d H:i:s'),'from'=>$s['mode'],'to'=>$mode,'actor'=>OPS_OWNER];
  $s['audit']=array_slice($s['audit'],-100);
  $s['seed']=$seed;$s['step']=$step;$s['text']=$text;$s['mode']=$mode;$s['version']++;
  opsSave($s);
  unset($_SESSION['ops_seed'],$_SESSION['ops_until']);
  $_SESSION['ops_saved']=true;
 }finally{flock($lock,LOCK_UN);fclose($lock);}
 go('/admin');
}
function opsPage(array $s,array $u):never {
 header('Cache-Control: private, no-store');
 header('X-Robots-Tag: noindex');
 header("Content-Security-Policy: default-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");
 $labels=['open'=>'Открыт','notice'=>'Открыт с объявлением','closed'=>'Только главная'];
 if(query('view')==='services')servicesAdmin($s);
 if(query('users')==='1') ownerUI($s,$u);
 if(query('view')==='log')adminRender('clock','Журнал сайта','<section>'.adminHistory($s,$labels,100).'</section>');
 if(query('view')!=='site') adminOverview($s,$labels);
 $body='<section><p>Сейчас · '.h($labels[$s['mode']]).'</p>';
 if(!isset($s['seed'])){
  if(empty($_SESSION['ops_seed'])||($_SESSION['ops_until']??0)<=time()){
   [$secret]=totpSecret();$_SESSION['ops_seed']=seal($secret);$_SESSION['ops_until']=time()+600;
  }
  $bits='';$encoded='';
  foreach(str_split(base64_decode(unseal($_SESSION['ops_seed']))) as $c)$bits.=str_pad(decbin(ord($c)),8,'0',STR_PAD_LEFT);
  foreach(str_split($bits,5) as $part)$encoded.='ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'[bindec($part)];
  $body.='<p>Добавьте ключ в приложение-аутентификатор как TOTP, 6 цифр, 30 секунд. Сохраните резервную копию ключа. Он закрепится при первом сохранении.</p><code>'.h($encoded).'</code>';
 }
 $body.='<form method="post" action="/admin">'.csrf().'<input type="hidden" name="version" value="'.$s['version'].'"><fieldset><legend>Выберите режим</legend>';
 $descriptions=['open'=>'Все разделы доступны. Объявление скрыто.','notice'=>'Посетители увидят сообщение над страницей.','closed'=>'Личные кабинеты закроются. Вход владельца останется через /admin.'];
 foreach($labels as $key=>$label) $body.='<label class="mode"><input type="radio" name="mode" value="'.$key.'"'.($key===$s['mode']?' checked':'').'><span>'.h($label).'<small>'.$descriptions[$key].'</small></span></label>';
 $body.='</fieldset><label>Сообщение для посетителей<textarea name="message" rows="3" maxlength="280" placeholder="Например, обновляем плеер до 18:00 МСК">'.h($s['text']).'</textarea><small>До 280 символов. Обязательно для режима с объявлением.</small></label>
 <label class="check closing"><input type="checkbox" name="confirm" value="yes">Подтверждаю закрытие кабинетов</label>
 <div class="submit"><label>Код из приложения<input name="code" autocomplete="one-time-code" pattern="[0-9]{6}" inputmode="numeric" placeholder="000000" required></label><button>Сохранить режим</button></div></form></section>';
 adminRender('site','Доступ к сайту',$body);
}
