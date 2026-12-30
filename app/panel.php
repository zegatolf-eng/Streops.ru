<?php
declare(strict_types=1);

require_once __DIR__."/engine/neighbors.php";
require_once __DIR__."/engine/config.php";
require_once __DIR__."/engine/discovery.php";
require_once __DIR__."/engine/taste.php";
require_once __DIR__."/engine/charts.php";
require_once __DIR__."/engine/ranking.php";
require_once __DIR__."/engine/queue.php";
require_once __DIR__."/engine/feedback.php";
require_once __DIR__."/engine/view.php";
require_once __DIR__."/engine/ai.php";
require_once __DIR__."/engine/metadata.php";
require_once __DIR__.'/song_search.php';
require_once __DIR__.'/library.php';
require_once __DIR__.'/radio.php';
require_once __DIR__.'/radio_catalog.php';
require_once __DIR__.'/artists.php';
require_once __DIR__.'/mix_ai.php';
require_once __DIR__.'/accounts22.php';
require_once __DIR__.'/donations22.php';
require_once __DIR__.'/widgets22.php';

const RULES=[
    'links'=>['Ссылки в чате','Ссылки на сторонние сайты и каналы.'],
    'words'=>['Оскорбления','Оскорбления и токсичные сообщения.'],
    'repeat'=>['Спам и повтор сообщений','Одинаковые сообщения, отправленные подряд.'],
    'emotes'=>['Флуд эмоциями','Сообщения с большим количеством эмоций.'],
    'caps'=>['Флуд заглавными буквами','Сообщения, набранные преимущественно капсом.'],
];
const RULE_ACTIONS=['review'=>'На проверку','warning'=>'Предупреждение','timeout'=>'Мут · 10 минут','ban'=>'Бан'];
const LINK_OPTIONS=['own_clips'=>'Клипы моего канала','other_clips'=>'Клипы других каналов Twitch','channel'=>'Ссылки на мой канал','mods'=>'Ссылки от модераторов и владельца'];
const WIDGETS=['chat'=>'Чат трансляции','stream'=>'Статус трансляции','track'=>'Текущий трек'];
function pref(array $ch,string $key): array {
    return data(row('SELECT value FROM preferences WHERE channel_id=? AND name=?',[$ch['id'],$key])['value']??null);
}
function setPref(array $ch,string $key,array $value): void {
    sql('INSERT INTO preferences VALUES (?,?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)',[$ch['id'],$key,j($value)]);
}
function displayTime(string $value,string $zone): string {
    return (new DateTimeImmutable($value,new DateTimeZone('UTC')))->setTimezone(new DateTimeZone($zone))->format('d.m H:i');
}
function trackUrl(string $url): array {
    if (strlen($url)>700) throw new UserError('Ссылка слишком длинная.');
    $parsed=parse_url($url);
    $host=strtolower($parsed['host']??''); $path=$parsed['path']??'';
    if (($parsed['scheme']??'')!=='https' || isset($parsed['user']) || isset($parsed['pass']) || isset($parsed['port'])) throw new UserError('Введите HTTPS-ссылку на трек.');
    if (in_array($host,['music.yandex.ru','music.yandex.com'],true) && preg_match('~^/(?:album/\d+/)?track/\d+/?$~D',$path)) return ['https://'.$host.$path,null];
    throw new UserError('Укажите ссылку на отдельную запись Яндекс Музыки.');
}
// Preserve old titles, URLs, history and queue positions. Only audio can start automatically.
function unavailableOrders(): string {
    return "status IN ('queued','playing') AND (video_id IS NOT NULL OR status='playing') AND url NOT LIKE 'yt:%' AND url NOT LIKE 'library:%'";
}
function reviewVideoOrders(array $ch): void {
    // No outbound calls while holding the channel lock. Unverified orders
    // stay available for explicit review and cannot advance automatically.
    $hold=[];
    foreach (sql("SELECT id,video_id FROM tracks WHERE channel_id=? AND status='queued' AND video_id IS NOT NULL AND url LIKE 'yt:%'",[$ch['id']]) as $item) {
        if (ytVerdict($item['video_id'])!==true) $hold[]=$item['id'];
    }
    if ($hold) {
        $marks=implode(',',array_fill(0,count($hold),'?'));
        sql("UPDATE tracks SET video_id=NULL WHERE channel_id=? AND status='queued' AND id IN ($marks)",[$ch['id'],...$hold]);
    }
    sql("UPDATE tracks SET status='queued',video_id=NULL WHERE channel_id=? AND ".unavailableOrders(),[$ch['id']]);
}
function modifyTrack(array $ch,string $action,int $id): void {
    atomic(function() use($ch,$action,$id) {
        row('SELECT id FROM channels WHERE id=? FOR UPDATE',[$ch['id']]);
        $track=row('SELECT * FROM tracks WHERE channel_id=? AND id=?',[$ch['id'],$id]);
        if (!$track) throw new UserError('Заказ не найден.');
        if (in_array($action,['play','up'],true) && $track['video_id'] && str_starts_with($track['url'],'yt:') && ytVerdict($track['video_id'])!==true)
            throw new UserError('Сначала проверьте студийную версию трека.');
        if ($action==='play' && $track['status']==='queued' && $track['video_id'] && audioTrack($track)) {
            $prior=row("SELECT title,url FROM tracks WHERE channel_id=? AND status='playing'",[$ch['id']]);
            if ($prior) mixRemember($ch,$prior);
            sql("UPDATE tracks SET status='played' WHERE channel_id=? AND status='playing'",[$ch['id']]);
            sql("UPDATE tracks SET status='playing' WHERE channel_id=? AND id=?",[$ch['id'],$id]);
        } elseif ($action==='skip' && in_array($track['status'],['queued','playing'],true)) {
            if ($track['status']==='playing') {
                mixRemember($ch,$track);
                $state=mixOptions($ch);
                $state['waiting']=false;
                $state['activeUntil']=0;
                $state['message']='Воспроизведение остановлено.';
                setPref($ch,'song-auto',$state);
            }
            sql("UPDATE tracks SET status='skipped' WHERE channel_id=? AND id=?",[$ch['id'],$id]);
        } elseif (in_array($action,['up','down'],true) && $track['status']==='queued') {
            $op=$action==='up'?'<':'>'; $direction=$action==='up'?'DESC':'ASC';
            $other=row("SELECT id,position FROM tracks WHERE channel_id=? AND status='queued' AND position $op ? ORDER BY position $direction LIMIT 1",[$ch['id'],$track['position']]);
            if (!$other && $action==='up' && audioTrack($track) && $track['video_id'] && !$track['requester_id'] &&
                !row("SELECT id FROM tracks WHERE channel_id=? AND status='playing'",[$ch['id']])) {
                sql("UPDATE tracks SET status='playing' WHERE id=?",[$id]);
            } elseif ($other) {
                sql('UPDATE tracks SET position=? WHERE id=?',[$other['position'],$id]);
                sql('UPDATE tracks SET position=? WHERE id=?',[$track['position'],$other['id']]);
            }
        } else throw new UserError('Действие недоступно для этого заказа.');
    });
}
function musicOutput(array $ch): array {
    $widget=row("SELECT hash FROM widgets WHERE channel_id=? AND kind='track'",[$ch['id']]);
    $seen=pref($ch,'music-widget-seen');
    $connected=$widget && ($seen['hash']??'')===$widget['hash'] && ($seen['time']??0)>time()-25;
    $choice=pref($ch,'music-output');
    $active=$connected && ($choice['hash']??'')===$widget['hash'] && ($choice['client']??'')===($seen['client']??'');
    $handoff=($choice['until']??0)>time() && ($seen['client']??'')===($choice['previous']??'') && !empty($seen['song']);
    $waiting=!$active && !empty($choice['hash']);
    $labels=['playing'=>'Играет','paused'=>'Пауза','failed'=>'Ошибка плеера','loading'=>'Загрузка','blocked'=>'Нужен запуск вручную'];
    return ['report'=>$active?($labels[$seen['state']??'']??'Ожидание плеера'):'','song'=>$seen['song']??'','connected'=>(bool)$connected,'mode'=>$active?'obs':($waiting?'offline':($handoff?'handoff':'browser')),'hash'=>$widget['hash']??'','client'=>$seen['client']??''];
}
function panelPost(array $u,array $ch): never {
    $uid=(int)$u['id']; $cid=$ch['id']; $action=post('action');
    $ip=$_SERVER['REMOTE_ADDR']??'unknown';
    limit('panel:'.$uid.':'.$ip,90,60);
    if (str_starts_with($action,'highlights-')) highlightsAction($ch,$action);
    if ($action==='telegram-bot-link') go(telegramBotLink($ch));
    if ($action==='telegram-account-unlink') {telegramAccountUnlink($ch);flash('Telegram-аккаунт отвязан. Подключение канала сохранено.');go('/panel/misc?tab=telegram');}
    if ($action==='telegram-reset-template') {requirePermission($ch,'owner');setPref($ch,'telegram-draft',[]);flash('Готовый шаблон восстановлен.');go('/panel/misc?tab=telegram');}
    if ($action==='telegram-toggle') {requirePermission($ch,'owner');setPref($ch,'telegram-pause',['paused'=>post('enable')!=='1']);go('/panel/misc');}
    if ($action==='logout') {
        retireCurrentSession();
        $_SESSION=[];
        $cookie=session_get_cookie_params();
        unset($cookie['lifetime']);
        setcookie(session_name(),'', ['expires'=>1]+$cookie);
        session_destroy();
        go('/login');
    }
    if(str_starts_with($action,'account-')){requirePermission($ch,'owner');accountChange($u,$action);}
    if(in_array($action,['da-connect','da-disconnect'],true))daAction($ch,$action);
    if(in_array($action,['widget','widget-revoke','widget-style'],true))requirePermission($ch,'owner');
    if($action==='widget-style')saveWidgetStyle($ch);
    if ($action==='channel-switch') switchChannel($u);
    if (in_array($action,['mix-ai-settings','mix-ai','mix-sync','artist-ai'],true)) mixAiAction($ch,$action);
    if (in_array($action,['team-add','team-remove'],true)) teamChange($u,$ch,$action);
    if ($action==='faceit') {
        $nickname=post('nickname');
        if ($nickname==='') {
            setPref($ch,'faceit',[]);
        } else {
            if (!preg_match('/^[a-zA-Z0-9_-]{2,32}$/D',$nickname) || providerCredential('faceit')==='') throw new UserError('Проверьте никнейм FACEIT и конфигурацию ключа.');
            [$status,$profile]=twitchHttp('https://open.faceit.com/data/v4/players?'.http_build_query(['nickname'=>$nickname]),'GET',['Authorization: Bearer '.providerCredential('faceit')]);
            $player=$profile['player_id']??'';
            if ($status!==200 || !preg_match('/^[a-f0-9-]{36}$/Di',$player)) throw new UserError('FACEIT не подтвердил профиль.');
            [$statStatus,$stats]=twitchHttp('https://open.faceit.com/data/v4/players/'.$player.'/stats/cs2','GET',['Authorization: Bearer '.providerCredential('faceit')]);
            setPref($ch,'faceit',[
                'nickname'=>$profile['nickname']??$nickname,'elo'=>$profile['games']['cs2']['faceit_elo']??null,
                'matches'=>$statStatus===200?($stats['lifetime']['Matches']??null):null,'checked'=>now(),
            ]);
        }
        flash($nickname?'Профиль FACEIT обновлён.':'FACEIT отключён.');
        go('/panel/settings?tab=integrations');
    }
    if (in_array($action,['telegram-code','telegram-connect','telegram-disconnect'],true)) {
        requirePermission($ch,'owner');
        if ($action==='telegram-disconnect') {
            atomic(function() use($ch) {
                row('SELECT id FROM channels WHERE id=? FOR UPDATE',[$ch['id']]);
                setPref($ch,'telegram',[]);setPref($ch,'telegram-challenge',[]);setPref($ch,'telegram-bot-pending',[]);setPref($ch,'telegram-bot-link',[]);
            });
            flash('Анонсы Telegram отключены.');go('/panel/misc?tab=telegram');
        }
        if (!$ch['twitch_id'] || telegramBotId()==='' || plan($ch)==='start') throw new UserError('Подключите Twitch и проверьте доступность анонсов.');
        limit('telegram-bind:'.$ch['id'],8,600);
        if ($action==='telegram-code') {
            try { [$status,$body]=twitchHttp('https://api.telegram.org/bot'.providerCredential('telegram').'/getMe','GET'); }
            catch (Throwable) { throw new UserError('Telegram временно недоступен.'); }
            $name=(string)($body['result']['username']??'');
            if ($status!==200 || empty($body['ok']) || !preg_match('/^[A-Za-z0-9_]{5,32}$/D',$name)) throw new UserError('Бот Telegram не настроен. Обратитесь в поддержку.');
            setPref($ch,'telegram-challenge',['code'=>'streops-'.bin2hex(random_bytes(16)),'expires'=>time()+900,'username'=>$name]);
            flash('Код создан. Добавьте его в описание Telegram-канала.');
        } else {
            $challenge=pref($ch,'telegram-challenge');
            $verified=telegramVerify($ch,post('target'),$challenge);
            atomic(function() use($ch,$challenge,$verified) {
                $current=row('SELECT twitch_id FROM channels WHERE id=? FOR UPDATE',[$ch['id']]);
                if (($current['twitch_id']??null)!==$ch['twitch_id'] || $challenge!==pref($ch,'telegram-challenge') || $challenge['expires']<time() || !telegramLinked($ch,$verified))
                    throw new UserError('Настройки изменились. Создайте новый код.');
                setPref($ch,'telegram',$verified);setPref($ch,'telegram-challenge',[]);setPref($ch,'telegram-pause',['paused'=>false]);setPref($ch,'telegram-bot-pending',[]);setPref($ch,'telegram-bot-link',[]);
            });
            flash('Telegram подключён. Код можно убрать из описания канала.');
        }
        go('/panel/misc?tab=telegram');
    }
    if ($action==='telegram-draft') {
        requirePermission($ch,'owner');
        $message=trim(rawPost('message'));$button=trim(post('button'));
        $buttonOn=post('button_on')==='1';$buttonUrl=post('button_url');$photoMode=post('photo_mode');$photoUrl=post('photo_url');$style=post('button_style');$icon=post('button_icon');
        if(!mb_check_encoding($message,'UTF-8') || mb_strlen($message)<1 || mb_strlen($message)>1800 ||
           !mb_check_encoding($button,'UTF-8') || ($buttonOn&&mb_strlen($button)<1) || mb_strlen($button)>48)throw new UserError('Проверьте текст анонса и подпись кнопки.');
        if(preg_match_all('/\{([^{}]+)\}/u',$message,$vars) && array_diff($vars[1],['channel','title','category','stream_url']))throw new UserError('Используйте переменные из подсказки.');
        if (!in_array($photoMode,['none','stream','url'],true) || !in_array($style,['','primary','success','danger'],true) ||
            ($photoMode==='url'&&!telegramHttps($photoUrl)) || ($buttonUrl!==''&&!telegramHttps($buttonUrl)) ||
            ($icon!==''&&!preg_match('/^\d{1,20}$/D',$icon))) throw new UserError('Проверьте ссылку на изображение, кнопку и ID эмодзи.');
        if ($photoMode!=='none' && mb_strlen($message)>850) throw new UserError('Для анонса с фото используйте не более 850 символов шаблона.');
        setPref($ch,'telegram-draft',['message'=>$message,'button'=>$button,'button_on'=>$buttonOn,'button_url'=>$buttonUrl,'button_style'=>$style,'button_icon'=>$icon,'photo_mode'=>$photoMode,'photo_url'=>$photoMode==='url'?$photoUrl:'']);
        flash(telegramLinked($ch,pref($ch,'telegram'))?'Шаблон сохранён для следующего эфира.':'Черновик сохранён. Подключите Telegram для публикации.');
        go('/panel/misc?tab=telegram');
    }
    if ($action==='announce') {
        $provider=post('provider');
        if (!in_array($provider,['telegram','discord'],true)) throw new UserError('Неизвестная интеграция.');
        $target=post('target');
        if ($target!=='') validateIntegration($provider,$target);
        setPref($ch,$provider,['target'=>$target]);
        flash($target?'Канал для анонсов сохранён.':'Интеграция отключена.');
        go('/panel/settings?tab=integrations');
    }
    if ($action==='song-options') {
        if (plan($ch)==='start') throw new UserError('Настройки заказов доступны на тарифах Плюс и Про.');
        $options=['chat'=>post('chat')==='1','reward'=>post('reward'),'autocheck'=>post('autocheck')==='1','duplicates'=>post('duplicates')==='1','review'=>post('review')==='1'];
        $options['yt_fade']=true;
        $options['fade']=in_array(post('fade'),['0','2','4','6','8'],true)?(int)post('fade'):4;
        if ($options['reward']!=='' && !preg_match('/^[a-f0-9-]{36}$/Di',$options['reward'])) throw new UserError('Укажите ID награды из списка.');
        if ($options['reward']!=='') {
            $reward=actHelix($ch,'channel_points/custom_rewards','GET',['broadcaster_id'=>$ch['twitch_id'],'id'=>$options['reward']]);
            if (($reward['data'][0]['id']??'')!==$options['reward']) throw new UserError('Награда не найдена на Twitch.');
        }
        foreach (['minutes'=>[1,60],'cooldown'=>[0,3600],'limit'=>[1,20]] as $name=>[$min,$max]) {
            $options[$name]=filter_var(post($name),FILTER_VALIDATE_INT,['options'=>['min_range'=>$min,'max_range'=>$max]]);
            if ($options[$name]===false) throw new UserError('Проверьте ограничения заказа.');
        }
        setPref($ch,'song',$options); flash('Настройки заказов сохранены.'); go('/panel/music');
    }
    if ($action==='twitch-connect') twitchConnect($u);
    if ($action==='twitch-disconnect') {
        twitchDisconnect($ch); flash('Twitch отключён.'); go('/panel/settings?tab=integrations');
    }
    if ($action==='seen') {
        if (post('id')==='all') sql('UPDATE notices SET seen=UTC_TIMESTAMP() WHERE user_id=? AND seen IS NULL',[$uid]);
        else sql('UPDATE notices SET seen=UTC_TIMESTAMP() WHERE user_id=? AND id=? AND seen IS NULL',[$uid,(int)post('id')]);
        go('/panel/notifications');
    }
    if ($action==='timezone') {
        $zone=post('timezone');
        if (!in_array($zone,DateTimeZone::listIdentifiers(),true)) throw new UserError('Выберите часовой пояс из списка.');
        sql('UPDATE users SET timezone=? WHERE id=?',[$zone,$uid]);
        flash('Часовой пояс сохранён.'); go('/panel/settings?tab=security');
    }
    if ($action==='sessions-other') {
        $other=sql('SELECT id FROM sessions WHERE user_id=? AND id<>?',[$uid,$_SESSION['sid']])->fetchAll(PDO::FETCH_COLUMN);
        sql('DELETE FROM sessions WHERE user_id=? AND id<>?',[$uid,$_SESSION['sid']]);
        foreach ($other as $sid) forgetSession($sid);
        flash('Другие сеансы STREOPS завершены.');
        go('/panel/settings?tab=security');
    }
    if ($action==='session-revoke') {
        if (sql('DELETE FROM sessions WHERE user_id=? AND id=? AND id<>?',[$uid,post('id'),$_SESSION['sid']])->rowCount()) forgetSession(post('id'));
        flash('Сессия завершена.');
        go('/panel/settings?tab=security');
    }
    if(in_array($action,['widget','widget-revoke'],true))changeWidgetLink($ch,$action);
    if ($action==='library') libraryManage($ch);
    if ($action==='music-audio') {
        $level=filter_var(post('volume'),FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>100]]);
        $cmd=post('command');
        if ($level===false || !in_array($cmd,['','play','pause','seek'],true)) jsonOut(['ok'=>false],422);
        $ok=atomic(function() use($ch,$cid,$level,$cmd) {
            row('SELECT id FROM channels WHERE id=? FOR UPDATE',[$cid]);
            if (musicOutput($ch)['mode']!=='obs') return false;
            $settings=pref($ch,'music-audio');
            $settings['volume']=$level;
            $settings['quiet']=post('quiet')==='1';
            if ($cmd!=='') {
                $id=(int)post('id');
                if (!row("SELECT id FROM tracks WHERE id=? AND channel_id=? AND status='playing'",[$id,$cid])) return false;
                // A seek and a pause issued before the next widget poll must both arrive.
                $slot=$cmd==='seek'?'seek':'transport';
                $settings[$slot]=['song'=>$id,'id'=>token(),'time'=>time(),'cmd'=>$cmd,'target'=>max(0,min(86400,(float)post('target')))];
            }
            setPref($ch,'music-audio',$settings);
            return true;
        });
        jsonOut(['ok'=>$ok],$ok?200:409);
    }
    if ($action==='music-output') {
        $state=musicOutput($ch);
        if (post('mode')==='obs' && !$state['connected']) throw new UserError('Откройте виджет «Текущий трек» этого канала в OBS.');
        if ($state['mode']!=='handoff') {
            $audio=pref($ch,'music-audio');
            unset($audio['seek'],$audio['transport']);
            setPref($ch,'music-audio',$audio);
            $fallback=$state['mode']==='obs'?['previous'=>$state['client'],'until'=>time()+25]:[];
            setPref($ch,'music-output',post('mode')==='obs'?['hash'=>$state['hash'],'client'=>$state['client']]:$fallback);
        }
        go('/panel/music');
    }
    if (in_array($action,['song-auto','mix-profile','mix-later','mix-next','mix-hide','mix-refresh','mix-preview'],true)) mixAction($ch,$action);
    if ($action==='wave-clear') {
        if (!in_array(post('operation'),['reset','erase'],true)) throw new UserError('Неизвестная операция.');
        atomic(function() use($ch,$cid){
            row('SELECT id FROM channels WHERE id=? FOR UPDATE',[$cid]);
            waveClear($ch,post('operation')==='reset');
        });
        go('/panel/music');
    }
    if ($action==='song-favorite' || $action==='song-ended') {
        atomic(function() use($ch,$cid,$action) {
            row('SELECT id FROM channels WHERE id=? FOR UPDATE',[$cid]);
            $intent=post('reaction');
            if ($action==='song-favorite') {
                setPref($ch,'wave-queue',[]);
                if ($intent==='undo') {
                    $rules=pref($ch,'wave-feedback');
                    $k=post('key');
                    if (isset($rules[$k])) {
                        $bad=pref($ch,'wave-rejected');
                        unset($bad[$rules[$k]['url']],$rules[$k]);
                        setPref($ch,'wave-feedback',$rules);
                        setPref($ch,'wave-rejected',$bad);
                    }
                    return;
                }
            }
            if ($action==='song-favorite' && in_array($intent,['remove','restore'],true)) {
                $url=post('url');
                if ($intent==='remove') {
                    $list=pref($ch,'song-favorites');
                    if (!in_array($url,$list,true)) return;
                    setPref($ch,'song-favorites',array_values(array_diff($list,[$url])));
                } else {
                    $list=pref($ch,'song-dislikes');
                    if (!isset($list[$url])) return;
                    unset($list[$url]);
                    setPref($ch,'song-dislikes',$list);
                }
                mixQueueFeedback($ch);
                return;
            }
            $track=row("SELECT * FROM tracks WHERE channel_id=? AND id=? AND status='playing'",[$cid,(int)post('id')]);
            if (!$track) return;
            if ($action==='song-ended' && post('video')!=='' && post('video')!==$track['video_id']) return;
            if ($action==='song-favorite') {
                if (isset(WAVE_RESPONSES[$intent]) && $intent!=='dislike') {
                    waveReact($ch,$track,$intent);
                    return;
                }
                $url=$track['url'];
                $favorites=pref($ch,'song-favorites');
                $negative=pref($ch,'song-dislikes');
                if ($intent==='dislike') {
                    if (isset($negative[$url])) return;
                    $negative[$url]=$track['title'];
                    $favorites=array_diff($favorites,[$url]);
                } elseif (in_array($url,$favorites,true)) {
                    $favorites=array_diff($favorites,[$url]);
                } else {
                    if (count($favorites)>=100) throw new UserError('В избранном уже 100 треков.');
                    $favorites[]=$url;
                    unset($negative[$url]);
                }
                setPref($ch,'song-dislikes',$negative);
                setPref($ch,'song-favorites',array_values($favorites));
                if ($intent==='dislike') advanceMusic($ch,$track,true);
                mixQueueFeedback($ch);
                return;
            }
            if (musicOutput($ch)['mode']==='browser') advanceMusic($ch,$track,false,post('failed')==='1');
        });
        if (mixOptions($ch)['waiting']) {
            if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
            mixRefill($ch,true,true);
        }
        go('/panel/music');
    }
    if ($action==='track-add') {
        if ((int)$ch['owner_id']!==$uid) throw new UserError('Добавлять музыку в панели может владелец канала.');
        $title=post('title');
        if (mb_strlen($title)>160) throw new UserError('Укажите название трека, до 160 символов.');
        $request=post('query')?:post('url');
        [$url,$video,$resolvedTitle]=str_starts_with($request,'library:')?libraryOrder($ch,$request):ytOrder($request);
        $title=$resolvedTitle;

        $now=post('intent')==='now';
        atomic(function() use($ch,$cid,$title,$url,$video,$now) {
            row('SELECT id FROM channels WHERE id=? FOR UPDATE',[$cid]);
            reviewVideoOrders($ch);
            if ($now && post('edition')!=='') saveEdition($ch,post('edition'),$url,$title);
            $existing=row("SELECT id,status FROM tracks WHERE channel_id=? AND url=? AND status IN ('queued','playing') ORDER BY (status='playing') DESC,position,id LIMIT 1",[$cid,$url]);
            if ($existing && $now && $existing['status']==='playing') return;
            if ($existing && !$now && songOptions($ch)['duplicates']) throw new UserError('Трек уже в очереди.');
            if (!$now && (int)row("SELECT COUNT(*) AS total FROM tracks WHERE channel_id=? AND status='queued'",[$cid])['total']>=100) throw new UserError('В очереди уже 100 заказов.');
            if ($now) {
                $prior=row("SELECT id,title,url FROM tracks WHERE channel_id=? AND status='playing'",[$cid]);
                if ($prior) {
                    mixRemember($ch,$prior);
                    sql("UPDATE tracks SET status='skipped' WHERE id=?",[$prior['id']]);
                }
                if ($existing) {
                    sql("UPDATE tracks SET status='playing' WHERE id=?",[$existing['id']]);
                    return;
                }
            }
            $position=(int)row('SELECT COALESCE(MAX(position),0)+1 AS next FROM tracks WHERE channel_id=?',[$cid])['next'];
            $start=$now || (post('intent')!=='queue' && !row("SELECT id FROM tracks WHERE channel_id=? AND (status='playing' OR (status='queued' AND video_id IS NOT NULL)) LIMIT 1",[$cid]));
            sql('INSERT INTO tracks(channel_id,title,url,video_id,position,status) VALUES (?,?,?,?,?,?)',[$cid,$title,$url,$video,$position,$start?'playing':'queued']);
        });
        go('/panel/music');
    }
    if ($action==='track-source') {
        $id=(int)post('id');
        $item=row("SELECT * FROM tracks WHERE id=? AND channel_id=? AND video_id IS NULL AND status='queued'",[$id,$cid]);
        if (!$item) throw new UserError('Этот заказ уже изменился.');
        [$url,$video,$title]=ytOrder(post('url'));
        atomic(function() use($cid,$url,$video,$title,$id) {
            row('SELECT id FROM channels WHERE id=? FOR UPDATE',[$cid]);
            if (!row("SELECT id FROM tracks WHERE id=? AND channel_id=? AND video_id IS NULL AND status='queued'",[$id,$cid])) throw new UserError('Этот заказ уже изменился.');
            if (songOptions(['id'=>$cid])['duplicates'] && row("SELECT id FROM tracks WHERE channel_id=? AND url=? AND id<>? AND status IN ('queued','playing')",[$cid,$url,$id])) throw new UserError('Трек уже в очереди.');
            sql("UPDATE tracks SET url=?,video_id=?,title=? WHERE id=?",[$url,$video,$title,$id]);
            $first=row("SELECT id FROM tracks WHERE channel_id=? AND video_id IS NOT NULL AND status IN ('playing','queued') ORDER BY (status='playing') DESC,position,id LIMIT 1",[$cid]);
            if ((int)$first['id']===$id) sql("UPDATE tracks SET status='playing' WHERE id=?",[$id]);
        });
        go('/panel/music');
    }
    if ($action==='track-change') {
        modifyTrack($ch,post('operation'),(int)post('id'));
        go('/panel/music');
    }
    if ($action==='chat') {
        $message=post('message');
        if (!$ch['twitch_id'] || $message==='' || mb_strlen($message)>500) throw new UserError('Подключите Twitch и введите сообщение до 500 символов.');
        $payload=['broadcaster_id'=>$ch['twitch_id'],'sender_id'=>$ch['twitch_id'],'message'=>$message];
        $parent=null;
        $reply=post('reply_to');
        if ($reply!=='') {
            $parent=row("SELECT actor,provider_id FROM events e WHERE channel_id=? AND kind='channel.chat.message' AND provider_id=? AND NOT EXISTS (
                SELECT 1 FROM events d WHERE d.channel_id=e.channel_id AND d.kind='channel.chat.message_delete' AND d.provider_id=e.provider_id
            )",[$cid,$reply]);
            if (!$parent) throw new UserError('Исходное сообщение уже недоступно.');
            $payload['reply_parent_message_id']=$parent['provider_id'];
        }
        $result=actHelix($ch,'chat/messages','POST',[],$payload);
        $delivery=$result['data'][0]??[];
        if (empty($delivery['is_sent'])) {
            flash('Twitch не принял сообщение.');
            go('/panel#chat');
        }
        if (is_string($delivery['message_id']??null) && $delivery['message_id']!=='') {
            recordSentChat($ch,$delivery['message_id'],$message,$parent);
        }
        go('/panel#chat');
    }
    if ($action==='automod') {
        $message=post('id'); $choice=post('choice');
        if (!in_array($choice,['ALLOW','DENY'],true) || !row("SELECT id FROM events WHERE channel_id=? AND kind='automod.message.hold' AND provider_id=?",[$cid,$message])) throw new UserError('Сообщение больше не доступно.');
        actHelix($ch,'moderation/automod/message','POST',[],['user_id'=>$ch['twitch_id'],'msg_id'=>$message,'action'=>$choice]);
        sql('INSERT IGNORE INTO events(channel_id,kind,provider_id,actor,data) VALUES (?,?,?,?,?)',[$cid,'automod.decision',$message,$u['name'],j(['decision'=>$choice])]);
        go('/panel/moderation');
    }
    if ($action==='viewer') {
        $target=post('target'); $operation=post('operation'); $reason=post('reason');
        if ($operation==='vip' && $target!=='' && $target===(string)$ch['twitch_id']) {
            orbitError(409,'Вы уже владелец канала','Twitch не позволяет назначить VIP владельцу собственного канала.','/panel','Вернуться в чат');
        }
        if (!$ch['twitch_id'] || !preg_match('/^\d{1,30}$/D',$target) ||
            !row('SELECT id FROM events WHERE channel_id=? AND actor_id=? LIMIT 1',[$cid,$target]) || mb_strlen($reason)>150) throw new UserError('Проверьте зрителя и причину.');
        $query=['broadcaster_id'=>$ch['twitch_id'],'moderator_id'=>$ch['twitch_id']];
        if ($operation==='timeout' || $operation==='ban') {
            $body=['user_id'=>$target];
            if ($reason!=='') $body['reason']=$reason;
            if ($operation==='timeout') {
                if ($target===(string)$ch['twitch_id']) throw new UserError('Владельцу канала нельзя выдать мут.');
                $seconds=filter_var(post('seconds'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>1209600]]);
                if ($seconds===false) throw new UserError('Срок должен составлять 1–1209600 секунд.');
                $body['duration']=$seconds;
            }
            actHelix($ch,'moderation/bans','POST',$query,['data'=>$body]);
        } elseif ($operation==='warning') {
            if ($reason==='') throw new UserError('Укажите причину предупреждения.');
            actHelix($ch,'moderation/warnings','POST',$query,['data'=>['user_id'=>$target,'reason'=>$reason]]);
        } elseif (in_array($operation,['vip','moderator'],true)) {
            actHelix($ch,$operation==='vip'?'channels/vips':'moderation/moderators','POST',['broadcaster_id'=>$ch['twitch_id'],'user_id'=>$target]);
        } elseif ($operation==='note') {
            if ($reason==='') throw new UserError('Введите текст заметки.');
        } else throw new UserError('Неизвестное действие.');
        sql('INSERT INTO events(channel_id,kind,actor_id,actor,data) VALUES (?,?,?,?,?)',[
            $cid,'local.'.$operation,$target,$u['name'],j(['reason'=>$reason,'duration'=>$seconds??null]),
        ]);
        if ($operation==='timeout' && post('quick')==='1') jsonOut(['ok'=>true]);
        flash('Действие сохранено.');
        go('/panel/viewer?id='.$target);
    }
    if ($action==='rule-save') {
        $rule=post('rule');
        if (!isset(RULES[$rule])) throw new UserError('Неизвестное правило.');
        if (mb_strlen(post('exceptions'))>1500 || mb_strlen(post('terms'))>2500) throw new UserError('Список слишком длинный.');
        $threshold=filter_var(post('threshold'),FILTER_VALIDATE_INT,['options'=>['min_range'=>2,'max_range'=>100]]);
        if ($threshold===false) throw new UserError('Порог должен составлять от 2 до 100.');
        $choice=post('response')?:'review';
        if (!isset(RULE_ACTIONS[$choice])) throw new UserError('Выберите действие.');
        if ($rule==='words' && post('enabled')==='1' && trim(post('terms')," ,")==='') throw new UserError('Введите слова для проверки.');
        $links=array_values(array_filter(array_keys(LINK_OPTIONS),static fn($key)=>post($key)==='1'));
        setPref($ch,'rule.'.$rule,['enabled'=>post('enabled')==='1','threshold'=>$threshold,
            'exceptions'=>post('exceptions'),'terms'=>post('terms'),'action'=>$choice,'links'=>$links]);
        go('/panel/moderation');
    }
    throw new UserError('Действие недоступно.');
}
function eventList(array $ch,int $after=0,string $kind='',int $before=0,int $limit=50): array {
    $params=[$ch['id']]; $where='';
    if ($kind!=='') { $where.=' AND kind=?'; $params[]=$kind; }
    if ($after) { $where.=' AND id>?'; $params[]=$after; }
    if ($before) { $where.=' AND id<?'; $params[]=$before; }
    $order=$after?'ASC':'DESC';
    return sql("SELECT * FROM events WHERE channel_id=? $where ORDER BY id $order LIMIT ".max(1,min(100,$limit)),$params)->fetchAll();
}
function recordSentChat(array $ch,string $id,string $message,?array $parent=null): void {
    $event=['message'=>['text'=>$message],'badges'=>[['set_id'=>'broadcaster']],'streops_sent'=>true];
    if ($parent) $event['reply']=['parent_user_name'=>$parent['actor'],'parent_message_id'=>$parent['provider_id']];
    sql('INSERT IGNORE INTO events(channel_id,kind,provider_id,actor_id,actor,data,created) SELECT id,?,?,?,?,?,UTC_TIMESTAMP() FROM channels WHERE id=? AND twitch_id=?',[
        'channel.chat.message',$id,$ch['twitch_id'],$ch['twitch_login'],j($event),$ch['id'],$ch['twitch_id'],
    ]);
}
function chatLine(array $entry,array $u,bool $widget=false,array $emotes=[],bool $obsChat=false): string {
    $event=data($entry['data']);
    $message=$event['message']??[];
    $badges=array_column($event['badges']??[],'set_id');
    $role=match(true) {
        in_array('broadcaster',$badges,true)=>'Владелец', in_array('moderator',$badges,true)=>'Модератор',
        in_array('vip',$badges,true)=>'VIP', default=>'',
    };
    $author=h($entry['actor']??'Twitch');
    if($obsChat && $widget && opsIdentity(['id'=>(string)($entry['actor_id']??''),'login'=>strtolower((string)($event['chatter_user_login']??$entry['actor']??''))])){
        $author=streopsAdminMark(true).$author;
    }
    if (!$widget) $author='<a data-viewer-link href="/panel/viewer?id='.h($entry['actor_id']).'">'.$author.'</a>';
    $contents='';
    foreach ($message['fragments']??[] as $f) {
        $emote=$f['emote']['id']??'';
        if ($f['type']==='emote' && preg_match('/^[\w-]{1,100}$/D',$emote)) {
            $contents.='<img class="emote" data-image-fallback="'.h(imageFallback('twitch',$emote)).'" src="https://static-cdn.jtvnw.net/emoticons/v2/'.h($emote).'/default/dark/1.0" alt="'.h($f['text']).'">';
        } else $contents.=renderPlainEmotes($f['text'],$emotes);
    }
    if ($contents==='') $contents=renderPlainEmotes($message['text']??'',$emotes);
    $replyName=$event['reply']['parent_user_name']??'';
    $replyLabel=$replyName!==''?'<span class="chat-parent">↳ '.h($replyName).' </span>':'';
    $nickColor=preg_match('/^#[a-f0-9]{6}$/iD',$event['color']??'')?$event['color']:'';
    return '<div data-nick22="'.h($nickColor).'" class="chat-line'.($role?' elevated':'').'" data-id="'.h($entry['id']).'" data-text="'.h($message['text']??'').'" data-twitch-user="'.h($entry['actor_id']).'" data-message="'.h($entry['provider_id']).'"><small>'.h(displayTime($entry['created'],$u['timezone'])).'</small> '.$replyLabel.renderChatBadges($event['badges']??[],(int)($entry['channel_id']??0)).'<b>'.$author.'</b><p>'.$contents.'</p></div>';
}
function visibleChat(array $ch,int $after=0): array {
    $order=$after?'ASC':'DESC';
    return sql("SELECT e.* FROM events e WHERE e.channel_id=? AND e.kind='channel.chat.message' AND e.id>? AND NOT EXISTS (
        SELECT 1 FROM events d WHERE d.channel_id=e.channel_id AND d.kind='channel.chat.message_delete' AND d.provider_id=e.provider_id
    ) ORDER BY e.id $order LIMIT 50",[$ch['id'],$after])->fetchAll();
}
// Bump when widget assets or the document shell changes. URLs issued to OBS stay stable.
const OBS_REVISION = '20261222-2';
function widgetResponse(string $hash): never {
    $style='<link rel="stylesheet" href="/assets/obs-frame.css?v='.OBS_REVISION.'">';
    header('X-Robots-Tag: noindex, nofollow');
    header('Referrer-Policy: no-referrer');
    $record=row('SELECT w.kind,c.*,u.timezone,p.name AS saved_link FROM widgets w JOIN channels c ON c.id=w.channel_id JOIN users u ON u.id=c.owner_id LEFT JOIN preferences p ON p.channel_id=w.channel_id AND p.name=CONCAT(\'obs-link-\',w.kind) WHERE w.hash=?',[$hash]);
    if (!$record) { http_response_code(404); echo 'Виджет недоступен'; exit; }
    if(!$record['saved_link'])rememberWidgetLink($record,$hash);
    if ($record['kind']==='track') header('Referrer-Policy: strict-origin');
    $html='';
    $client=query('client');
    $obsClient=preg_match('/^[a-f0-9]{32}$/D',$client)===1;
    if ($record['kind']==='track' && $obsClient && query('cover')!=='') {
        if (!row("SELECT id FROM tracks WHERE channel_id=? AND status='playing' AND url=?",[$record['id'],'library:'.query('cover')])) {http_response_code(404); exit;}
        libraryCover($record,query('cover'));
    }
    if ($record['kind']==='track' && $obsClient && query('jamendo')!=='') jamendoStream($record,$client);
    if ($record['kind']==='track' && $obsClient && query('audio')!=='') {
        $state=musicOutput($record);
        if ($state['mode']!=='obs' || $state['client']!==$client ||
            (!row("SELECT id FROM tracks WHERE channel_id=? AND status='playing' AND url=?",[$record['id'],'library:'.query('audio')]) &&
             (nextAudioOrder($record)['url']??'')!=='library:'.query('audio'))) {
            http_response_code(403); exit;
        }
        libraryStream($record);
    }
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        if ($record['kind']!=='track' || !$obsClient) jsonOut(['ok'=>false],403);
        $state=musicOutput($record);
        if ($state['mode']==='obs' && $state['client']===$client && $state['hash']===$hash) ytReviewSaved($record);
        $refill=false;
        atomic(function() use($record,$client,$hash,&$refill) {
            row('SELECT id FROM channels WHERE id=? FOR UPDATE',[$record['id']]);
            $state=musicOutput($record);
            if ($state['mode']!=='obs' || $state['client']!==$client || $state['hash']!==$hash) return;
            $track=row("SELECT * FROM tracks WHERE channel_id=? AND id=? AND status='playing'",[$record['id'],(int)post('ended')]);
            if ($track) {
                advanceMusic($record,$track,false,post('failed')==='1');
                $refill=mixOptions($record)['waiting'];
            }
        });
        if ($refill) mixRefill($record,true,true);
        jsonOut(['ok'=>true]);
    }
    if ($record['kind']==='chat') {
        $html='<span hidden data-design22="'.h(j(chatDesign($record))).'"></span>';
        $emotes=emoteMap($record);
        foreach (array_reverse(visibleChat($record)) as $entry) $html.=chatLine($entry,$record,true,$emotes,true);
    }
    if ($record['kind']==='track') {
        if ($obsClient && query('data')==='1') {
            atomic(function() use($record,$hash,$client) {
                row('SELECT id FROM channels WHERE id=? FOR UPDATE',[$record['id']]);
                $seen=pref($record,'music-widget-seen');
                if (($seen['hash']??'')===$hash && ($seen['client']??'')!==$client && ($seen['time']??0)>time()-25) return;
                setPref($record,'music-widget-seen',['state'=>substr(query('state'),0,12),'song'=>substr(query('song'),0,22),'listened'=>substr(query('listened'),0,5),'position'=>max(0,min(86400,(float)query('position'))),'duration'=>max(0,min(86400,(float)query('duration'))),'hash'=>$hash,'client'=>$client,'time'=>time()]);
            });
        }
        $playing=row("SELECT id,title,video_id,url FROM tracks WHERE channel_id=? AND status='playing' LIMIT 1",[$record['id']]);
        $design=studioDesign($record,'track');
        $html=studioBlock('track',$design,$playing??[],($playing && $obsClient && $design['cover'])?coverTag($record,$playing,$client,true):'');
        $output=musicOutput($record);
        if ($playing && audioTrack($playing) && $obsClient && $output['mode']==='obs' && $output['client']===$client) {
            $auto=mixOptions($record);
            $autoSong=$auto['enabled'] && (int)$auto['song']===(int)$playing['id'];
            $html.=songMedia($playing,$client).fadePlan($record,$playing,nextAudioOrder($record),$client);
        }
    }
    if ($record['kind']==='stream') {
        $fresh=$record['twitch_id'] && $record['stream_checked'] && strtotime($record['stream_checked'].' UTC')>=time()-180;
        $html=studioBlock('stream',studioDesign($record,'stream'),$fresh?data($record['stream_json']):[],'',$fresh?'Вне эфира':'Нет данных');
    }
    if (query('data')==='1') {
        $audio=null;
        if ($record['kind']==='track' && $obsClient && $output['mode']==='obs' && $output['client']===$client) {
            $audio=pref($record,'music-audio')+['volume'=>75,'quiet'=>false];
            foreach (['transport','seek'] as $slot) {
                if (($audio[$slot]['time']??0)<time()-20) unset($audio[$slot]);
            }
        }
        // Older sources already polling can adopt layout fixes without a manual refresh.
        if (query('obsVersion')!==OBS_REVISION) $html.=$style;
        jsonOut(['html'=>$html,'obsVersion'=>OBS_REVISION,'autoSong'=>$autoSong??false,'audio'=>$audio]);
    }
    htmlPage(WIDGETS[$record['kind']],$style.'<main id="obs" data-version="'.OBS_REVISION.'" data-kind="'.h($record['kind']).'">'.$html.'</main>','widget',false,$record['kind']==='track'); exit;
}
