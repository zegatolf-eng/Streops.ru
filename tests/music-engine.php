<?php
declare(strict_types=1);
require __DIR__.'/../app/bootstrap.php';
require ROOT.'/app/panel.php';
function expectWave(bool $ok,string $name): void {
    if (!$ok) throw new RuntimeException($name);
}
expectWave(waveCanonical('Дора — Зима (Official Audio)')===waveCanonical('Dora - Зима'),'alias');
expectWave(waveCanonical('Кино — Зима')!==waveCanonical('Дора — Зима'),'different artists');
foreach ([[5,true,'early'],[10,true,'skip'],[101,true,'late'],[101,false,'half'],[151,false,'most'],[190,false,'complete']] as [$n,$skip,$signal])
    expectWave(waveSignal($n,200,$skip)===$signal,$signal);
expectWave(waveSignal(5,200,true,true)==='none' && waveSignal(0,200,false)==='none','no failure bias');
expectWave(abs(waveDecay(0)-1)<.0001 && waveDecay(180*86400)<.31,'decay');
$t=['title'=>'Кино — Зима','credits'=>waveKeys(['Кино']),'language'=>'ru'];
expectWave(!waveAllows($t,['blocked'=>['Кино']]+WAVE_DEFAULT),'block');
foreach (['ru'=>true,'en'=>false,'unknown'=>false] as $lang=>$ok)
    expectWave(waveAllows(['language'=>$lang]+$t,['language'=>'ru']+WAVE_DEFAULT)===$ok,'language');
$r=['artistId'=>'a','matchScore'=>80,'confidence'=>.5];
$data=['choices'=>[['message'=>['content'=>j(['recommendations'=>[['trackId'=>'ghost']+$r,['trackId'=>'bad','artistId'=>'x']+$r,['trackId'=>'ok']+$r]])]]]];
expectWave(waveValidatedRank($data,['bad'=>['a','b'],'ok'=>['a','k']])==['k'=>40],'verified AI pairs');
$pool=$recent=[];
for ($i=0;$i<80;$i++) {
    $pool['k'.$i]=['credits'=>['a'.($i%10)],'album'=>'album'.($i%13),'score'=>($i%10===0?100:75),'source'=>'artist'];
    $recent[]=['url','k'.$i,1];
}
[$ban]=waveHistoryRules($recent,[],WAVE_DEFAULT,999999);
expectWave(count($ban)===50 && isset($ban['k30']) && !isset($ban['k29']),'recent');
$recent[0][2]=999999-25*3600;$recent[0][6]=true;
expectWave(isset(waveHistoryRules($recent,[],WAVE_DEFAULT,999999)[0]['k0']),'48 hours');
$list=waveDiverse($pool,[],WAVE_DEFAULT,[],[],20);
expectWave(count($list)===20 && max(array_count_values(array_column($list,'album')))<=2,'album');
$credits=[];
foreach ($list as $track) {
    expectWave(!array_intersect(array_slice($credits,-5),$track['credits']),'spacing');
    $credits[]=$track['credits'][0];
}
expectWave(max(array_count_values($credits))<=3,'artist cap');
echo "Wave rules, time decay, identity, AI validation and diversity OK\n";
expectWave(waveCanonical('Кино — Зима (feat. Дора)')===waveCanonical('Кино feat. Дора — Зима'),'guest credits');
expectWave(!waveRegion(['contentDetails'=>['regionRestriction'=>['blocked'=>[cfg('MUSIC_REGION','RU')]]]]),'regional restriction');
$version=['title'=>'Дора — Зима','duration'=>210,'quality'=>30];
$versions=['wrong'=>['duration'=>300]+$version,'low'=>$version,'high'=>['quality'=>98]+$version];
expectWave(array_keys(waveResolve($versions,'Дора','Зима',210))===['high','low'],'duration and trust');
$prev=['updated'=>86400,'items'=>[['name'=>'Дора','track'=>'Зима','rank'=>10]]];
$next=waveChartHistory(['updated'=>172800,'items'=>[['name'=>'Дора','track'=>'Зима','rank'=>3]]],$prev)['items'][0];
expectWave($next['daysInChart']===2 && $next['previousRank']===10 && $next['peakRank']===3,'chart history');
