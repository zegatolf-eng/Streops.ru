<?php
declare(strict_types=1);
require __DIR__.'/../app/bootstrap.php';
require ROOT.'/app/panel.php';

function checkDirectory(bool $value,string $message): void {
    if (!$value) throw new RuntimeException($message);
}
$directory=artistDirectory();
checkDirectory(count($directory)>=700,'Missing directory');
checkDirectory(array_slice(array_column($directory,'name'),0,3)===['Дора','Монеточка','MORGENSHTERN'],'Featured artists');
$names=[];
foreach ($directory as $artist) {
    $id=artistKey($artist['name']);
    checkDirectory(!isset($names[$id]),'Duplicate artist '.$id);
    $names[$id]=true;
    checkDirectory(mb_strlen($artist['name'])<=64 && !str_contains($artist['name'],'://'),'Invalid name');
    $cover='https://is1-ssl.mzstatic.com/image/thumb/'.$artist['photo'].'/300x300bb.jpg';
    checkDirectory(artistCover($cover)===$cover,'Bad image path for '.$id);
    foreach ([$artist['name'],...($artist['aliases']??[])] as $alias) {
        checkDirectory(artistNames($alias)[0]===$artist['name'],'Ambiguous alias '.$alias);
    }
}
foreach ($directory as $artist) {
    foreach ($artist['related']??[] as $related) {
        checkDirectory(isset($names[artistKey($related)]) && $related!==$artist['name'],'Invalid suggestion '.$related);
    }
}
$profile=mixInput(['artists'=>['ДОРА','Моргенштерн','Монеточка'],'extra'=>'Dora, Monetochka, MORGENSHTERN']);
checkDirectory($profile['artists']===['Дора','MORGENSHTERN','Монеточка'],'Aliases are de-duplicated');
$items=[['url'=>'a','title'=>'Моргенштерн — Трек'],['url'=>'b','title'=>'Monetochka — Song'],['url'=>'c','title'=>'DORA — Song']];
foreach(mixWeights($items,$profile,[],[],[],[],time()) as $item) checkDirectory($item['match']===3,'Alias weighting');
checkDirectory(artistNames('toxis')[0]==='Toxi$', 'Latin artist spelling');
checkDirectory(artistNames('mp 3 мяу')[0]==='nyan.mp3', 'Spaced search suggestion');
echo count($directory)." artist cards, related names, aliases and favorites OK\n";
