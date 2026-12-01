<?php
declare(strict_types=1);
function flagChat(array $ch,array $event,string $provider): void {
    $message=$event['message']['text']??'';
    $user=strtolower($event['chatter_user_login']??'');
    $actor=$event['chatter_user_name']??$user;
    $actorId=$event['chatter_user_id']??'';
    if ($message==='' || $actorId==='' || $actorId===($ch['twitch_id']??null)) return;
    $prefs=sql("SELECT name,value FROM preferences WHERE channel_id=? AND name LIKE 'rule.%'",[$ch['id']])->fetchAll(PDO::FETCH_KEY_PAIR);
    $matches=[];
    foreach ($prefs as $name=>$value) {
        $settings=data($value);
        if (empty($settings['enabled'])) continue;
        $exclude=array_map(static fn($v)=>strtolower(trim($v)),explode(',',$settings['exceptions']??''));
        if (in_array($user,$exclude,true)) continue;
        $key=substr($name,5); $limit=max(2,(int)$settings['threshold']);
        $flag=match($key) {
            'links'=>preg_match('~(?:https?://|www\.)\S+~iu',$message)===1,
            'words'=>containsTerm($message,$settings['terms']??''),
            'repeat'=>isRepeat($ch['id'],$actorId,$message),
            'emotes'=>count(array_filter($event['message']['fragments']??[],static fn($f)=>($f['type']??'')==='emote')) >= $limit,
            'caps'=>capsRatio($message)>=$limit,
            default=>false,
        };
        if (!$flag) continue;
        if ($key==='links' && in_array('mods',$settings['links']??[],true) && in_array('moderator',array_column($event['badges']??[],'set_id'),true)) continue;
        $matches[$key]=$settings['action']??'review';
    }
    if ($matches) queueProviderJob($ch,'rule',$provider,['rules'=>$matches,'text'=>$message,'actor'=>$actor,'channel'=>$ch['twitch_id']],$actorId);
}
function applyRuleJob(array $ch,array $job,array $payload): void {
    if (!$ch['twitch_id'] || $ch['twitch_id']!==$payload['channel']) return;
    $actorId=$job['actor_id']; $actor=$payload['actor']; $message=$payload['text']; $provider=$job['dedup'];
    $priority=['review'=>0,'warning'=>1,'timeout'=>2,'ban'=>3];
    $chosen='review'; $reason='';
    foreach ($payload['rules'] as $key=>$action) {
        $rule=pref($ch,'rule.'.$key);
        if (empty($rule['enabled']) || !isset($priority[$action])) continue;
        if ($key==='links' && allLinksAllowed($ch,$message,$rule['links']??[])) continue;
        if ($action!==($rule['action']??'review')) $action='review';
        if ($priority[$action]>$priority[$chosen]) { $chosen=$action; $reason=RULES[$key][0]; }
        sql('INSERT IGNORE INTO events(channel_id,kind,provider_id,actor_id,actor,data) VALUES (?,?,?,?,?,?)',[
            $ch['id'],'local.rule',$provider.':'.$key,$actorId,$actor,j(['rule'=>$key,'text'=>$message]),
        ]);
    }
    if ($chosen==='review') return;
    $query=['broadcaster_id'=>$ch['twitch_id'],'moderator_id'=>$ch['twitch_id']];
    $body=['user_id'=>$actorId,'reason'=>$reason];
    if ($chosen==='timeout') $body['duration']=600;
    // A lost response must never issue the same sanction a second time.
    if (!sql("UPDATE provider_jobs SET status='dispatching' WHERE id=? AND status='pending'",[$job['id']])->rowCount()) return;
    try {
        actHelix($ch,$chosen==='warning'?'moderation/warnings':'moderation/bans','POST',$query,['data'=>$body]);
    } catch (Throwable $error) {
        throw new UserError('Проверьте результат в журнале Twitch. '.$error->getMessage());
    }
    sql('INSERT IGNORE INTO events(channel_id,kind,provider_id,actor_id,actor,data) VALUES (?,?,?,?,?,?)',[
        $ch['id'],'local.'.$chosen,$provider,$actorId,'STREOPS',j(['reason'=>$reason]),
    ]);
}
function allLinksAllowed(array $ch,string $message,array $allowed): bool {
    if (!$allowed) return false;
    preg_match_all('~(?:https?://|www\.)[^\s<>]+~iu',$message,$matches);
    foreach ($matches[0] as $url) {
        $url=rtrim($url,'.,!?)');
        $parts=parse_url(str_starts_with(strtolower($url),'www.')?'https://'.$url:$url);
        $host=strtolower($parts['host']??'');
        $path=trim($parts['path']??'','/');
        if (in_array($host,['twitch.tv','www.twitch.tv'],true)) {
            if (strcasecmp($path,$ch['twitch_login'])===0 && in_array('channel',$allowed,true)) continue;
            if (!preg_match('~^[^/]+/clip/([a-z0-9_-]+)$~iD',$path,$m)) return false;
            $slug=$m[1];
        } elseif ($host==='clips.twitch.tv' && preg_match('~^[a-z0-9_-]+$~iD',$path)) $slug=$path;
        else return false;
        if (!array_intersect($allowed,['own_clips','other_clips'])) return false;
        [$status,$clip]=helix('clips',appToken(),'GET',['id'=>$slug]);
        if ($status!==200) throw new RuntimeException('Clip lookup unavailable');
        $owner=$clip['data'][0]['broadcaster_id']??null;
        if (!$owner || !in_array($owner===$ch['twitch_id']?'own_clips':'other_clips',$allowed,true)) return false;
    }
    return true;
}
function containsTerm(string $message,string $terms): bool {
    foreach (explode(',',$terms) as $term) {
        if (trim($term)!=='' && mb_stripos($message,trim($term))!==false) return true;
    }
    return false;
}
function isRepeat(int|string $cid,string $actor,string $text): bool {
    $row=row("SELECT data FROM events WHERE channel_id=? AND actor_id=? AND kind='channel.chat.message' AND created>=UTC_TIMESTAMP()-INTERVAL 2 MINUTE ORDER BY id DESC LIMIT 1 OFFSET 1",[$cid,$actor]);
    return $row && mb_strtolower(trim(data($row['data'])['message']['text']??''))===mb_strtolower(trim($text));
}
function capsRatio(string $message): float {
    $letters=preg_match_all('/\p{L}/u',$message);
    return $letters>=5?100*preg_match_all('/\p{Lu}/u',$message)/$letters:0;
}
