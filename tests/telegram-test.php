<?php
declare(strict_types=1);
// No external requests or real credentials: exercise provider responses and job state.
class UserError extends RuntimeException {}
function cfg($key):string{return $GLOBALS['token'];}
function now():string{return gmdate('Y-m-d H:i:s');}
function pref($ch,$key):array{return $GLOBALS['prefs'][$key]??[];}
function row($q,$p):?array{return (string)$p[0]==='1'?$GLOBALS['ch']:null;}
function setPref($ch,$key,$v):void{$GLOBALS['prefs'][$key]=$v;}
function atomic($f):mixed{return $f();}
function plan($ch):string{return $GLOBALS['plan'];}
function appToken():string{return 'test';}
function j($v):string{return json_encode($v,JSON_THROW_ON_ERROR);}
function helix(...$args):array{return [200,['data'=>$GLOBALS['streams']]];}
function twitchHttp($url,$method,$headers=[],$payload=null):array{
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
    if(str_starts_with($q,'INSERT IGNORE')){$GLOBALS['queued'][$p[2]]=$p;return new class{function rowCount(){return 1;}};}
    if(!str_contains($q,"status='dispatching'"))throw new LogicException('Unexpected SQL');
    $ok=$GLOBALS['status']==='pending';
    if($ok)$GLOBALS['status']='dispatching';
    return new class($ok){function __construct(private bool $ok){} function rowCount(){return (int)$this->ok;}};
}
function ok($result,$case):void{if(!$result)throw new RuntimeException($case);echo "PASS $case\n";}
function denied($fn):bool{try{$fn();return false;}catch(UserError){return true;}}
require __DIR__.'/../app/jobs.php';
$token='11111:fixture-not-a-token';$ch=['id'=>1,'twitch_id'=>'123','twitch_login'=>'example'];$plan='pro';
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

$code=str_repeat('a',32);
$prefs['telegram-bot-link']=['expires'=>time()+60,'bot'=>telegramBotId(),'twitch'=>$ch['twitch_id'],'hash'=>hash('sha256',$code)];
$rejectEmoji=false;$sent=[];
ok(!telegramBotStart('123','s_1_'.str_repeat('b',32)),'incorrect deep link rejected');
ok(telegramBotStart('123','s_1_'.$code),'valid deep link asks Telegram to select channel');
ok($prefs['telegram-bot-link']===[]&&$prefs['telegram-bot-pending']['user']==='123'&&isset($sent['reply_markup']['keyboard'][0][0]['request_chat']),'one time link scoped to Telegram user');
ok(!telegramBotStart('456','s_1_'.$code),'consumed deep link rejected');
