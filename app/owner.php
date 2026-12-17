<?php
declare(strict_types=1);

function ownerUnlocked(): bool {
    return ($_SESSION['owner_read_until']??0)>time()
        && ($_SESSION['owner_sid']??null)===($_SESSION['sid']??false);
}
function ownerChange(array $s,string $action): never {
    if (!isset($s['seed'])) throw new UserError('Сначала настройте подтверждение в разделе сайта.');
    if ($action!=='unlock' && !ownerUnlocked()) throw new UserError('Снова откройте раздел пользователей.');
    $step=totpMatch(unseal($s['seed']),post('code'));
    if (!$step || $step<=$s['step']) throw new UserError('Нужен новый код из приложения.');
    // Consume the code before a database action, even on rollback.
    $s['step']=$step;
    $s['version']++;
    $s['audit'][]=['at'=>now(),'from'=>$s['mode'],'to'=>$s['mode'],'actor'=>OPS_OWNER,'action'=>$action==='unlock'?'Вход в раздел пользователей':'Подтверждение операции'];
    $s['audit']=array_slice($s['audit'],-100);
    opsSave($s);
    if ($action==='unlock') {
        $_SESSION['owner_read_until']=time()+600;
        $_SESSION['owner_sid']=$_SESSION['sid'];
        go('/admin?users=1');
    }
    $uid=filter_var(post('uid'),FILTER_VALIDATE_INT);
    $reason=post('reason');
    if (!$uid || $uid<1 || post('confirm')!=='yes' || !mb_check_encoding($reason,'UTF-8') || mb_strlen($reason)<3 || mb_strlen($reason)>160)
        throw new UserError('Подтвердите действие и укажите причину от 3 до 160 символов.');
    atomic(function() use($uid,$action,$reason){
        $u=row('SELECT id FROM users WHERE id=? FOR UPDATE',[$uid]);
        $ch=row('SELECT id FROM channels WHERE owner_id=? FOR UPDATE',[$uid]);
        if (!$u || !$ch || (string)$ch['id']!==post('channel')) throw new UserError('Канал изменился.');
        $state=pref($ch,'owner-policy');
        if ((string)($state['revision']??0)!==post('revision')) throw new UserError('Карточка изменилась. Обновите страницу.');
        $details=['actor'=>OPS_OWNER,'reason'=>$reason,'user'=>$uid];
        switch ($action) {
            case 'block': case 'unblock': case 'revoke':
                if ($uid===(int)$_SESSION['uid'] || opsOwner($u)) throw new UserError('Операция над владельцем запрещена.');
                if ($action!=='revoke') $state['blocked']=$action==='block';
                if ($action!=='unblock') {
                    sql('UPDATE users SET auth_version=auth_version+1 WHERE id=?',[$uid]);
                    $details['sessions']=sql('DELETE FROM sessions WHERE user_id=?',[$uid])->rowCount();
                }
                break;
            case 'quota':
                foreach (['daily'=>10000,'monthly'=>310000] as $key=>$max) {
                    $n=filter_var(post($key),FILTER_VALIDATE_INT);
                    if ($n===false || $n<0 || $n>$max) throw new UserError('Проверьте лимиты AI.');
                    $state[$key]=$details[$key]=$n;
                }
                if ($state['monthly']<$state['daily']) throw new UserError('Месячный лимит должен покрывать дневной.');
                break;
            case 'plan':
                $plan=post('plan');
                $date=DateTimeImmutable::createFromFormat('!Y-m-d',post('until'),new DateTimeZone('UTC'));
                if (!in_array($plan,['start','plus','pro'],true) || !$date || $date->format('Y-m-d')!==post('until') || $date->getTimestamp()<=time()) throw new UserError('Проверьте тариф и дату окончания.');
                $details['plan']=$plan;
                $details['until']=$date->format('Y-m-d H:i:s');
                sql('INSERT INTO channel_access(channel_id,plan,expires_at) VALUES (?,?,?) ON DUPLICATE KEY UPDATE plan=VALUES(plan),expires_at=VALUES(expires_at)',[$ch['id'],$plan,$details['until']]);
                break;
            case 'reset':
                sql('DELETE FROM channel_access WHERE channel_id=?',[$ch['id']]);
                break;
            default: throw new UserError('Неизвестная операция.');
        }
        $state['revision']=1+($state['revision']??0);
        setPref($ch,'owner-policy',$state);
        sql('INSERT INTO access_audit(channel_id,kind,data) VALUES (?,?,?)',[$ch['id'],'ops_'.$action,j($details)]);
    });
    $_SESSION['ops_saved']=true;
    go('/admin?users=1&uid='.$uid);
}

require_once __DIR__.'/owner_view.php';
function ownerUI(array $s,array $u):never {
    if (!opsOwner($u)) jsonOut(['error'=>'Нет доступа'],403);
    header('Referrer-Policy: strict-origin');
    $body='<p><a href="/admin">← Обзор</a></p>';
    $start='<form class="operation" method="post" action="/admin">'.csrf().'<input type="hidden" name="version" value="'.$s['version'].'">';
    $code='<label>Код из приложения<input name="code" placeholder="000000" required inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}"></label>';
    if (!ownerUnlocked()) {
        $body.=isset($s['seed'])?$start.'<p>Доступ к данным на 10 минут. Для изменений потребуется новый код.</p>'.$code.'<button class="button" name="op" value="unlock">Открыть список</button></form>':'<p>Сначала закрепите ключ приложения в управлении сайтом.</p>';
        adminRender('people','Пользователи','<section class="gate"><h2>Подтвердите доступ</h2>'.str_replace('<p><a href="/admin">← Обзор</a></p>','',$body).'<p><a href="/admin?view=site">Настройка приложения →</a></p></section>');
    }
    $body='';
    $id=(int)query('uid');
    if (!$id) {
        $q=mb_substr(post('search'),0,100);
        $after=max(0,(int)post('after'));
        $form='<form class="ops-form" method="post" action="/admin?users=1">'.csrf().'<input type="hidden" name="op" value="search">';
        $body.='<section class="directory">'.$form.'<label>Поиск по ID, имени, Twitch или точному адресу почты<input placeholder="Найти пользователя" name="search"  maxlength="100" value="'.h($q).'"></label><button class="button">Найти</button></form>';
        $sql='SELECT u.id,u.name,t.login,u.created_at FROM users u LEFT JOIN twitch_accounts t ON t.user_id=u.id WHERE u.id>?';
        $params=[$after];
        if ($q!=='') {
            $sql.=' AND (u.id=? OR LOCATE(?,u.name)>0 OR LOCATE(?,t.login)>0 OR u.email=?)';
            array_push($params,ctype_digit($q)?(int)$q:0,$q,ltrim($q,'@')?:$q,$q);
        }
        $list=sql($sql.' ORDER BY u.id LIMIT 21',$params)->fetchAll();
        if (!$list) $body.='<p>Пользователи не найдены.</p>';
        foreach(array_slice($list,0,20) as $r) $body.='<a class="person" href="/admin?users=1&amp;uid='.(int)$r['id'].'"><span class="avatar">'.h(mb_strtoupper(mb_substr($r['name'],0,1))).'</span><span><b>'.h($r['name']).'</b><small>#'.(int)$r['id'].' · '.h($r['login']??'Без Twitch').'</small></span><time>С '.h(substr($r['created_at'],0,10)).'</time>'.adminGlyph('next').'</a>';
        if(count($list)>20) $body.=$form.'<input type="hidden" name="search" value="'.h($q).'"><button class="button" name="after" value="'.(int)$list[19]['id'].'">Далее</button></form>';
        adminRender('people','Пользователи',$body.'</section>');
    }
    $r=row('SELECT u.name,u.email,u.verified_at,u.created_at,t.login,c.id,c.twitch_login,c.stream_checked,a.expires_at FROM users u JOIN channels c ON c.owner_id=u.id LEFT JOIN twitch_accounts t ON t.user_id=u.id LEFT JOIN channel_access a ON a.channel_id=c.id WHERE u.id=?',[$id]);
    if (!$r) throw new UserError('Канал не найден.');
    $state=pref($r,'owner-policy');
    $session=row('SELECT COUNT(*) AS n,MAX(last_seen) AS last_seen FROM sessions WHERE user_id=? AND last_seen>? AND created>?',[$id,future(-2592000),future(-7776000)]);
    $blocked=!empty($state['blocked']);
    $body.='<p><a href="/admin?users=1">← Все пользователи</a></p><section><h2>'.h($r['name']).' · #'.$id.'</h2><p>'.h($r['email']).($r['verified_at']?' · подтверждена':' · без подтверждения').'</p>'.
      '<p>Регистрация · '.h($r['created_at']).' UTC<br>Вход · '.($blocked?'заблокирован':'разрешён').'<br>Активные сессии · '.(int)$session['n'].'<br>Последняя активность в них · '.h($session['last_seen']??'нет данных').' (UTC)</p>'.
      '<p>Вход через Twitch · '.h($r['login']??'нет').'<br>Канал · '.h($r['twitch_login']??'не подключён').'<br>Проверка эфира (UTC) · '.h($r['stream_checked']??'нет данных').'</p>';
    $start.='<input type="hidden" name="uid" value="'.$id.'"><input type="hidden" name="channel" value="'.(int)$r['id'].'"><input type="hidden" name="revision" value="'.(int)($state['revision']??0).'">';
    $form=static fn($title,$fields,$op)=>'<details name="action" class="'.(in_array($op,['block','revoke','reset'],true)?'risk':'').'"><summary>'.h($title).'</summary>'.$start.$fields.'<label>Причина<input required minlength="3" maxlength="160" name="reason"></label>'.$code.'<label class="check"><input type="checkbox" required name="confirm" value="yes"> Подтверждаю действие для #'.$id.'</label><button class="button" name="op" value="'.$op.'">'.h($title).'</button></form></details>';
    if ($id!==(int)$u['id']) {
        $body.=$form($blocked?'Разрешить вход':'Заблокировать вход','<p>Блокировка завершит сеансы. Бот и внешние интеграции продолжат работать.</p>',$blocked?'unblock':'block');
        $body.=$form('Завершить все сеансы','','revoke');
    }
    $body.='</section><div class="pair"><section><h2>Тариф · '.h(plan($r)).'</h2><p>Временное назначение до '.h($r['expires_at']??'—').' UTC. Базовый доступ на период запуска — Pro. Оплата не списывается.</p>';
    $body.=$form('Назначить или продлить тариф','<label>Тариф<select name="plan"><option>start</option><option>plus</option><option>pro</option></select></label><label>До начала дня UTC<input name="until" type="date" min="'.gmdate('Y-m-d',time()+86400).'" required></label>','plan');
    if ($r['expires_at']) $body.=$form('Вернуть базовый доступ','','reset');
    [$daily,$monthly]=mixCaps($state);
    $body.='</section><section><h2>AI · музыка</h2><p>'.h(mixQuotaText($r)).'</p>'.$form('Изменить лимиты','<p>Ноль отключает новые запросы. Личный ключ может иметь более строгий лимит.</p><label>В сутки<input type="number" name="daily" min="0" max="10000" required value="'.$daily.'"></label><label>В месяц<input type="number" name="monthly" min="0" max="310000" required value="'.$monthly.'"></label>','quota');
    $body.='</section></div><section><h2>Последние действия владельца</h2>';
    $names=['ops_block'=>'Вход закрыт','ops_unblock'=>'Вход открыт','ops_revoke'=>'Сеансы завершены','ops_plan'=>'Тариф назначен','ops_reset'=>'Базовый доступ','ops_quota'=>'Лимиты AI'];
    $logs=sql("SELECT kind,created,data FROM access_audit WHERE channel_id=? AND LEFT(kind,4)='ops_' ORDER BY id DESC LIMIT 20",[$r['id']])->fetchAll();
    if (!$logs) $body.='<p>Изменений пока нет.</p>';
    foreach($logs as $log) {
        $d=data($log['data']);
        $extra=isset($d['plan'])?$d['plan'].' до '.$d['until']:(isset($d['daily'])?$d['daily'].' / '.$d['monthly']:'');
        $body.='<p>'.h($log['created']).' UTC · '.h($names[$log['kind']]??'Изменение').' '.h($extra).'<br>'.h($d['reason']??'').'</p>';
    }
    adminRender('people','Аккаунт',$body.'</section>');
}
