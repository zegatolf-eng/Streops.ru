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
            if (!empty($options['target'])) queueProviderJob($ch,$provider,$eventId,['target'=>$options['target']]);
        }
    }
    if ($type==='channel.chat.message') {
        $message=trim($event['message']['text']??'');
        if (preg_match('/^!song\s+(.{1,700})$/iuD',$message,$match) && !empty(pref($ch,'song')['chat'])) {
            $id=$event['chatter_user_id']??'';
            if (preg_match('/^\d{1,30}$/D',$id)) queueProviderJob($ch,'song',$eventId,['input'=>trim($match[1]),'source'=>'chat'],$id);
        }
    }
    if ($type==='channel.channel_points_custom_reward_redemption.add') {
        $reward=pref($ch,'song')['reward']??'';
        $id=$event['user_id']??'';
        if ($reward!=='' && ($event['reward']['id']??'')===$reward && preg_match('/^\d{1,30}$/D',$id)) {
            queueProviderJob($ch,'song',$eventId,['input'=>trim($event['user_input']??''),'source'=>'points','reward'=>$reward],$id);
        }
    }
}
function providerCredential(string $provider): string {
    return cfg(match($provider) {
        'telegram'=>'TELEGRAM_BOT_TOKEN', 'discord'=>'DISCORD_BOT_TOKEN', 'faceit'=>'FACEIT_API_KEY', default=>'YOUTUBE_API_KEY',
    });
}
function announceTarget(string $provider,string $id): array {
    if ($provider==='telegram' && preg_match('/^-?\d{1,20}$/D',$id)) return ['https://api.telegram.org/bot'.providerCredential('telegram'),$id];
    if ($provider==='discord' && preg_match('/^\d{17,22}$/D',$id)) return ['https://discord.com/api/v10/channels/'.$id,$id];
    throw new UserError('Укажите числовой идентификатор канала или чата.');
}
function validateIntegration(string $provider,string $id): void {
    if (providerCredential($provider)==='') throw new UserError('Сначала укажите ключ сервиса в конфигурации.');
    [$url,$target]=announceTarget($provider,$id);
    if ($provider==='telegram') {
        [$status,$body]=twitchHttp($url.'/getChat?'.http_build_query(['chat_id'=>$target]),'GET');
        if ($status!==200 || empty($body['ok'])) throw new UserError('Бот Telegram не видит этот чат.');
        return;
    }
    [$status]=twitchHttp($url,'GET',['Authorization: Bot '.providerCredential('discord')]);
    if ($status!==200) throw new UserError('Бот Discord не видит этот канал.');
}
function deliverAnnouncement(array $ch,string $provider,array $payload): bool {
    $active=pref($ch,$provider)['target']??'';
    if (!$ch['twitch_login'] || $active!==($payload['target']??null) || providerCredential($provider)==='' || plan($ch)==='start') return false;
    [$url,$target]=announceTarget($provider,$active);
    $message='Эфир начался! https://www.twitch.tv/'.$ch['twitch_login'];
    if ($provider==='telegram') {
        [$status,$response]=twitchHttp($url.'/sendMessage','POST',['Content-Type: application/json'],j(['chat_id'=>$target,'text'=>$message]));
        if ($status>=500 || $status===429) throw new RuntimeException('Telegram retry');
        if ($status!==200 || empty($response['ok'])) throw new UserError('Telegram отклонил публикацию.');
        return true;
    }
    [$status]=twitchHttp($url.'/messages','POST',[
        'Authorization: Bot '.providerCredential('discord'),'Content-Type: application/json','User-Agent: DiscordBot ('.appUrl().', 1.0)',
    ],j(['content'=>$message,'allowed_mentions'=>['parse'=>[]],'nonce'=>$payload['nonce']??null,'enforce_nonce'=>true]));
    if ($status>=500 || $status===429) throw new RuntimeException('Discord retry');
    if ($status!==200 && $status!==201) throw new UserError('Discord отклонил публикацию.');
    return true;
}
function songOptions(array $ch): array {
    return pref($ch,'song')+['chat'=>false,'reward'=>'','minutes'=>7,'views'=>1000,'cooldown'=>60,'limit'=>1,'duplicates'=>true,'review'=>true,'autocheck'=>false];
}
function validateSong(array $ch,array $job,array $payload): ?array {
    if ($ch['twitch_id']===null || plan($ch)==='start') return null;
    $opts=songOptions($ch);
    if (($payload['source']==='chat' && !$opts['chat']) || ($payload['source']==='points' && $opts['reward']!==$payload['reward'])) return null;
    $input=trim($payload['input']??'');
    if (str_starts_with($input,'library:') && empty(pref($ch,'library-mode')['enabled'])) throw new UserError('Фонотека не выбрана для заказов.');
    if (sourceMode($ch)==='youtube' && $opts['review'] &&
        preg_match('~^https://music\.yandex\.(?:ru|com)/~i',$input)) {
        [$url]=trackUrl($input);
        return [$url,null,'Трек Яндекс Музыки'];
    }
    if (sourceMode($ch)==='library' && preg_match('~^(?:https?://|(?:m\.|www\.)?soundcloud\.com/)~i',$input)) throw new UserError('Закажите трек из фонотеки.');
    [$url,$id,$title]=libraryOrder($ch,$input);
    if (str_starts_with($url,'library:') || str_starts_with($url,'https://soundcloud.com/')) return [$url,$id,$title];
    return $opts['autocheck']?checkedYoutubeTrack($url,$id,$opts):[$url,$id,$title];
}
function checkedYoutubeTrack(string $url,string $id,array $opts): array {
    $key=providerCredential('youtube');
    if ($key==='') {
        try {
            [$status,$meta]=twitchHttp('https://www.youtube.com/oembed?'.http_build_query(['url'=>$url,'format'=>'json']),'GET');
        }
        catch (UserError) { throw new UserError('Не удалось связаться с YouTube для автопроверки. Повторите позже.'); }
        if ($status!==200 || empty($meta['title'])) throw new UserError('YouTube не подтвердил доступность трека. Проверьте ссылку или повторите позже.');
        return [$url,$id,mb_substr($meta['title'],0,160)];
    }
    [$status,$body]=twitchHttp('https://www.googleapis.com/youtube/v3/videos?'.http_build_query([
        'part'=>'snippet,contentDetails,statistics,status','id'=>$id,'key'=>$key,
    ]),'GET');
    if ($status===429 || $status>=500) throw new UserError('YouTube временно недоступен. Повторите позже.');
    $item=$body['items'][0]??[];
    if ($status!==200 || empty($item['status']['embeddable']) || !isset($item['contentDetails']['duration'],$item['statistics']['viewCount'])) throw new UserError('YouTube не подтвердил доступность видео для встраивания.');
    $length=new DateInterval($item['contentDetails']['duration']);
    $seconds=$length->d*86400+$length->h*3600+$length->i*60+$length->s;
    if (!$seconds || $seconds>$opts['minutes']*60 || (int)$item['statistics']['viewCount']<$opts['views']) throw new UserError('Видео не соответствует ограничениям канала.');
    return [$url,$id,mb_substr($item['snippet']['title']??$id,0,160)];
}
function finishSong(array $ch,array $job,array $track): void {
    [$url,$video,$title]=$track;
    $opts=songOptions($ch);
    atomic(function() use($ch,$job,$url,$video,$title,$opts) {
        $cid=$ch['id'];
        row('SELECT id FROM channels WHERE id=? FOR UPDATE',[$cid]);
        $active=(int)row("SELECT COUNT(*) c FROM tracks WHERE channel_id=? AND requester_id=? AND status IN ('queued','playing')",[$cid,$job['actor_id']])['c'];
        $last=row('SELECT created FROM tracks WHERE channel_id=? AND requester_id=? ORDER BY id DESC LIMIT 1',[$cid,$job['actor_id']]);
        if ($active>=$opts['limit'] || ($last && strtotime($last['created'])>time()-$opts['cooldown'])) throw new UserError('Превышен лимит или пауза между заказами.');
        if ($opts['duplicates'] && row("SELECT id FROM tracks WHERE channel_id=? AND url=? AND status IN ('queued','playing')",[$cid,$url])) throw new UserError('Трек уже в очереди.');
        if ((int)row("SELECT COUNT(*) c FROM tracks WHERE channel_id=? AND status='queued'",[$cid])['c']>=100) throw new UserError('Очередь заполнена.');
        $position=(int)row('SELECT COALESCE(MAX(position),0)+1 AS next FROM tracks WHERE channel_id=?',[$cid])['next'];
        sql('INSERT INTO tracks(channel_id,title,url,video_id,position,requester_id) VALUES (?,?,?,?,?,?)',[$cid,$title,$url,$video,$position,$job['actor_id']]);
        if (($opts['autocheck'] || str_starts_with($url,'library:')) &&
            !row("SELECT id FROM tracks WHERE channel_id=? AND status='playing'",[$cid])) {
            sql("UPDATE tracks SET status='playing' WHERE channel_id=? AND status='queued' AND video_id IS NOT NULL ORDER BY position,id LIMIT 1",[$cid]);
        }
        sql("UPDATE provider_jobs SET status='done' WHERE id=?",[$job['id']]);
    });
}
function workProviderJobs(float $deadline): void {
    $jobs=sql("SELECT * FROM provider_jobs WHERE status='pending' AND run_after<=UTC_TIMESTAMP() ORDER BY id LIMIT 12")->fetchAll();
    foreach ($jobs as $job) {
        if (microtime(true)>$deadline-8) break;
        $channel=row('SELECT * FROM channels WHERE id=?',[$job['channel_id']]);
        if (!$channel) continue;
        try {
            $payload=data($job['data']);
            if ($job['kind']==='rule') {
                applyRuleJob($channel,$job,$payload);
                sql("UPDATE provider_jobs SET status='done' WHERE id=?",[$job['id']]);
            } elseif ($job['kind']==='song') {
                if ($track=validateSong($channel,$job,$payload)) finishSong($channel,$job,$track);
                else sql("UPDATE provider_jobs SET status='ignored' WHERE id=?",[$job['id']]);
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
            sql('UPDATE provider_jobs SET status=?,attempts=?,run_after=? WHERE id=?',[
                $attempts>=4?'failed':'pending',$attempts,future(60*(2**$attempts)),$job['id'],
            ]);
            if ($attempts>=4) notice((int)$channel['owner_id'],'Интеграция не ответила','Операция не завершилась после повторов.');
        }
    }
}
