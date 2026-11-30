<?php
declare(strict_types=1);
function flagChat(array $ch,array $event,string $provider): void {
    $message=$event['message']['text']??'';
    $user=strtolower($event['chatter_user_login']??'');
    $actor=$event['chatter_user_name']??$user;
    $actorId=$event['chatter_user_id']??'';
    if ($message==='' || $actorId==='' || $actorId===($ch['twitch_id']??null)) return;
    $prefs=sql("SELECT name,value FROM preferences WHERE channel_id=? AND name LIKE 'rule.%'",[$ch['id']])->fetchAll(PDO::FETCH_KEY_PAIR);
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
        if ($flag) sql('INSERT IGNORE INTO events(channel_id,kind,provider_id,actor_id,actor,data) VALUES (?,?,?,?,?,?)',[
            $ch['id'],'local.rule',$provider.':'.$key,$actorId,$actor,j(['rule'=>$key,'text'=>$message]),
        ]);
    }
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
