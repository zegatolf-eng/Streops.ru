<?php
declare(strict_types=1);
// No external requests or real credentials: exercise provider responses and job state.
class UserError extends RuntimeException {}
class RequestThrottled extends UserError {}
function cfg($key):string{return $GLOBALS['token'];}
function now():string{return gmdate('Y-m-d H:i:s');}
function pref($ch,$key):array{return $GLOBALS['prefs'][$key]??[];}
function row($q,$p):?array{
    if(str_contains($q,'telegram_link_requests')){foreach($GLOBALS['reverse']??[] as $r)if($r['token_hash']===$p[0]&&$r['bot_id']===$p[1]&&!empty($r['valid']))return $r;return null;}
    if(str_contains($q,'auth_tokens'))return $GLOBALS['tokens'][$p[0]]??null;
    if(str_contains($q,'telegram_accounts')){
        foreach($GLOBALS['accounts']??[] as $a){
            if(str_contains($q,'telegram_id=?')&&$a['telegram_id']===(string)$p[0]&&$a['bot_id']===$p[1])return $a;
            if(str_contains($q,'user_id=?')&&(string)$a['user_id']===(string)$p[0]&&(!isset($p[1])||$a['bot_id']===$p[1]))return $a;
        }
        return null;
    }
    if(str_contains($q,'FROM users'))return ['id'=>(int)$p[0],'auth_version'=>1];
    if(str_contains($q,'FROM channels'))return (string)$p[0]==='1'?$GLOBALS['ch']:null;
    return null;
}
function appUrl():string{return 'https://streops.ru';}
function future($t):string{return gmdate('Y-m-d H:i:s',time()+$t);}
function requirePermission($ch,$key):void{}
function limit(...$args):void{if(in_array($args[0],$GLOBALS['throttled']??[],true))throw new RequestThrottled('rate limit');}
function setPref($ch,$key,$v):void{$GLOBALS['prefs'][$key]=$v;}
function atomic($f):mixed{return $f();}
function plan($ch):string{return $GLOBALS['plan'];}
function appToken():string{return 'test';}
function j($v):string{return json_encode($v,JSON_THROW_ON_ERROR);}
function data($v):array{return $v?json_decode($v,true):[];}
function helix(...$args):array{return [200,['data'=>$GLOBALS['streams']]];}
function twitchHttp($url,$method,$headers=[],$payload=null):array{
    if(str_ends_with($url,'/getChat'))return [200,['ok'=>true,'result'=>['type'=>'channel','id'=>-100123,'title'=>'Test channel']]];
    if(str_ends_with($url,'/getChatMember'))return [200,['ok'=>true,'result'=>['status'=>'administrator','can_post_messages'=>$GLOBALS['permission']]]];
    if(str_contains($url,'/getChat?'))return [200,['ok'=>true,'result'=>['type'=>'channel','id'=>-100123,'description'=>$GLOBALS['description']]]];
    if(str_contains($url,'/getChatMember?'))return [200,['ok'=>true,'result'=>['status'=>'administrator','can_post_messages'=>$GLOBALS['permission']]]];
    if(str_ends_with($url,'/sendMessage')||str_ends_with($url,'/sendPhoto')){
        $GLOBALS['sends']++;
        $GLOBALS['sent']=json_decode($payload,true);
        if(!empty($GLOBALS['rejectEmoji'])&&(!empty($GLOBALS['sent']['entities'])||!empty($GLOBALS['sent']['caption_entities']))) return [400,['ok'=>false,'description'=>'Bad Request: CUSTOM_EMOJI_INVALID']];
        if($GLOBALS['fail'])throw new UserError('network');
        return [200,['ok'=>true]];
    }
    throw new LogicException('Unexpected URL');
}
function sql($q,$p=[]):object{
    if(str_starts_with($q,'INSERT INTO telegram_link_requests')){$GLOBALS['reverse'][$p[1]]=['bot_id'=>$p[0],'telegram_id'=>$p[1],'token_hash'=>$p[2],'username'=>$p[3],'display_name'=>$p[4],'valid'=>true];return new class{};}
    if(str_starts_with($q,'DELETE FROM telegram_link_requests')){
        if(str_contains($q,'token_hash=?')){foreach($GLOBALS['reverse']??[] as $k=>$r)if($r['token_hash']===$p[0]&&$r['bot_id']===$p[1])unset($GLOBALS['reverse'][$k]);}
        elseif(str_contains($q,'telegram_id=?'))unset($GLOBALS['reverse'][$p[1]]);
        return new class{};
    }
    if(str_starts_with($q,'INSERT INTO telegram_accounts')){
        $GLOBALS['accounts'][(int)$p[0]]=['user_id'=>$p[0],'bot_id'=>$p[1],'telegram_id'=>$p[2],'username'=>$p[3],'display_name'=>$p[4]];return new class{};
    }
    if(str_starts_with($q,'DELETE FROM auth_tokens')){foreach($GLOBALS['tokens'] as $k=>$v)if((string)$v['user_id']===(string)$p[0])unset($GLOBALS['tokens'][$k]);return new class{};}
    if(str_starts_with($q,'DELETE FROM telegram_accounts')){unset($GLOBALS['accounts'][(int)$p[0]]);return new class{};}
    if(str_starts_with($q,'INSERT IGNORE INTO rate_limits')){
        $seen=isset($GLOBALS['claimed'][$p[0]]);$GLOBALS['claimed'][$p[0]]=true;
        return new class($seen){function __construct(private bool $seen){}function rowCount(){return (int)!$this->seen;}};
    }
    if(str_starts_with($q,'INSERT IGNORE')){$GLOBALS['queued'][$p[2]]=$p;return new class{function rowCount(){return 1;}};}
    if(!str_contains($q,"status='dispatching'"))throw new LogicException('Unexpected SQL');
    $ok=$GLOBALS['status']==='pending';
    if($ok)$GLOBALS['status']='dispatching';
    return new class($ok){function __construct(private bool $ok){} function rowCount(){return (int)$this->ok;}};
}
function ok($result,$case):void{if(!$result)throw new RuntimeException($case);echo "PASS $case\n";}
function denied($fn):bool{try{$fn();return false;}catch(UserError){return true;}}
require __DIR__.'/../app/jobs.php';
$token='11111:fixture-not-a-token';$ch=['id'=>1,'owner_id'=>1,'twitch_id'=>'123','twitch_login'=>'example'];$plan='pro';
$challenge=['code'=>'streops-'.str_repeat('a',32),'expires'=>time()+900];
$description='other';$permission=true;$sends=0;$fail=false;$status='pending';$queued=[];
ok(denied(fn()=>telegramVerify($ch,'-100123',$challenge)),'foreign description rejected');
$description="Info\n".$challenge['code'];$permission=false;
ok(denied(fn()=>telegramVerify($ch,'-100123',$challenge)),'missing bot permission rejected');
$permission=true;
ok(denied(fn()=>telegramVerify($ch,'-100123',['code'=>$challenge['code'],'expires'=>time()-1])),'expired code rejected');
$link=telegramVerify($ch,'-100123',$challenge);
ok(telegramLinked($ch,$link)&&!telegramLinked($ch,['target'=>'-100123']),'verified binding only');
ok(!telegramLinked(['twitch_id'=>'999'],$link),'other Twitch account denied');
$token='22222:fixture-not-a-token';ok(!telegramLinked($ch,$link),'bot replacement needs rebind');$token='11111:fixture-not-a-token';
$prefs=['telegram'=>$link,'telegram-draft'=>['message'=>'{channel}: {title} ({category})','button'=>'К эфиру']];
eventJobs($ch,'stream.online','event-1',['id'=>'888']);
eventJobs($ch,'stream.online','event-2',['id'=>'888']);
ok(count($queued)===1 && isset($queued['stream:888']),'dedup key stable per stream');
$payload=json_decode($queued['stream:888'][4],true);$job=['id'=>1,'created'=>now()];
$streams=[];ok(!deliverTelegram($ch,$job,$payload)&&$sends===0,'offline ignored');
$streams=[['id'=>'888','title'=>'Ночной эфир','game_name'=>'Music']];
$plan='start';ok(!deliverTelegram($ch,$job,$payload)&&$sends===0,'plan checked');$plan='pro';
ok(!deliverTelegram($ch,['id'=>1,'created'=>gmdate('Y-m-d H:i:s',time()-700)],$payload),'stale event ignored');
ok(deliverTelegram($ch,$job,$payload)&&$sends===1,'dispatch succeeded');
ok($sent['text']==='example: Ночной эфир (Music)'&&$sent['reply_markup']['inline_keyboard'][0][0]['url']==='https://www.twitch.tv/example','real stream metadata and button');
ok(!deliverTelegram($ch,$job,$payload)&&$sends===1,'second dispatch blocked');
$status='pending';$fail=true;
try{deliverTelegram($ch,$job,$payload);throw new LogicException('expected error');}catch(RuntimeException $e){ok($status==='dispatching','ambiguous result not pending');}
ok(!deliverTelegram($ch,$job,$payload)&&$sends===2,'ambiguous dispatch cannot repeat');
$prefs['telegram']=[];$status='pending';ok(!deliverTelegram($ch,$job,$payload)&&$sends===2,'revoked binding blocks queued job');

$picture=telegramPayload($ch,['thumbnail_url'=>'https://static-cdn.jtvnw.net/previews/live_user_example-{width}x{height}.jpg'],['message'=>'😀 [[emoji:12345]] {channel}','photo_mode'=>'stream','button_on'=>false],'-100123');
ok(isset($picture['photo'],$picture['caption_entities'])&&!isset($picture['reply_markup'],$picture['text'])&&$picture['caption_entities'][0]['offset']===3,'photo caption and UTF-16 emoji offset');
$fallback=telegramPayload($ch,[],['message'=>'[[emoji:12345]]','button_icon'=>'12345','button_style'=>'primary'],'-100123',false);
ok($fallback['text']==='✨'&&!isset($fallback['entities'],$fallback['reply_markup']['inline_keyboard'][0][0]['icon_custom_emoji_id']),'premium fallback');
ok(!telegramHttps('https://127.0.0.1/x')&&!telegramHttps('https://user@example.com/x')&&!telegramHttps('http://example.com/x')&&telegramHttps('https://example.com/photo.jpg'),'image URL policy');
$prefs=['telegram'=>$link,'telegram-draft'=>['message'=>'[[emoji:12345]]','photo_mode'=>'url','photo_url'=>'https://example.com/image.jpg']];
$status='pending';$fail=false;$rejectEmoji=true;$before=$sends;
ok(deliverTelegram($ch,$job,$payload)&&$sends===$before+2&&!isset($sent['caption_entities'])&&$sent['caption']==='✨','definitive rejection falls back once');
require __DIR__.'/../app/telegram_bot.php';
$defaults=telegramDefaults();
$ready=telegramPayload($ch,['title'=>'New stream','game_name'=>'Just Chatting'],[],'-100123');
ok(str_contains($ready['text'],'New stream')&&str_contains($ready['text'],'Just Chatting')&&$ready['reply_markup']['inline_keyboard'][0][0]['text']==='Зайти на стрим','ready template dynamic Twitch metadata');
ok(telegramBotCanPost(['status'=>'creator'],true)&&!telegramBotCanPost(['status'=>'creator'],false),'only user can be channel creator');
ok(telegramBotCanPost(['status'=>'administrator','can_post_messages'=>true],false)&&!telegramBotCanPost(['status'=>'administrator','can_post_messages'=>false],false),'bot requires post permission');
ok(telegramId(123)==='123'&&telegramId('-100123')===''&&telegramId([])==='','private user IDs validated');
ok(strlen(telegramWebhookSecret())===64,'webhook secret derived');

$code=str_repeat('a',48);$tokens=[hash('sha256',$code)=>['user_id'=>1,'payload'=>telegramBotId().':1']];$accounts=[];
$prefs=['telegram'=>[]];$rejectEmoji=false;$sent=[];$permission=true;
ok(!telegramBotStart('123','a_'.str_repeat('b',48)),'incorrect opaque deep link rejected');
ok(telegramBotStart('123','a_'.$code,['username'=>'fixture','first_name'=>'Test']),'valid link connects personal account');
ok(telegramAccountMatches($ch,'123')&&telegramBotCurrent('123')['id']===1,'account persists without channel');
ok($tokens===[]&&($sent['reply_markup']['keyboard'][0][0]['text']??'')==='➕ Добавить канал'&&empty($prefs['telegram']),'start opens menu instead of selecting channel');
ok(!telegramBotStart('456','a_'.$code),'consumed link rejected');
ok(telegramBotCurrent('456')===null,'foreign Telegram account denied');
$code2=str_repeat('b',48);$tokens[hash('sha256',$code2)]=['user_id'=>2,'payload'=>telegramBotId().':1'];
ok(denied(fn()=>telegramBotStart('123','a_'.$code2)),'Telegram identity cannot bind to second site account');
$code3=str_repeat('c',48);$tokens[hash('sha256',$code3)]=['user_id'=>1,'payload'=>telegramBotId().':0'];
ok(!telegramBotStart('123','a_'.$code3),'stale auth version invalidates link');
telegramBotBeginPick($ch,'123');$request=$prefs['telegram-bot-pending']['request'];
ok(isset($sent['reply_markup']['keyboard'][0][0]['request_chat']),'add channel opens native Telegram selector');
ok(denied(fn()=>telegramBotShared('456',['chat_id'=>-100123,'request_id'=>$request])),'foreign user cannot consume channel selection');
ok(denied(fn()=>telegramBotShared('123',['chat_id'=>-100123,'request_id'=>$request+1])),'wrong request cannot consume channel selection');
$permission=false;ok(denied(fn()=>telegramBotShared('123',['chat_id'=>-100123,'request_id'=>$request])),'missing bot posting rights denied');
$permission=true;telegramBotShared('123',['chat_id'=>-100123,'request_id'=>$request]);
ok(telegramLinked($ch,$prefs['telegram'])&&telegramAccountMatches($ch,'123'),'channel and personal account connected separately');
$active=$prefs['telegram'];
telegramAccountUnlink($ch);
ok(telegramBotCurrent('123')===null&&$prefs['telegram']===$active,'revoking account preserves existing announcement channel');

$reverse=[];$accounts=[];$sent=[];
telegramBotMenu('777','',null,['username'=>'fixture_friend','first_name'=>'Fixture']);
$url=$sent['reply_markup']['inline_keyboard'][0][0]['url'];
ok(str_starts_with($url,'https://streops.ru/telegram/connect?key=')&&!str_contains($url,'777'),'bot sends opaque website link, not Telegram ID');
parse_str(parse_url($url,PHP_URL_QUERY),$query);
$hash=hash('sha256',$query['key']);
ok(telegramReversePending($hash)['telegram_id']==='777'&&$accounts===[],'GET lookup alone does not bind');
$_SESSION=['telegram_reverse'=>$hash];ok(telegramReverseSession()===$hash,'resume token kept as opaque hash');
$old=$hash;$new=telegramReverseLink('777',['username'=>'fixture_friend']);parse_str(parse_url($new,PHP_URL_QUERY),$query);$hash=hash('sha256',$query['key']);
ok(telegramReversePending($old)===null,'new bot link invalidates old link');
ok(telegramReverseBind(1,$hash)==='777'&&telegramAccountMatches($ch,'777'),'website POST links originating Telegram identity');
ok(telegramReversePending($hash)===null&&denied(fn()=>telegramReverseBind(2,$hash)),'website confirmation token cannot be replayed');
$other=telegramReverseLink('888');parse_str(parse_url($other,PHP_URL_QUERY),$query);$otherHash=hash('sha256',$query['key']);
ok(denied(fn()=>telegramReverseBind(1,$otherHash))&&telegramAccountMatches($ch,'777'),'existing personal link cannot be replaced silently');
$reverse['888']['valid']=false;ok(telegramReversePending($otherHash)===null,'expired reverse link denied');

// The webhook reply replaces the outbound sendMessage round trip.
function privateUpdate(string $user,string $text):array{return ['message'=>['chat'=>['id'=>$user,'type'=>'private'],'from'=>['id'=>$user],'text'=>$text]];}
$before=$sends;$reply=telegramBotResponse(privateUpdate('777','/start'));
ok($reply['method']==='sendMessage'&&$reply['chat_id']==='777'&&$sends===$before,'linked menu uses direct webhook reply without API');
ok(!isset($GLOBALS['telegramWebhookReply']),'webhook reply context cleaned');
$reply=telegramBotResponse(privateUpdate('999','/start'));
ok($reply['method']==='sendMessage'&&str_contains($reply['reply_markup']['inline_keyboard'][0][0]['url'],'/telegram/connect?key=')&&$sends===$before,'unlinked menu fast path preserves secure link');
$reply=telegramBotResponse(privateUpdate('777','/settings'));
ok($reply['method']==='sendMessage'&&$sends===$before,'settings fast path');
$reply=telegramBotResponse(privateUpdate('777','/preview'));
ok($reply['method']==='sendMessage'&&$sends===$before,'text preview fast path');
$throttled=['telegram-user:777'];$reply=telegramBotResponse(privateUpdate('777','/status'));
ok($reply['method']==='sendMessage'&&str_contains($reply['text'],'Слишком много'),'rate limit gives feedback');
$throttled[]='telegram-user-feedback:777';ok(telegramBotResponse(privateUpdate('777','/status'))===['ok'=>true],'rate feedback itself bounded');
$throttled=[];$before=$sends;telegramBotReply('777','Website notification');
ok($sends===$before+1,'website notifications still use outbound API');
ok(telegramBotResponse(['message'=>['chat'=>['type'=>'group']]])===['ok'=>true],'non-private update ignored');

$claimed=[];ok(telegramClaimUpdate(['update_id'=>42])&&!telegramClaimUpdate(['update_id'=>42]),'webhook and polling share dedup');
ok(!telegramClaimUpdate(['update_id'=>-1])&&!telegramClaimUpdate(['update_id'=>'42']),'invalid update cannot be claimed');
$before=$sends;$u=privateUpdate('777','/start');$u['update_id']=43;
if(telegramClaimUpdate($u))telegramBotUpdate($u);
if(telegramClaimUpdate($u))telegramBotUpdate($u);
ok($sends===$before+1,'poll command replies once via outbound API');
