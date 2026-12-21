<?php
declare(strict_types=1);
const SERVICE_FIELDS=[
 'ai'=>['Музыкальные рекомендации','AI'],
 'da'=>['DonationAlerts','DA_CLIENT_SECRET'],
 'youtube'=>['YouTube','YOUTUBE_API_KEY'],
 'jamendo'=>['Jamendo','JAMENDO_CLIENT_ID'],
 'telegram'=>['Telegram','TELEGRAM_BOT_TOKEN'],
 'discord'=>['Discord','DISCORD_BOT_TOKEN'],
 'faceit'=>['FACEIT','FACEIT_API_KEY']
];
function serviceConfig():array {
    if(isset($GLOBALS['opsState']))return $GLOBALS['opsState']['services']??[];
    $path=ROOT.'/var/site-control.json';
    if(!is_file($path))return [];
    return data(file_get_contents($path))['services']??[];
}
function serviceValue(string $key,string $default):string {
    foreach(SERVICE_FIELDS as $id=>[$label,$field]){
        if($key!==$field && !($key==='DA_CLIENT_ID'&&$id==='da') && !($key==='YOUTUBE_DATA_API_KEY'&&$id==='youtube'))continue;
        $v=serviceConfig()[$id]??null;
        if($v===null)return $default;
        if(empty($v['secret']))return '';
        if($key==='DA_CLIENT_ID')return $v['client'];
        return unseal($v['secret']);
    }
    return $default;
}
function platformAI():array {
    $v=serviceConfig()['ai']??null;
    if($v===null){
        $key=trim(cfg('OCTAVAPI_KEY'));
        return $key===''?[]:['provider'=>'octav','folder'=>'','token'=>$key];
    }
    if(empty($v['secret']))return [];
    return ['provider'=>$v['provider'],'folder'=>$v['folder'],'token'=>unseal($v['secret'])];
}
function saveService(array $s):never {
    if(!opsOwner(user()) || !mixAiSecure() || empty($s['seed']))throw new UserError('Настройте подтверждение в разделе доступа к сайту.');
    $id=post('service');
    if(!isset(SERVICE_FIELDS[$id]))throw new UserError('Выберите сервис.');
    $remove=post('remove')==='yes';
    $value=[];
    if(!$remove){
        $key=post('secret');
        if(!preg_match('/^[!-~]{12,512}$/D',$key) && !($id==='jamendo'&&preg_match('/^[a-zA-Z0-9]{6,80}$/D',$key)))throw new UserError('Проверьте формат ключа.');
        $value=['secret'=>seal($key)];
        if($id==='ai'){
            $provider=post('provider');
            $folder=$provider==='yandex'?post('folder'):'';
            $valid=match($provider){
                'openai'=>preg_match('/^sk-(?!octava)[a-zA-Z0-9_-]{16,500}$/D',$key),
                'octav'=>preg_match('/^sk-(?!proj-|ant-)[a-zA-Z0-9_=-]{16,500}$/D',$key),
                'yandex'=>preg_match('/^(?!sk-)[a-zA-Z0-9_=-]{20,500}$/D',$key)&&preg_match('/^[a-z0-9]{10,64}$/D',$folder),
                default=>false
            };
            if(!$valid)throw new UserError('Проверьте сервис, ключ и ID каталога.');
            $value+=compact('provider','folder');
        }
        if($id==='da'){
            if(!preg_match('/^[1-9][0-9]{0,15}$/D',post('client')))throw new UserError('Укажите Client ID DonationAlerts.');
            $value['client']=post('client');
        }
    }elseif(post('confirm')!=='yes')throw new UserError('Подтвердите отключение сервиса.');
    $step=totpMatch(unseal($s['seed']),post('code'));
    if(!$step || $step<=$s['step'])throw new UserError('Введите новый код подтверждения.');
    $s['services'][$id]=$value;
    $s['step']=$step;
    $s['version']++;
    $s['audit'][]=['at'=>now(),'action'=>SERVICE_FIELDS[$id][0].($remove?' · отключено':' · обновлены настройки'),'actor'=>OPS_OWNER];
    $s['audit']=array_slice($s['audit'],-100);
    opsSave($s);
    $_SESSION['ops_saved']=true;
    go('/admin?view=services');
}
function servicesAdmin(array $s):never {
    $stamp=ROOT.'/var/worker-complete';
    $body='<section><h2>Платформа</h2><p>Twitch · '.(twitchReady()?'настроен':'проверьте конфигурацию').'</p><p>Почта · '.(mailReady()?'SMTP настроен':'нет настроек').'</p><p>Последняя обработка задач · '.(is_file($stamp)?gmdate('d.m H:i',filemtime($stamp)).' UTC':'нет данных').'</p><p>Писем в очереди · '.(int)row('SELECT COUNT(*) n FROM mail_queue')['n'].'</p></section>';
    $body.='<section><h2>Общие ключи</h2><p>Действуют для всех каналов. Сохранение проверяет формат. Оплата запросов идёт с вашего аккаунта провайдера. Значения ключей после сохранения скрыты.</p>';
    if(empty($s['seed']))$body.='<a href="/admin?view=site">Сначала настройте 2FA</a>';
    foreach(SERVICE_FIELDS as $id=>[$name,$field]){
        $active=$id==='ai'?(bool)platformAI():(bool)cfg($field);
        $body.='<details class="svc"><summary>'.h($name).'<small>'.($active?'Настроено':'Не настроено').'</small></summary>';
        if(!empty($s['seed'])){
            $body.='<form class="operation" action="/admin" method="post" autocomplete="off">'.csrf().hidden('op','service').hidden('service',$id).hidden('version',(string)$s['version']);
            if($id==='ai'){
                $body.='<label>Провайдер<select name="provider">';
                foreach(MIX_AI_PROVIDERS as $v=>$label)$body.='<option value="'.$v.'"'.(($active&&platformAI()['provider']===$v)?' selected':'').'>'.$label.'</option>';
                $body.='</select></label><label>ID каталога для YandexGPT<input name="folder"></label><p>Лимиты по каналам доступны в разделе «Пользователи».</p>';
            }
            if($id==='da')$body.='<p>Адрес возврата для приложения</p><code>'.h(daCallback()).'</code><label>Client ID<input name="client" inputmode="numeric"></label>';
            $body.='<label>'.($id==='da'?'Client Secret':($id==='jamendo'?'Client ID':'Новый ключ')).'<input type="password" maxlength="512" name="secret" autocomplete="new-password"></label><label>Код из приложения<input name="code" required inputmode="numeric" pattern="[0-9]{6}" autocomplete="one-time-code"></label>'.btn('Сохранить',true);
            if($active)$body.='<label><input type="checkbox" name="confirm" value="yes"> Подтверждаю отключение для всех каналов</label><button class="button" name="remove" value="yes">Отключить и удалить ключ</button>';
            $body.='</form>';
        }
        $body.='</details>';
    }
    adminRender('lock','Сервисы и ключи',$body.'</section>');
}
