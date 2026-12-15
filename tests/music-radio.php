<?php
declare(strict_types=1);
require __DIR__.'/../app/panel.php';
class UserError extends RuntimeException {}
function verify(bool $ok,string $case): void {
    if (!$ok) throw new RuntimeException('Failed: '.$case);
}
$profile=mixInput(['artists'=>['Кино'],'extra'=>'кино, C418','genres'=>['rock','bad'],'hours'=>'24']);
verify($profile['artists']===['Кино','C418'] && $profile['genres']===['rock'],'preferences');
try {mixInput(['hours'=>'2']);throw new RuntimeException('Invalid cooldown');} catch (UserError) {}
$now=time();
$items=[
    ['url'=>'one','title'=>'Кино — Песня'],
    ['url'=>'two','title'=>'Artist — Track'],
    ['url'=>'three','title'=>'Artist — Rock','tags'=>'rock'],
    ['url'=>'four','title'=>'Best — Song','chart'=>true],
];
$score=fn($p)=>mixWeights($items,$p,[],[],[],[],$now);
$rank=$score($profile);
verify(mixDraw($rank,true)['url']==='one','first song prioritises artist');
verify($rank['one']['weight']>$rank['three']['weight'] && $rank['three']['weight']>$rank['two']['weight'],'artist and genre');
verify($rank['four']['weight']>$rank['two']['weight'],'chart');
$explore=$score(['style'=>'explore']+$profile);
verify($explore['two']['weight']>$rank['two']['weight'],'discovery');
$recent=[['old',mixIdentity('Кино - Песня (Official Video)'),$now-300],['two','',$now-86400]];
$rank=mixWeights($items,$profile,[],$recent,[],['three'],$now);
verify(!isset($rank['one']) && isset($rank['two']) && !isset($rank['three']),'cooldown, title aliases, hidden');
verify(mixDraw([])===null,'never bypass cooldown');
$played=['url'=>'old','title'=>'Artist — Track','status'=>'played','requester_id'=>33,'created'=>gmdate('Y-m-d H:i:s',$now-200000)];
verify(!mixAffinity([$played],[]),'viewer request is not an endorsement');
verify(mixAffinity([$played],['old'])['Artist']>0,'like a requested track');
$played['status']='skipped';$played['requester_id']=null;
verify(mixAffinity([$played],[])['Artist']<0,'skip');
verify(mixDraw(['one'=>$rank['two']])['url']==='two','single song');
echo "Recommendation ranking OK\n";
$versions=[
    ['url'=>'a','title'=>'Кино — Песня (Cover)'],
    ['url'=>'b','title'=>'Кино — Песня'],
    ['url'=>'c','title'=>'Кино — Песня (Official Video)','originalScore'=>3],
    ['url'=>'d','title'=>'Чужой — Песня','tags'=>'Кино'],
];
$filtered=mixWeights($versions,$profile,[],[],[],[],$now);
verify(!isset($filtered['a']) && !isset($filtered['b']) && isset($filtered['c']),'preferred original and no duplicate');
verify($filtered['d']['match']===0,'search keyword is not an artist credit');
echo "Preferred originals and accurate affinity OK\n";
$skip=[['track0','zero',$now,mixArtistKeys('Дора'),true]];
$normal=$skip;
$normal[0][4]=false;
for ($i=0;$i<=5;$i++) {
    verify(isset(mixResting($skip,$now)['дора'])===($i<5),'five other songs after skipping');
    verify(isset(mixResting($normal,$now)['дора'])===($i<3),'three other songs after completion');
    $skip[]=$normal[]=['song'.$i,'later',$now,['new'.$i],false];
}
verify(!mixResting([['old','old',$now-3700,['дора'],true]],$now),'pause expires after one hour');
verify(mixArtistKeys('Dora - Topic')===mixArtistKeys('Дора'),'channel alias');
verify(mixArtistKeys('Моргенштерн')===mixArtistKeys('MORGENSHTERN'),'Cyrillic alias');
$rotated=mixWeights([
    ['title'=>'Dora — New song','url'=>'same'],
    ['title'=>'Кино feat. Дора — Song','url'=>'duet'],
    ['title'=>'Кино — Song (feat. Dora)','url'=>'featured'],
    ['title'=>'Кино — Другой трек','url'=>'new'],
],$profile,[],[$skip[0]],['same'],[],$now);
verify(array_keys($rotated)===['new'],'skip excludes aliases even for favorites or a featured guest');
verify(!mixWeights([['url'=>'fav','title'=>'Дора — Новый трек']],$profile,[],[$skip[0]],['fav'],[],$now),'no repeat when the pool is empty');
echo "Artist separation, aliases and featured credits OK\n";
$discovery=mixDiscoveries([
    'heard'=>['title'=>'Кино — Песня','heard'=>true],
    'alias'=>['title'=>'Dora — Трек'],
    'fresh'=>['title'=>'Кино — Другая песня'],
],['artists'=>['Дора']],['Кино','Dora']);
verify(array_keys($discovery)===['fresh'],'discoveries avoid selected aliases and prefer unheard songs');
$candidates=[
    ['url'=>'other-version','title'=>'Дора — Зима (Official Video)'],
    ['url'=>'other','title'=>'Dora — Весна'],
    ['url'=>'peer','title'=>'Мэйби Бэйби — Лето'],
];
$before=mixWeights($candidates,$profile,[],[],[],[],$now);
$profile['dislikes']=['original'=>'Дора — Зима'];
$after=mixWeights($candidates,$profile,[],[],[],[],$now);
verify(isset($before['other-version']) && !isset($after['other-version']),'dislike also hides same recording under another URL');
foreach (['other','peer'] as $key) verify(isset($after[$key]) && $after[$key]['weight']<$before[$key]['weight'],'dislike lowers artist and related artist weights');
$profile['dislikes']['second']='Дора — Осень';
verify(!isset(mixWeights($candidates,$profile,[],[],[],[],$now)['other']),'repeated dislikes suppress artist aliases');
