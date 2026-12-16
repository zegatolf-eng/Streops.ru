<?php
declare(strict_types=1);
const WAVE=[
 'version'=>3,'retain'=>6,'repeatArtist'=>9,'peerFloor'=>55,'size'=>15,'pool'=>200,'refill'=>5,'minimum'=>60,'explore'=>45,'discovery'=>35,
 'recent'=>50,'hours'=>24,'favorite'=>12,'new'=>48,'gap'=>5,'artistCap'=>3,'albumCap'=>2,
 'minSeconds'=>60,'strictSeconds'=>90,'maxSeconds'=>720,'extended'=>1200,'chartTTL'=>172800,
 'events'=>500,'halfLives'=>[180,30,7],'blend'=>[.6,.3,.1],'diversity'=>.20,
 'actions'=>['artist'=>15,'favorite'=>12,'like'=>10,'play'=>7,'repeat'=>6,'playlist'=>6,'complete'=>5,'most'=>3,'half'=>1,'late'=>0,'skip'=>-3,'early'=>-5,'again'=>-12,'dislike'=>-30],
 'weights'=>['artist'=>18,'genre'=>18,'favorite'=>15,'language'=>12,'behavior'=>10,'mood'=>8,'discovery'=>6,'chart'=>4,'release'=>3,'quality'=>4,'context'=>2],
 'sources'=>['artist'=>20,'similar'=>25,'like'=>20,'chart'=>10,'release'=>10,'favorite'=>10,'explore'=>5],
];
const WAVE_MODES=['personal'=>'Моя волна','taste'=>'По моему вкусу','discover'=>'Новая музыка','favorites'=>'Любимые песни','ru'=>'Русская волна','foreign'=>'Зарубежная волна','chart'=>'Сейчас популярно','release'=>'Новинки','artist'=>'Радио исполнителя','track'=>'Радио композиции','calm'=>'Спокойная музыка','energy'=>'Энергичная музыка','romance'=>'Романтическая музыка','sad'=>'Грустная музыка','work'=>'Для работы','gym'=>'Для тренировок','surprise'=>'Удиви меня'];
const WAVE_LANG=['auto'=>'Автоматически','any'=>'Любые','prefer-ru'=>'Больше русской','ru'=>'Только русский','prefer-en'=>'Больше английской','en'=>'Только английский','selected'=>'Выбранные языки','instrumental'=>'Инструментальная'];
const WAVE_DEFAULT=['mode'=>'personal','language'=>'auto','languages'=>[],'blocked'=>[],'excluded'=>[],'discovery'=>35,'popular'=>0,'fresh'=>0,'favoriteHours'=>12,'seed'=>'','clean'=>false,'remixes'=>false,'focus'=>'balanced'];
function waveSettings(array $input): array {
    $s=WAVE_DEFAULT;
    foreach ($input as $value) if (!is_scalar($value)) throw new UserError('Проверьте настройки волны.');
    foreach (['mode'=>WAVE_MODES,'language'=>WAVE_LANG] as $k=>$options) {
        if (isset($input[$k]) && !isset($options[$input[$k]])) throw new UserError('Неизвестный режим.');
        $s[$k]=$input[$k]??$s[$k];
    }
    foreach (['languages','blocked','excluded'] as $k) {
        $s[$k]=array_values(array_unique(array_filter(array_map('trim',preg_split('/[,;\n]/u',mb_substr((string)($input[$k]??''),0,1600))))));
        if ($k!=='blocked') $s[$k]=array_map('mb_strtolower',$s[$k]);
    }
    foreach ($s['languages'] as $code) if (!preg_match('/^(?:[a-z]{2,3}|instrumental)$/D',$code)) throw new UserError('Проверьте коды языков.');
    if ($s['language']==='selected' && !$s['languages']) throw new UserError('Укажите коды языков, например ru, en.');
    $s['seed']=mb_substr(trim($input['seed']??''),0,120);
    if (in_array($s['mode'],['artist','track']) && !$s['seed']) throw new UserError('Для радио укажите исполнителя или песню.');
    if (preg_match('~://|[<>]~',$s['seed'])) throw new UserError('Введите название без ссылки.');
    foreach (['popular','fresh'] as $key) $s[$key]=max(-1,min(1,(int)($input[$key]??0)));
    $s['discovery']=max(0,min(100,(int)($input['discovery']??WAVE['discovery'])));
    $s['favoriteHours']=max(12,min(168,(int)($input['favoriteHours']??12)));
    foreach (['clean','remixes'] as $key) $s[$key]=!empty($input[$key]);
    if (in_array($input['focus']??'',['artist','similar'],true)) $s['focus']=$input['focus'];
    return $s;
}
