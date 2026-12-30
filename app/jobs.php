<?php
declare(strict_types=1);

function queueProviderJob(array $ch,string $kind,string $key,array $payload,?string $actor=null): void {
    sql('INSERT IGNORE INTO provider_jobs(channel_id,kind,dedup,actor_id,data) VALUES (?,?,?,?,?)',
        [$ch['id'],$kind,$key,$actor,j($payload)]);
}
function eventJobs(array $ch,string $type,string $eventId,array $event): void {
    if ($type==='stream.online') {
        foreach (['telegram','discord'] as $provider) {
            $options=pref($ch,$provider);
            if ($provider==='telegram') {
                $stream=(string)($event['id']??'');
                if (empty(pref($ch,'telegram-pause')['paused']) && telegramLinked($ch,$options) && preg_match('/^\d{1,32}$/D',$stream))
                    queueProviderJob($ch,'telegram','stream:'.$stream,['target'=>$options['target'],'stream'=>$stream,'binding'=>$options['binding']]);
            } elseif (!empty($options['target'])) queueProviderJob($ch,$provider,$eventId,['target'=>$options['target']]);
        }
    }
    if ($type==='channel.chat.message') {
        $message=trim($event['message']['text']??'');
        if (preg_match('/^!song\s+(.{1,700})$/iuD',$message,$match) && !empty(pref($ch,'song')['chat'])) {
            $id=$event['chatter_user_id']??'';
            if (preg_match('/^\d{1,30}$/D',$id)) queueProviderJob($ch,'song',$eventId,['input'=>trim($match[1]),'source'=>'chat','actor'=>is_string($event['chatter_user_name']??null)?$event['chatter_user_name']:''],$id);
        }
    }
    if ($type==='channel.channel_points_custom_reward_redemption.add') {
        $reward=pref($ch,'song')['reward']??'';
        $id=$event['user_id']??'';
        if ($reward!=='' && ($event['reward']['id']??'')===$reward && preg_match('/^\d{1,30}$/D',$id)) {
            queueProviderJob($ch,'song',$eventId,['input'=>trim($event['user_input']??''),'source'=>'points','reward'=>$reward,'actor'=>is_string($event['user_name']??null)?$event['user_name']:''],$id);
        }
    }
}
function providerCredential(string $provider): string {
    return cfg(match($provider) {
        'telegram'=>'TELEGRAM_BOT_TOKEN', 'discord'=>'DISCORD_BOT_TOKEN', 'faceit'=>'FACEIT_API_KEY', default=>throw new UserError('Неизвестный сервис.'),
    });
}
function announceTarget(string $provider,string $id): array {
    if ($provider==='telegram' && preg_match('/^-?\d{1,20}$/D',$id)) return ['https://api.telegram.org/bot'.providerCredential('telegram'),$id];
    if ($provider==='discord' && preg_match('/^\d{17,22}$/D',$id)) return ['https://discord.com/api/v10/channels/'.$id,$id];
    throw new UserError('Укажите числовой идентификатор канала или чата.');
}
// A numeric channel ID is not proof of permission to publish there.
function telegramBotId(): string {
    $token=providerCredential('telegram');
    return preg_match('/^(\d{1,20}):[A-Za-z0-9_-]+$/D',$token,$m)?$m[1]:'';
}
function telegramLinked(array $ch,array $options): bool {
    $bot=telegramBotId();
    return $bot!=='' && !empty($ch['twitch_id']) && ($options['bot']??'')===$bot
        && ($options['twitch']??'')===(string)$ch['twitch_id']
        && preg_match('/^-100\d{1,16}$/D',(string)($options['target']??''))
        && preg_match('/^[a-f0-9]{32}$/D',(string)($options['binding']??''));
}
function telegramVerify(array $ch,string $target,array $challenge): array {
    $bot=telegramBotId();
    if ($bot==='' || !preg_match('/^-100\d{1,16}$/D',$target) || empty($ch['twitch_id'])) throw new UserError('Подключите Twitch и укажите ID Telegram-канала.');
    if (($challenge['expires']??0)<time() || !preg_match('/^streops-[a-f0-9]{32}$/D',(string)($challenge['code']??''))) throw new UserError('Создайте новый код привязки.');
    [$url]=announceTarget('telegram',$target);
    try {
        [$status,$body]=twitchHttp($url.'/getChat?'.http_build_query(['chat_id'=>$target]),'GET');
        $info=$body['result']??[];
        if ($status!==200 || empty($body['ok']) || ($info['type']??'')!=='channel' || (string)($info['id']??'')!==$target)
            throw new UserError('Бот не видит канал Telegram.');
        $lines=preg_split('/\R/u',(string)($info['description']??''));
        if (!in_array($challenge['code'],array_map('trim',$lines?:[]),true))
            throw new UserError('Вставьте код отдельной строкой в описание канала Telegram.');
        [$status,$member]=twitchHttp($url.'/getChatMember?'.http_build_query(['chat_id'=>$target,'user_id'=>$bot]),'GET');
    } catch (UserError $e) {
        if ($e->getMessage()==='Twitch временно недоступен.') throw new UserError('Telegram временно недоступен.');
        throw $e;
    }
    if ($status!==200 || empty($member['ok']) || ($member['result']['status']??'')!=='administrator' || ($member['result']['can_post_messages']??false)!==true)
        throw new UserError('Назначьте бота администратором канала с правом публикации.');
    return ['target'=>$target,'bot'=>$bot,'twitch'=>(string)$ch['twitch_id'],'binding'=>bin2hex(random_bytes(16)),'linked'=>now()];
}
// The site never fetches a viewer-provided URL. Telegram fetches the photo;
// restrict to HTTPS hostnames, no credentials, local names or literal IPs.
function telegramHttps(string $url): bool {
    if (strlen($url)>1500 || !filter_var($url,FILTER_VALIDATE_URL)) return false;
    $p=parse_url($url);$host=strtolower((string)($p['host']??''));
    return ($p['scheme']??'')==='https' && !isset($p['user'],$p['pass']) && !isset($p['user']) && !isset($p['pass'])
        && (!isset($p['port']) || $p['port']===443) && !filter_var(trim($host,'[]'),FILTER_VALIDATE_IP)
        && preg_match('/^(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,63}$/D',$host)
        && !preg_match('/\.(?:local|localhost|internal|test|invalid|example|onion)$/D',$host);
}
function telegramUnits(string $text): int {return intdiv(strlen(mb_convert_encoding($text,'UTF-16LE','UTF-8')),2);}
function telegramTrim(string $text,int $limit): string {
    if (telegramUnits($text)<=$limit) return $text;
    $low=0;$high=mb_strlen($text);
    while ($low<$high) {$mid=intdiv($low+$high+1,2);if(telegramUnits(mb_substr($text,0,$mid))<=$limit-1)$low=$mid;else $high=$mid-1;}
    return mb_substr($text,0,$low).'…';
}
function telegramRender(string $template,array $vars,int $limit,bool $premium): array {
    $text='';$entities=[];
    $parts=preg_split('/(\[\[emoji:\d{1,20}\]\])/u',$template,-1,PREG_SPLIT_DELIM_CAPTURE);
    foreach ($parts?:[$template] as $part) {
        if(preg_match('/^\[\[emoji:(\d{1,20})\]\]$/D',$part,$m)) {
            if ($premium) $entities[]=['type'=>'custom_emoji','offset'=>telegramUnits($text),'length'=>1,'custom_emoji_id'=>$m[1]];
            $text.='✨';
        } else $text.=strtr($part,$vars);
    }
    $text=telegramTrim($text,$limit);$n=telegramUnits($text);
    $entities=array_values(array_filter($entities,static fn($e)=>$e['offset']+$e['length']<$n || ($e['offset']+$e['length']===$n && !str_ends_with($text,'…'))));
    return [$text,$entities];
}
function telegramDefaults(): array {
    return ['message'=>"🔴 МЫ В ЭФИРЕ!\n\n🎮 {title}\n📂 {category}\n\nЗалетай на стрим {channel}! Будем рады видеть тебя 👋",'button'=>'Зайти на стрим','button_on'=>true,'button_url'=>'','button_style'=>'primary','button_icon'=>'','photo_mode'=>'none','photo_url'=>''];
}
function telegramPayload(array $ch,array $stream,array $draft,string $target,bool $premium=true): array {
    $draft+=telegramDefaults();
    $url='https://www.twitch.tv/'.$ch['twitch_login'];
    $vars=['{channel}'=>$ch['twitch_login'],'{title}'=>(string)($stream['title']??''),'{category}'=>(string)($stream['game_name']??''),'{stream_url}'=>$url];
    $photo='';
    if (($draft['photo_mode']??'none')==='stream') {
        $candidate=strtr((string)($stream['thumbnail_url']??''),['{width}'=>'1280','{height}'=>'720']);
        if (telegramHttps($candidate)) $photo=$candidate;
    } elseif (($draft['photo_mode']??'none')==='url' && telegramHttps((string)($draft['photo_url']??''))) $photo=$draft['photo_url'];
    $template=trim((string)($draft['message']??"🔴 {channel} в эфире!\n{title}\n{category}"));
    [$text,$entities]=telegramRender($template,$vars,$photo!==''?1024:3500,$premium);
    if ($text==='') $text=$ch['twitch_login'].' в эфире!';
    $request=['chat_id'=>$target];
    if ($photo!=='') {$request['photo']=$photo;$request['caption']=$text;if($entities)$request['caption_entities']=$entities;}
    else {$request['text']=$text;$request['link_preview_options']=['is_disabled'=>true];if($entities)$request['entities']=$entities;}
    if ($draft['button_on']??true) {
        $button=trim((string)($draft['button']??'Смотреть эфир'))?:'Смотреть эфир';
        $custom=(string)($draft['button_url']??'');
        $item=['text'=>mb_substr($button,0,48),'url'=>telegramHttps($custom)?$custom:$url];
        $style=$draft['button_style']??'';
        if (in_array($style,['primary','success','danger'],true)) $item['style']=$style;
        if ($premium && preg_match('/^\d{1,20}$/D',(string)($draft['button_icon']??''))) $item['icon_custom_emoji_id']=$draft['button_icon'];
        $request['reply_markup']=['inline_keyboard'=>[[$item]]];
    }
    return $request;
}
function telegramEmojiRejected(int $status,array $response): bool {
    return $status===400 && ($response['ok']??null)===false && preg_match('/custom.emoji|emoji.*(invalid|not allowed|premium)|icon_custom_emoji/i',(string)($response['description']??''));
}
function validateIntegration(string $provider,string $id): void {
    if ($provider==='telegram') throw new UserError('Используйте код привязки Telegram.');
    if (providerCredential($provider)==='') throw new UserError('Сначала укажите ключ сервиса в конфигурации.');
    [$url,$target]=announceTarget($provider,$id);
    [$status]=twitchHttp($url,'GET',['Authorization: Bot '.providerCredential($provider)]);
    if ($status!==200) throw new UserError('Бот Discord не видит этот канал.');
}
// Telegram has no client idempotency key for sendMessage. Never retry an
// uncertain dispatch; even a lost HTTP response may mean it was published.
function deliverTelegram(array $ch,array $job,array $payload): bool {
    $active=pref($ch,'telegram');
    if (!empty(pref($ch,'telegram-pause')['paused']) || !telegramLinked($ch,$active) || plan($ch)==='start' || ($payload['binding']??null)!==$active['binding'] ||
        ($payload['target']??null)!==$active['target'] || !preg_match('/^[a-zA-Z0-9_]{1,40}$/D',(string)$ch['twitch_login']) ||
        !preg_match('/^\d{1,32}$/D',(string)($payload['stream']??'')) || strtotime($job['created'])<time()-600) return false;
    [$status,$body]=helix('streams',appToken(),'GET',['user_id'=>$ch['twitch_id']]);
    if ($status!==200) throw new RuntimeException('Stream verification unavailable');
    $stream=$body['data'][0]??[];
    if ((string)($stream['id']??'')!==$payload['stream']) return false;
    $draft=pref($ch,'telegram-draft');
    $request=telegramPayload($ch,$stream,$draft,$active['target']);
    if (!empty(pref($ch,'telegram-pause')['paused']) || pref($ch,'telegram')!==$active || plan($ch)==='start' || !telegramLinked($ch,$active)) return false;
    [$url]=announceTarget('telegram',$active['target']);
    if (!sql("UPDATE provider_jobs SET status='dispatching' WHERE id=? AND status='pending'",[$job['id']])->rowCount()) return false;
    try {
        $method=isset($request['photo'])?'sendPhoto':'sendMessage';
        [$status,$response]=twitchHttp($url.'/'.$method,'POST',['Content-Type: application/json'],j($request));
        // Retry only on an explicit rejection of custom emoji, never on a lost response.
        if (telegramEmojiRejected($status,$response) && empty(pref($ch,'telegram-pause')['paused']) && pref($ch,'telegram')===$active && plan($ch)!=='start') {
            $fallback=telegramPayload($ch,$stream,$draft,$active['target'],false);
            if ($fallback!==$request) [$status,$response]=twitchHttp($url.'/'.$method,'POST',['Content-Type: application/json'],j($fallback));
        }
    } catch (Throwable) { throw new RuntimeException('Telegram delivery unknown'); }
    if ($status!==200 || empty($response['ok'])) {
        if ($status>=500 || $status===0) throw new RuntimeException('Telegram delivery unknown');
        throw new UserError('Telegram отклонил публикацию. Проверьте права бота.');
    }
    return true;
}
function deliverAnnouncement(array $ch,string $provider,array $payload): bool {
    if ($provider!=='discord') return false;
    $active=pref($ch,$provider)['target']??'';
    if (!$ch['twitch_login'] || $active!==($payload['target']??null) || providerCredential($provider)==='' || plan($ch)==='start') return false;
    [$url,$target]=announceTarget($provider,$active);
    $message='Эфир начался! https://www.twitch.tv/'.$ch['twitch_login'];
    [$status]=twitchHttp($url.'/messages','POST',[
        'Authorization: Bot '.providerCredential('discord'),'Content-Type: application/json','User-Agent: DiscordBot ('.appUrl().', 1.0)',
    ],j(['content'=>$message,'allowed_mentions'=>['parse'=>[]],'nonce'=>$payload['nonce']??null,'enforce_nonce'=>true]));
    if ($status>=500 || $status===429) throw new RuntimeException('Discord retry');
    if ($status!==200 && $status!==201) throw new UserError('Discord отклонил публикацию.');
    return true;
}
function songOptions(array $ch): array {
    return pref($ch,'song')+['chat'=>false,'reward'=>'','minutes'=>7,'views'=>1000,'cooldown'=>60,'limit'=>1,'duplicates'=>true,'review'=>true,'autocheck'=>true];
}
function checkViewerQuota(int|string $cid,array $job,array $opts): void {
    $active=(int)row("SELECT COUNT(*) c FROM tracks WHERE channel_id=? AND requester_id=? AND status IN ('queued','playing')",[$cid,$job['actor_id']])['c'];
    $last=row('SELECT created FROM tracks WHERE channel_id=? AND requester_id=? ORDER BY id DESC LIMIT 1',[$cid,$job['actor_id']]);
    if ($active>=$opts['limit'] || ($last && strtotime($last['created'])>time()-$opts['cooldown'])) throw new UserError('Превышен лимит или пауза между заказами.');
}
function validateSong(array $ch,array $job,array $payload): ?array {
    if ($ch['twitch_id']===null || plan($ch)==='start') return null;
    $opts=songOptions($ch);
    if (($payload['source']==='chat' && !$opts['chat']) || ($payload['source']==='points' && $opts['reward']!==$payload['reward'])) return null;
    checkViewerQuota($ch['id'],$job,$opts);
    limit('song-search:'.$ch['id'].':'.$job['actor_id'],5,60);
    $input=trim($payload['input']??'');
    [$url,$video,$title]=ytOrder($input,(int)$opts['minutes']);
    if ($opts['review'] && preg_match('~^https://music\.yandex\.(ru|com)/~i',$input)) $video=null;
    return [$url,$video,$title];
}
function finishSong(array $ch,array $job,array $track): void {
    [$url,$video,$title]=$track;
    $opts=songOptions($ch);
    atomic(function() use($ch,$job,$url,$video,$title,$opts) {
        $cid=$ch['id'];
        row('SELECT id FROM channels WHERE id=? FOR UPDATE',[$cid]);
        checkViewerQuota($cid,$job,$opts);
        reviewVideoOrders($ch);
        if (!$opts['autocheck'] && !str_starts_with($url,'library:')) $video=null;
        if ($opts['duplicates'] && row("SELECT id FROM tracks WHERE channel_id=? AND url=? AND status IN ('queued','playing')",[$cid,$url])) throw new UserError('Трек уже в очереди.');
        if ((int)row("SELECT COUNT(*) c FROM tracks WHERE channel_id=? AND status='queued'",[$cid])['c']>=100) throw new UserError('Очередь заполнена.');
        $position=(int)row('SELECT COALESCE(MAX(position),0)+1 AS next FROM tracks WHERE channel_id=?',[$cid])['next'];
        sql('INSERT INTO tracks(channel_id,title,url,video_id,position,requester_id) VALUES (?,?,?,?,?,?)',[$cid,$title,$url,$video,$position,$job['actor_id']]);
        if ($video && ($opts['autocheck'] || str_starts_with($url,'library:')) &&
            !row("SELECT id FROM tracks WHERE channel_id=? AND status='playing'",[$cid])) {
            sql("UPDATE tracks SET status='playing' WHERE channel_id=? AND status='queued' AND video_id IS NOT NULL ORDER BY position,id LIMIT 1",[$cid]);
        }
        // Record only an accepted order, atomically with the actual queue entry.
        $request=data($job['data']);
        sql('INSERT INTO events(channel_id,kind,provider_id,actor_id,actor,data) VALUES (?,?,?,?,?,?)',[
            $cid,'local.song','job:'.$job['id'],$job['actor_id'],
            is_string($request['actor']??null)?mb_substr($request['actor'],0,80):null,
            j(['title'=>$title,'source'=>$request['source']??'unknown']),
        ]);
        sql("UPDATE provider_jobs SET status='done' WHERE id=?",[$job['id']]);
    });
}
function telegramPoll(float $deadline): void {
    if(!telegramBotId()||!twitchReady()||microtime(true)>$deadline-7)return;
    $cursorFile=ROOT.'/var/telegram-cursor';$cursor=is_file($cursorFile)?(int)file_get_contents($cursorFile):0;
    $channels=sql("SELECT c.* FROM channels c JOIN preferences p ON p.channel_id=c.id AND p.name='telegram' WHERE c.twitch_id IS NOT NULL AND c.id>? AND JSON_UNQUOTE(JSON_EXTRACT(p.value,'$.bot'))=? ORDER BY c.id LIMIT 8",[$cursor,telegramBotId()])->fetchAll();
    if(!$channels){file_put_contents($cursorFile,'0',LOCK_EX);return;}
    foreach($channels as $ch){
        if(microtime(true)>$deadline-7)break;
        try{
            $active=pref($ch,'telegram');
            if(telegramLinked($ch,$active)&&empty(pref($ch,'telegram-pause')['paused'])&&plan($ch)!=='start'){
                [$status,$body]=helix('streams',appToken(),'GET',['user_id'=>$ch['twitch_id']]);
                if($status===200){
                    $stream=$body['data'][0]??[];$id=(string)($stream['id']??'');
                    if(preg_match('/^\d{1,32}$/D',$id))queueProviderJob($ch,'telegram','stream:'.$id,['target'=>$active['target'],'stream'=>$id,'binding'=>$active['binding']]);
                }
            }
        }catch(Throwable){error_log('STREOPS: Telegram stream check unavailable');}
        file_put_contents($cursorFile,(string)$ch['id'],LOCK_EX);
    }
}
function workProviderJobs(float $deadline,bool $telegramOnly=false): void {
    $jobs=sql("SELECT * FROM provider_jobs WHERE status='pending' AND run_after<=UTC_TIMESTAMP()".($telegramOnly?" AND kind='telegram'":'')." ORDER BY id LIMIT 12")->fetchAll();
    foreach ($jobs as $job) {
        if (microtime(true)>$deadline-8) break;
        $channel=row('SELECT * FROM channels WHERE id=?',[$job['channel_id']]);
        if (!$channel) continue;
        try {
            $payload=data($job['data']);
            if ($job['kind']==='rule') {
                // A delayed automatic punishment is not a live moderation decision.
                // Keep the job for review, but never sanction a viewer after an outage.
                if (sql("UPDATE provider_jobs SET status='expired' WHERE id=? AND status='pending' AND created<UTC_TIMESTAMP()-INTERVAL 5 MINUTE",[$job['id']])->rowCount()) {
                    error_log('STREOPS: stale moderation job expired');
                    continue;
                }
                applyRuleJob($channel,$job,$payload);
                sql("UPDATE provider_jobs SET status='done' WHERE id=?",[$job['id']]);
            } elseif ($job['kind']==='song') {
                if ($track=validateSong($channel,$job,$payload)) finishSong($channel,$job,$track);
                else sql("UPDATE provider_jobs SET status='ignored' WHERE id=?",[$job['id']]);
            } elseif ($job['kind']==='telegram') {
                $delivered=deliverTelegram($channel,$job,$payload);
                sql('UPDATE provider_jobs SET status=? WHERE id=? AND status IN (\'pending\',\'dispatching\')',[$delivered?'done':'ignored',$job['id']]);
            } else {
                $payload['nonce']='st'.$job['id'];
                $delivered=deliverAnnouncement($channel,$job['kind'],$payload);
                sql('UPDATE provider_jobs SET status=? WHERE id=?',[$delivered?'done':'ignored',$job['id']]);
            }
        } catch (UserError $e) {
            atomic(function() use($job,$channel,$e) {
                notice((int)$channel['owner_id'],$job['kind']==='song'?'Заказ требует внимания':($job['kind']==='rule'?'Действие модерации не выполнено':'Анонс не отправлен'),$e->getMessage());
                sql("UPDATE provider_jobs SET status='failed' WHERE id=?",[$job['id']]);
            });
        } catch (Throwable $e) {
            $attempts=(int)$job['attempts']+1;
            // Once a moderation job enters dispatching, its external outcome may
            // be unknown. A database or transport error must not send it twice.
            if (in_array($job['kind'],['rule','telegram'],true) && sql("UPDATE provider_jobs SET status='failed' WHERE id=? AND status='dispatching'",[$job['id']])->rowCount()) {
                notice((int)$channel['owner_id'],$job['kind']==='telegram'?'Проверьте канал Telegram':'Проверьте журнал Twitch','Результат отправки не подтверждён. Повторная отправка отключена.');
                continue;
            }
            $retried=sql("UPDATE provider_jobs SET status=?,attempts=?,run_after=? WHERE id=? AND status='pending'",[
                $attempts>=4?'failed':'pending',$attempts,future(60*(2**$attempts)),$job['id'],
            ])->rowCount();
            if ($retried && $attempts>=4) notice((int)$channel['owner_id'],'Интеграция не ответила','Операция не завершилась после повторов.');
        }
    }
}
