<?php
declare(strict_types=1);
function waveChartHistory(array $latest,array $old): array {
    $prev=[];
    foreach ($old['items']??[] as $row) $prev[waveCanonical($row['name'].' — '.$row['track'])]=$row;
    foreach ($latest['items'] as &$row) {
        $id=waveCanonical($row['name'].' — '.$row['track']);
        $last=$prev[$id]??[];
        $row['previousRank']=$last['rank']??null;
        $row['peakRank']=min($last['peakRank']??$last['rank']??999,$row['rank']);
        $row['daysInChart']=($last['daysInChart']??($last?1:0))+(int)(!$last || gmdate('Ymd',$latest['updated'])!==gmdate('Ymd',$old['updated']??0));
    }
    return $latest;
}
function waveCharts(int $now): array {
    $byId=[];
    foreach (artistCharts() as $region=>$chart) {
        if ($chart['updated']>$now+3600 || $chart['updated']<$now-WAVE['chartTTL']) continue;
        foreach ($chart['items'] as $row) {
            $id=waveCanonical($row['name'].' — '.$row['track']);
            $row['genre']=waveGenre($row['genre']??'');
            $byId[$id]??=$row+['source'=>'Apple','region'=>$region,'updated'=>$chart['updated']];
        }
    }
    return $byId;
}
