<?php
declare(strict_types=1);
require __DIR__.'/../app/panel.php';
function h($v){return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}
function cfg($k){return 'fixture';}
function verifyCatalog(bool $ok): void {if (!$ok) throw new RuntimeException('Catalog contract failed');}
$base=['id'=>123,'duration'=>184,'artist_name'=>'Тест','name'=>'Трек','audio'=>'https://prod-1.storage.jamendo.com/song.mp3'];
verifyCatalog(catalogItem('jamendo',$base)['id']==='123');
foreach (['audio'=>'https://jamendo.com.example.org/test','is_preview'=>true,'duration'=>0,'name'=>'Gameplay'] as $k=>$v)
    verifyCatalog(catalogItem('jamendo',[$k=>$v]+$base)===null);
$deezer=catalogItem('deezer',['id'=>42,'title'=>'Track','artist'=>['name'=>'Artist'],'duration'=>120,'preview'=>'https://example.org/test.mp3']);
verifyCatalog($deezer['audio']==='' && $deezer['artist']==='Artist');
$track=['id'=>1,'url'=>'jamendo:123'];
verifyCatalog(audioTrack($track) && songLabel($track)==='Jamendo' && str_contains(songMedia($track),'?jamendo=123'));
verifyCatalog(!audioTrack(['url'=>'dz:123']));
echo "Additional catalogs OK\n";
$record=['id'=>'c56990a3-4f4f-411a-88a5-506f1d977289','title'=>'Песня','length'=>124000,
    'artist-credit'=>[['name'=>'Дора','joinphrase'=>' и '],['name'=>'Гость']]];
$rows=brainzRows([$record,$record,['id'=>'bad']]);
verifyCatalog(count($rows)===1 && $rows[0]['seconds']===124 && $rows[0]['artist']==='Дора и Гость');
