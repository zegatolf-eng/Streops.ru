<?php
declare(strict_types=1);
function waveAllows(array $t,array $s): bool {
    $l=$t['language']??'unknown';
    if (in_array($s['language'],['ru','en','instrumental'],true) && $l!==$s['language']) return false;
    if ($s['language']==='selected' && ($l==='unknown' || !in_array($l,$s['languages'],true))) return false;
    if ($s['mode']==='ru' && $l!=='ru') return false;
    if ($s['mode']==='foreign' && in_array($l,['ru','unknown','instrumental'])) return false;
    if ($s['clean'] && !empty($t['explicit'])) return false;
    if (!empty($t['remix']) && !$s['remixes']) return false;
    if (array_intersect($t['genres']??[],$s['excluded'])) return false;
    foreach ($s['excluded'] as $term) if (str_contains(' '.mixText($t['title']).' ',' '.mixText($term).' ')) return false;
    return !array_intersect($t['credits'],waveKeys($s['blocked']));
}
function waveAffinity(array $map,array $keys,float $default=.5): float {
    $values=array_intersect_key($map,array_flip($keys));
    return $values?max(0,min(1,.5+max($values)/30)):$default;
}
function waveSimilarity(array $a,array $b): float {
    $g=$a['genres']??[];$other=$b['genres']??[];
    $score=.35*count(array_intersect($g,$other))/max(1,count(array_unique([...$g,...$other])));
    foreach (['mood'=>.15,'language'=>.15,'style'=>.25] as $k=>$w)
        if (!empty($a[$k]) && $a[$k]!=='unknown' && $a[$k]===($b[$k]??null)) $score+=$w;
    if (array_intersect($a['credits']??mixCredits($a),$b['credits']??mixCredits($b))) $score+=.10;
    return $score;
}
function waveRank(array $item,array $ctx): ?array {
    ['settings'=>$s,'taste'=>$v,'now'=>$now]=$ctx;
    $item['credits']=$keys=mixCredits($item);
    $id=$item['key']=waveCanonical($item['title']);
    $chartGenre=$ctx['charts'][$id]['genre']??'';
    if ($chartGenre) $item['genres']=array_unique([...($item['genres']??[]),$chartGenre]);
    if (empty($keys) || !str_contains($id,'|')) return null;
    $url=$item['url'];
    if (!$id || !waveAllows($item,$s) || isset($ctx['ban'][$id]) || isset($ctx['urls'][$url])) return null;
    $liked=isset($ctx['likes'][$id]);
    $known=(bool)array_intersect($keys,$ctx['stars']);
    $peer=(bool)array_intersect($keys,$ctx['peers']);
    $seen=isset($ctx['seen'][$id]);
    $new=!$seen && !$liked;
    $chart=$ctx['charts'][$id]??null;
    $release=(int)($item['release']??0);
    $fresh=$release>0 && $release<=$now && $release>$now-90*86400;
    $m=$s['mode'];
    if (($m==='favorites' && !$liked) || ($m==='discover' && !$new) || ($m==='chart' && !$chart) || ($m==='release' && !$fresh)) return null;
    if ($m==='artist' && !array_intersect($keys,$ctx['radio'])) return null;
    $lang=$item['language']??'unknown';
    $preferred=str_starts_with($s['language'],'prefer-')?substr($s['language'],7):'';
    $language=match(true) {
        $s['language']==='any'=>.6,
        $preferred!==''=>$preferred===$lang?1:.15,
        $lang==='unknown'=>.45,
        default=>waveAffinity($v['language']??[],[$lang],.6)
    };
    $affinity=waveAffinity($v['artists']??[],$keys,.5);
    $artist=$known?min(1,.55+.5*$affinity):($peer?min(1,.52+.7*$affinity):$affinity);
    $genre=waveAffinity($v['genres']??[],$item['genres']??[],empty($v['genres'])?.6:.4);
    $target=['work'=>'calm','gym'=>'energy','calm'=>'calm','energy'=>'energy','romance'=>'romance','sad'=>'sad'][$m]??'';
    $feel=$item['mood']??'unknown';
    $mood=$target?($feel===$target?1:($feel==='unknown'?.38:0)):waveAffinity($v['mood']??[],[$feel],.6);
    if ($target && !$mood) return null;
    $similar=0;
    foreach ($ctx['anchors'] as $anchor) $similar=max($similar,waveSimilarity($item,$anchor));
    $favorite=$liked?1:max($similar,$peer?.76:($known?.72:.47));
    if ($m==='track' && !$peer && $similar<.3 && !array_intersect($keys,$ctx['radio'])) return null;
    $behavior=waveAffinity($v['tracks']??[],[$id],.6);
    $d=match($m){'surprise'=>1,'discover'=>.9,'taste'=>.1,default=>$s['discovery']/100};
    $unfamiliar=$new && !array_intersect($keys,$ctx['familiar']??$ctx['stars']);
    $discovery=$unfamiliar?.5+.5*$d:1-.6*$d;
    $relevant=$known || $peer || $liked || $genre>.65 || $similar>=.35 || $artist>.6;
    $item['opening']=$unfamiliar && ($relevant || $ctx['cold']);
    if ($chart && !$relevant && !$ctx['cold']) return null;
    $trend=$chart?max(.4,1-$chart['rank']/100):0;
    $quality=($item['quality']??30)/100;
    $context=waveAffinity($v['context']??[],$keys,.6);
    $parts=compact('artist','genre','favorite','language','behavior','mood','discovery','quality','context')+['chart'=>$trend,'release'=>(float)$fresh];
    $points=[];
    foreach (WAVE['weights'] as $k=>$w) $points[$k]=round($w*max(0,min(1,$parts[$k])),2);
    $score=array_sum($points);
    $score+=($chart?5*$s['popular']:0)+($fresh?5*$s['fresh']:0);
    $score+=($s['focus']==='artist' && $known || $s['focus']==='similar' && $peer)?4:0;
    $score-=min(15,($v['skips'][$id]??0)*5)+($seen?3:0)+(!$keys?5:0);
    $score-=min(5,abs(($item['duration']??210)-$v['duration'])/65);
    $score-=min(15,4*count(array_intersect($ctx['negativeArtists'],$keys)));
    $score-=min(16,max(0,.5-$affinity)*32);
    $points['adjustments']=round($score-array_sum($points),2);
    $points['ai']=isset($ctx['ai'][$id])?min(4,$ctx['ai'][$id]/25):0;
    $score+=$points['ai'];
    $item['points']=$points;
    $score=max(0,min(100,round($score,2)));
    if ($score<WAVE['explore'] || ($m==='taste' && $score<WAVE['minimum'])) return null;
    $source=match(true){$liked=>'favorite',$fresh=>'release',$chart!==null=>'chart',$known=>'artist',$peer=>'similar',$similar>=.3=>'like',default=>'explore'};
    $item['why']=match($source){
        'favorite'=>'Из избранного','release'=>'Недавний релиз','chart'=>'В чарте Apple · '.strtoupper($chart['region']),
        'artist'=>'Любимый исполнитель','similar'=>'Похожий исполнитель','like'=>'Похоже на выбранные песни',
        default=>$genre>.65?'В любимом жанре':($new?'Знакомство с новой музыкой':'Из истории прослушиваний')};
    return $item+['score'=>$score,'source'=>$source,'heard'=>!$new,'chart'=>(bool)$chart,'match'=>$known?3:($liked?2:1),'weight'=>$score];
}
