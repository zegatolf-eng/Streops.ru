<?php
declare(strict_types=1);

function gameRequest(string $text): bool {
    return (bool)preg_match('~(?<![\pL\pN])(?:игр[аы]|из игры|саундтрек\w*|game|ost|soundtrack|gta\d*|гта\d*|grand theft auto|minecraft|майнкрафт|undertale|андертейл|dota\d*|дота\d*|cs2|cs:go|counter[- ]strike|cyberpunk|киберпанк|the witcher|ведьмак|skyrim|скайрим|terraria|террария|doom|elden ring|dark souls|hollow knight|god of war|rdr2?|red dead redemption|genshin impact|геншин|roblox|роблокс|valorant|fortnite|фортнайт|league of legends|half[- ]life|portal 2|stalker|сталкер|atomic heart|silent hill|hades|baldur.s gate|the last of us|world of warcraft|far cry|need for speed|deltarune|zelda|battlefield|call of duty|detroit become human|disco elysium|hotline miami|payday|warframe|tarkov)(?![\pL\pN])~iu',$text);
}
function songSearchText(string $query): string {
    if (preg_match('~(?<!\pL)(ost|soundtrack|саундтрек\w*|sound theme)(?!\pL)~iu',$query)) return $query;
    return $query.(gameRequest($query)?' OST soundtrack':' music');
}
function nonSong(string $text): bool {
    return (bool)preg_match('~(?<![\pL\pN])(?:game[ -]?play|walk[ -]?through|playthrough|let[\x{2019}\x27]?s[ -]?play|speedrun|no commentary|tutorial|guide|reaction|review|interview|podcast|trailer|teaser|cutscene|highlights|funny moments|full game|stream|livestream|vlog|unboxing|episode|shorts|meme|prank|audiobook|asmr|г[еэ]йм[ -]?пл[еэ]й\w*|прохожд\w*|летсплей\w*|стрим\w*|спидран\w*|трейлер\w*|тизер\w*|обзор\w*|нарезк\w*|прикол\w*|реакци\w*|подкаст\w*|интервью|аудиокниг\w*|гайд\w*|обучени\w*|как пройти|розыгрыш\w*|пранк\w*|мемы|блог|новости|распаковка|без комментариев)(?![\pL\pN])~iu',$text);
}
// Negative means reject, zero means human review, positive scores rank candidates.
function musicScore(array $meta,string $query=''): int {
    $title=$meta['title']??'';
    $desc=mb_substr($meta['description']??'',0,700);
    $tags=implode(' ',array_slice($meta['tags']??[],0,24));
    $genre=$meta['genre']??'';
    $channel=$meta['channelTitle']??'';
    if (!$title || nonSong($title.' '.$genre) || nonSong(mb_substr($desc,0,180)) ||
        ($meta['liveBroadcastContent']??'none')!=='none') return -1;
    $ost='~(?<!\pL)(?:ost|soundtrack\w*|score|theme|bgm|саундтрек\w*|главная тема|музыка из)(?!\pL)~iu';
    $music='~(?<!\pL)(?:music|song|audio|official video|lyrics?|remix|cover|instrumental|track|single|album|visuali[sz]er|музык\w*|песн\w*|трек\w*|ремикс\w*|кавер\w*|клип\w*|инструментал\w*)(?!\pL)~iu';
    $theme=preg_match($ost,$title);
    $topic=preg_match('~ - Topic$~i',$channel) || preg_match('~^Provided to YouTube by ~i',$desc);
    $category=(string)($meta['categoryId']??'')==='10';
    $genreMusic=preg_match('~\b(pop|rock|rap|hip hop|house|electronic|dance|metal|indie|jazz|classical|ambient|techno|phonk|trance|drum & bass|dubstep|r&b|lofi|piano)\b~iu',$genre);
    if (!$topic && !$theme && isset($meta['categoryId']) && !$category) return 0;
    $score=7*$theme+4*preg_match($music,$title)+5*$category+6*$topic+5*$genreMusic+
        2*preg_match($ost,$desc.' '.$tags)+preg_match($music,$desc.' '.$tags);
    if (gameRequest($query) && !$theme && !$topic && !preg_match($ost,$desc.' '.$tags.' '.$genre)) return 0;
    if ((string)($meta['categoryId']??'')==='20' && !$theme && !$topic) return 0;
    return $score>=4?$score:0;
}
function youtubeMusicEligible(array $item,?array $limits): bool {
    if (empty($item['status']['embeddable']) || ($item['status']['privacyStatus']??'public')==='private' ||
        isset($item['contentDetails']['contentRating']['ytRating']) || empty($item['contentDetails']['duration'])) return false;
    try { $d=new DateInterval($item['contentDetails']['duration']); } catch (Throwable) {return false;}
    $seconds=$d->d*86400+$d->h*3600+$d->i*60+$d->s;
    return $seconds>0 && !$d->y && !$d->m && (!$limits ||
        ($seconds<=$limits['minutes']*60 && (int)($item['statistics']['viewCount']??0)>=$limits['views']));
}
function youtubeCandidates(array $ids,string $key,string $query,?array $limits): ?array {
    [$status,$body]=songLookup('https://www.googleapis.com/youtube/v3/videos',[
        'part'=>'snippet,contentDetails,statistics,status','id'=>implode(',',$ids),'key'=>$key,
    ]);
    if ($status!==200) throw new UserError('YouTube не подтвердил метаданные. Проверьте ключ и квоту API.');
    $best=null; $high=0;
    foreach ($body['items']??[] as $item) {
        $id=$item['id']??'';
        if (!in_array($id,$ids,true) || !youtubeMusicEligible($item,$limits)) continue;
        $meta=$item['snippet']??[];
        $score=musicScore($meta,$query);
        if ($score<=0 || empty($item['contentDetails']['duration'])) continue;
        // Prefer the provider's relevance order among credible songs.
        $score+=max(0,10-array_search($id,$ids,true));
        if ($score<=$high) continue;
        $best=['https://www.youtube.com/watch?v='.$id,$id,mb_substr($meta['title'],0,160)];
        $high=$score;
    }
    return $best;
}
