<?php
declare(strict_types=1);

const TEAM_PERMISSIONS=['chat'=>'Отправка сообщений','moderation'=>'Модерация Twitch и правила','analytics'=>'Просмотр аналитики'];

function selectedChannel(array $u): array {
    if (!empty($_SESSION['channel_id'])) {
        $member=row('SELECT c.*,m.permissions FROM channels c JOIN channel_members m ON c.id=m.channel_id WHERE m.channel_id=? AND m.user_id=?',[
            $_SESSION['channel_id'],$u['id'],
        ]);
        if ($member) return $member;
        unset($_SESSION['channel_id']);
    }
    return channel((int)$u['id']);
}
function allowed(array $ch,string $permission): bool {
    if (!array_key_exists('permissions',$ch)) return true;
    return isset(TEAM_PERMISSIONS[$permission]) && in_array($permission,data($ch['permissions']),true);
}
function requirePermission(array $ch,string $key): void {
    if (!allowed($ch,$key)) throw new UserError('Владелец канала не предоставил доступ к этой операции.');
}
function panelAccess(array $ch,string $path,string $method): void {
    if ($path==='/api/live') {
        $needed=match(query('mode')) { 'mod'=>'moderation', 'notices','music'=>'owner', default=>null };
        if ($needed) requirePermission($ch,$needed);
        return;
    }
    if ($path==='/panel/action' && $method==='POST') {
        $needed=match(post('action')) {
            'chat'=>'chat', 'automod','viewer','rule-save'=>'moderation',
            'channel-switch','logout'=>null, default=>'owner',
        };
        if ($needed) {
            requirePermission($ch,$needed);
            if (post('context')!==(string)$ch['id']) throw new UserError('Активный канал изменился. Откройте форму заново.');
        }
        return;
    }
    $needed=match($path) {
        '/panel','/panel/team'=>null,
        '/panel/moderation','/panel/rules','/panel/viewer'=>'moderation',
        '/panel/analytics','/panel/events'=>'analytics',
        default=>'owner',
    };
    if ($needed) requirePermission($ch,$needed);
}
function switchChannel(array $u): never {
    $id=post('channel');
    if ($id==='own') unset($_SESSION['channel_id']);
    elseif (preg_match('/^\d{1,19}$/D',$id) && row('SELECT channel_id FROM channel_members WHERE user_id=? AND channel_id=?',[$u['id'],$id])) $_SESSION['channel_id']=$id;
    else throw new UserError('Этот канал недоступен.');
    go('/panel');
}
function teamChange(array $u,array $ch,string $action): never {
    if ($action==='team-add') {
        $login=strtolower(ltrim(post('login'),'@'));
        if (!preg_match('/^[a-z0-9_]{1,40}$/D',$login)) throw new UserError('Укажите логин Twitch.');
        $target=row('SELECT user_id id FROM twitch_accounts WHERE login=?',[$login]);
        if (!$target || $target['id']===$u['id']) throw new UserError('Участник должен один раз войти в STREOPS через Twitch.');
        $requested=$_POST['permissions']??[];
        $provided=array_values(array_intersect(array_keys(TEAM_PERMISSIONS),is_array($requested)?array_filter($requested,'is_string'):[]));
        atomic(function() use($ch,$target,$provided) {
            sql('INSERT INTO channel_members VALUES (?,?,?) ON DUPLICATE KEY UPDATE permissions=VALUES(permissions)',[$ch['id'],$target['id'],j($provided)]);
            sql('INSERT INTO access_audit(channel_id,kind,data) VALUES (?,?,?)',[$ch['id'],'member_set',j(['user_id'=>$target['id'],'permissions'=>$provided])]);
            notice((int)$target['id'],'Доступ к каналу STREOPS','Выберите канал в разделе «Команда».');
        });
    } else {
        atomic(function() use($ch) {
            $target=(int)post('id');
            sql('DELETE FROM channel_members WHERE channel_id=? AND user_id=?',[$ch['id'],$target]);
            sql('INSERT INTO access_audit(channel_id,kind,data) VALUES (?,?,?)',[$ch['id'],'member_revoke',j(['user_id'=>$target])]);
        });
    }
    go('/panel/team');
}
function plan(array $ch): string {
    // Keep rollout access for channels without an active override.
    $a=row('SELECT plan FROM channel_access WHERE channel_id=? AND expires_at>UTC_TIMESTAMP()',[$ch['id']]);
    return in_array($a['plan']??null,['start','plus','pro'],true)?$a['plan']:'pro';
}
function planPeriod(array $u,array $ch,bool $analytics=false): array {
    $allowed=match(plan($ch)) {
        'pro'=>['week','month','quarter','year'], 'plus'=>['week','month'], default=>['week'],
    };
    $wanted=query('period')?:($analytics?end($allowed):'week');
    if (!in_array($wanted,$allowed,true)) throw new UserError('Выбранный период доступен на другом тарифе.');
    $tz=new DateTimeZone($u['timezone']);
    $end=(new DateTimeImmutable('today',$tz))->modify('+1 day');
    $start=match($wanted) {
        'year'=>$end->modify('-1 year'),
        'quarter'=>$end->modify('-90 days'),
        'month'=>$end->modify('-30 days'),
        default=>$end->modify('-7 days'),
    };
    return [$start,$end,$wanted,$allowed];
}
function teamScreen(array $u,array $ch): string {
    $main=paneTitle('Команда','Каналы и права команды').'<section class="box content"><h2>Доступные каналы</h2>'.
        actionForm('channel-switch',hidden('channel','own').btn('Мой канал',!isset($ch['permissions'])));
    $memberships=sql('SELECT c.id,u.name FROM channel_members m JOIN channels c ON c.id=m.channel_id JOIN users u ON u.id=c.owner_id WHERE m.user_id=? ORDER BY u.name',[$u['id']])->fetchAll();
    foreach ($memberships as $m) $main.='<div class="event-row"><b>'.h($m['name']).'</b>'.actionForm('channel-switch',hidden('channel',$m['id']).btn($m['id']===$ch['id']?'Текущий канал':'Открыть',$m['id']===$ch['id'])).'</div>';
    $main.='</section>';
    if (isset($ch['permissions'])) return $main;
    $main.='<section class="box content"><h2>Участники моего канала</h2>';
    $members=sql('SELECT m.user_id,m.permissions,u.name FROM channel_members m JOIN users u ON u.id=m.user_id WHERE m.channel_id=? ORDER BY u.name',[$ch['id']])->fetchAll();
    foreach ($members as $m) {
        $labels=[];
        foreach (data($m['permissions']) as $right) if (isset(TEAM_PERMISSIONS[$right])) $labels[]=TEAM_PERMISSIONS[$right];
        $main.='<div class="event-row"><div><b>'.h($m['name']).'</b><small>'.h($labels?implode(' · ',$labels):'Просмотр панели').'</small></div>'.
            actionForm('team-remove',hidden('id',$m['user_id']).btn('Отозвать'),'','Отозвать доступ к каналу?').'</div>';
    }
    if (!$members) $main.=emptyText('В команде пока нет участников.');
    $fields=field('Логин Twitch','login','text','maxlength="40"');
    foreach (TEAM_PERMISSIONS as $key=>$label) $fields.='<label class="check"><input type="checkbox" name="permissions[]" value="'.$key.'">'.h($label).'</label>';
    return $main.'<h3>Назначить доступ</h3>'.actionForm('team-add',$fields.btn('Сохранить права',true),'settings-form').'</section>';
}
