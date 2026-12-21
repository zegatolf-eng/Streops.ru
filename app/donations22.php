<?php
declare(strict_types=1);
function daCallback():string {return appUrl().'/oauth/donationalerts/callback';}
function daReady():bool {return cfg('DA_CLIENT_ID')!=='' && cfg('DA_CLIENT_SECRET')!=='' && mixAiSecure();}
function daExchange(array $args):array {
    if(!daReady())throw new UserError('DonationAlerts временно недоступен.');
    [$status,$result]=twitchHttp('https://www.donationalerts.com/oauth/token','POST',['Accept: application/json','Content-Type: application/x-www-form-urlencoded'],http_build_query($args+[
       'client_id'=>cfg('DA_CLIENT_ID'),'client_secret'=>cfg('DA_CLIENT_SECRET'),'scope'=>'oauth-donation-index'
    ]));
    if($status!==200 || empty($result['access_token']) || empty($result['refresh_token']))throw new UserError('Повторите подключение DonationAlerts.');
    return ['access'=>$result['access_token'],'refresh'=>$result['refresh_token'],'expires'=>time()+(int)($result['expires_in']??3600)];
}
function daPage(array $t,int $page=1):array {
    [$status,$result]=twitchHttp('https://www.donationalerts.com/api/v1/alerts/donations?page='.$page,'GET',['Accept: application/json','Authorization: Bearer '.$t['access']]);
    if($status!==200 || !is_array($result['data']??null))throw new UserError('Не удалось получить донаты.',(int)$status);
    return $result;
}
function daAction(array $ch,string $action):never {
    requirePermission($ch,'owner');
    if($action==='da-disconnect'){
        unset($_SESSION['da']);
        setPref($ch,'donation-alerts',[]);
        flash('DonationAlerts отключён. История сохранена.');
        go('/panel/settings?tab=integrations');
    }
    if(!daReady())throw new UserError('DonationAlerts временно недоступен.');
    $_SESSION['da']=[token(),time()+600,$ch['id'],$_SESSION['sid'],cfg('DA_CLIENT_ID')];
    go('https://www.donationalerts.com/oauth/authorize?'.http_build_query(['client_id'=>cfg('DA_CLIENT_ID'),'redirect_uri'=>daCallback(),'response_type'=>'code','scope'=>'oauth-donation-index','state'=>$_SESSION['da'][0]]));
}
function daFinish(array $ch):never {
    requirePermission($ch,'owner');
    [$state,$exp,$id,$sid,$app]=array_pad($_SESSION['da']??[],5,null);
    if(!$state || !hash_equals($state,query('state')) || $exp<=time() || $id!==$ch['id'] || $sid!==$_SESSION['sid'] || $app!==cfg('DA_CLIENT_ID'))throw new UserError('Ссылка DonationAlerts устарела. Начните подключение заново.');
    unset($_SESSION['da']);
    if(!query('code'))throw new UserError('Подключение DonationAlerts отменено.');
    try{
        $t=daExchange(['grant_type'=>'authorization_code','redirect_uri'=>daCallback(),'code'=>query('code')]);
        $list=daPage($t);
    }catch(Throwable){throw new UserError('Не удалось подключить DonationAlerts. Проверьте разрешение на чтение донатов.');}
    $ids=array_map('intval',array_column($list['data'],'id'));
    atomic(function()use($ch,$t,$app,$sid,$ids){
        if(!row('SELECT c.id FROM channels c JOIN sessions s ON s.user_id=c.owner_id WHERE s.id=? AND c.id=? FOR UPDATE',[$sid,$ch['id']]))throw new UserError('Войдите заново.');
        setPref($ch,'donation-alerts',['secret'=>seal(j($t)),'client'=>$app,'cursor'=>max([0,...$ids]),'checked'=>time()]);
    });
    flash('DonationAlerts подключён. Новые донаты будут видны в событиях.');
    go('/panel/settings?tab=integrations');
}
function daSave(array $ch,array $old,array $next,array $items=[]):bool {
    return atomic(function()use($ch,$old,$next,$items){
        $p=row("SELECT value FROM preferences WHERE channel_id=? AND name='donation-alerts' FOR UPDATE",[$ch['id']]);
        if(!$p || data($p['value'])!=$old)return false;
        ksort($items,SORT_NUMERIC);
        foreach($items as $item){
            $id=(int)($item['id']??0);
            if($id<=$old['cursor'] || !is_numeric($item['amount']??null) || !preg_match('/^[A-Z]{3}$/D',$item['currency']??''))continue;
            $name=mb_substr(trim((string)($item['username']??'')),0,80)?:'Аноним';
            $text=mb_substr((string)($item['message']??''),0,400);
            $payload=['amount'=>(string)$item['amount'],'currency'=>$item['currency'],'title'=>$item['amount'].' '.$item['currency'].($text!==''?' · '.$text:''),'sent'=>$item['created_at']??null];
            sql("INSERT INTO events(channel_id,kind,provider_id,actor,data) VALUES (?,'da.donation',?,?,?) ON DUPLICATE KEY UPDATE id=id",[$ch['id'],'da:'.$id,$name,j($payload)]);
        }
        setPref($ch,'donation-alerts',$next);
        return true;
    });
}
function daPoll(array $ch,array $s):void {
    if($s['client']!==cfg('DA_CLIENT_ID'))throw new UserError('Reconnect',401);
    $t=data(unseal($s['secret']));
    if($t['expires']<time()+120 || !empty($s['refresh'])){
        $t=daExchange(['grant_type'=>'refresh_token','refresh_token'=>$t['refresh']]);
        $next=array_replace($s,['secret'=>seal(j($t)),'refresh'=>false]);
        if(!daSave($ch,$s,$next))return;
        $s=$next;
    }
    try{
        $page=$s['page']??1;
        $batch=daPage($t,$page);
        $items=[];$done=$page>=($batch['meta']['last_page']??1);
        foreach($batch['data'] as $item){
            if((int)$item['id']<=$s['cursor']){$done=true;continue;}
            $items[(int)$item['id']]=$item;
        }
        $top=max([$s['top']??$s['cursor'],...array_keys($items)]);
        $next=array_replace($s,['checked'=>time(),'error'=>false,'page'=>$done?1:$page+1,'top'=>$top,'cursor'=>$done?$top:$s['cursor']]);
        daSave($ch,$s,$next,$items);
    }catch(Throwable $e){
        daSave($ch,$s,array_replace($s,['checked'=>time(),'error'=>true,'refresh'=>$e->getCode()===401]));
    }
}
function daWorker(float $deadline):void {
    if(!daReady())return;
    $rows=sql("SELECT channel_id id,value FROM preferences WHERE name='donation-alerts' AND JSON_EXTRACT(value,'$.secret') IS NOT NULL ORDER BY CAST(JSON_UNQUOTE(JSON_EXTRACT(value,'$.checked')) AS UNSIGNED) LIMIT 30")->fetchAll();
    foreach($rows as $ch){
        if(microtime(true)>$deadline-7)return;
        $s=data($ch['value']);
        if(($s['checked']??0)>time()-45 || !empty(pref($ch,'owner-policy')['blocked']))continue;
        try{daPoll($ch,$s);}catch(Throwable){daSave($ch,$s,array_replace($s,['error'=>true,'checked'=>time()]));}
    }
}
function daCard(array $ch):string {
    $s=pref($ch,'donation-alerts');
    $info=!daReady()?'Подключение пока недоступно':(!$s?'Показывать новые донаты в ленте событий':(!empty($s['error'])?'Не удалось обновить донаты. Проверьте подключение.':'Подключено · проверено '.gmdate('d.m H:i',$s['checked']).' UTC'));
    return '<div class="event-row"><div><b>DonationAlerts</b><small>'.h($info).'</small></div><div class="actions">'.(daReady()?actionForm('da-connect',btn($s?'Переподключить':'Подключить')):'').($s?actionForm('da-disconnect',btn('Отключить'),'','Остановить получение донатов?'):'').'</div></div>';
}
