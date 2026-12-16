<?php
declare(strict_types=1);
require __DIR__.'/../app/panel.php';
function ensureYt(bool $ok): void {if (!$ok) throw new Exception('YouTube contract');}
$id='aBc_123-45X';
foreach (['yt:'.$id,'https://youtu.be/'.$id.'?si=123','https://music.youtube.com/watch?v='.$id,'https://youtube.com/shorts/'.$id] as $input)
    ensureYt(ytId($input)===$id);
ensureYt(ytId('https://youtube.com.example.org/watch?v='.$id)==='');
$row=['id'=>$id,'snippet'=>['categoryId'=>'10','title'=>'Песня','channelTitle'=>'Группа - Topic'],
      'status'=>['embeddable'=>true],'contentDetails'=>['duration'=>'PT3M12S']];
$track=ytRows([$row])['yt:'.$id];
ensureYt($track['duration']===192 && $track['title']==='Группа — Песня' && mixSource($track['url'])==='youtube');
foreach ([['snippet'=>['categoryId'=>'20']],['status'=>['embeddable'=>false]],['contentDetails'=>['duration'=>'PT0S']]] as $change)
    ensureYt(!ytRows(array_replace_recursive($row,$change)));
echo "YouTube links, music filters and duration OK\n";
foreach (['Группа — Песня (кавер)','Песня • перепевка','Song (AI Cover)','Artist - Ночь [Slowed + Reverb]','Песня (ремикс)','Song — Karaoke','Song (sped up)'] as $name) {
    ensureYt(!ytRows([array_replace_recursive($row,['snippet'=>['title'=>$name]])]));
}
ensureYt(!ytRows([array_replace_recursive($row,['snippet'=>['description'=>'My cover of a famous song']])]));
ensureYt(!alternateRecording('Uncovered','Official Music','Album cover art by N'));
ensureYt($track['originalScore']===3);
echo "Alternate recordings filtered and Topic marked OK\n";
function studioCheck(array $change,bool $allowed=false): void {
    global $row;
    if ((bool)ytRows([array_replace_recursive($row,$change)])!==$allowed)
        throw new Exception('Unexpected filter result '.json_encode($change,JSON_UNESCAPED_UNICODE));
}
$wide=['player'=>['embedWidth'=>'640','embedHeight'=>'360']];
foreach ([1,15,20,30,59] as $n) studioCheck($wide+['contentDetails'=>['duration'=>"PT{$n}S"]]);
foreach (['PT1M','PT2M45S','PT3M'] as $duration) {
    $short=['contentDetails'=>compact('duration')];
    studioCheck($short);
    studioCheck($short+['player'=>['embedWidth'=>400,'embedHeight'=>400]]);
    studioCheck($short+['player'=>['embedWidth'=>360,'embedHeight'=>640]]);
    studioCheck($short+$wide,true);
}
studioCheck(['contentDetails'=>['duration'=>'PT3M1S']],true);
foreach (['Песня (Live)','Запись с концерта','Song — Live at Wembley','Song | Unplugged','Live Session','Трек • Лайв','Трек (живой звук)','Песня #Shorts','Песня #шортс','Track (snippet)'] as $title)
    studioCheck(['snippet'=>compact('title')]);
foreach (['Записано на концерте в Москве','Recorded live at Glastonbury','Live in London 2025','Концертная версия','фрагмент с концерта','Премьера #YouTubeShorts','Новая песня #live','Снято на концерте'] as $description)
    studioCheck(['snippet'=>compact('description')]);
studioCheck(['snippet'=>['tags'=>['music','shorts']]]);
studioCheck(['snippet'=>['liveBroadcastContent'=>'upcoming']]);
studioCheck(['liveStreamingDetails'=>['actualEndTime'=>'2025-11-01']]);
studioCheck(['snippet'=>['title'=>'Live Forever','description'=>'Билеты на концерты группы. Tour dates and concert tickets https://example.org/live']],true);
studioCheck(['snippet'=>['title'=>'Long Live the King','description'=>'Provided to YouTube by Label']],true);
echo "Studio filter boundaries, live markers, tags and ticket links OK\n";
