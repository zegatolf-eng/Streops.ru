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
