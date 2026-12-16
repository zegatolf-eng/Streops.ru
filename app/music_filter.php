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

// Metadata signals only. A missing label is not proof of an original recording.
function alternateRecording(string $title,string $channel='',string $description=''): bool {
    $line=html_entity_decode($title.' '.$channel,ENT_QUOTES|ENT_HTML5,'UTF-8');
    $variants='covers?|aicover|covered by|coverversion|tribute(?: band)?|re-?recorded|karaoke|nightcore|slowed|sped[ -]?up|speed[ -]?up|remix(?:es)?|mash[ -]?up|кавер(?:ы|ом|ная|версия|группа)?|перепев(?:ка|ки|ы)?|перепел[аи]?|перепо[её]т|караоке|трибьют|ремикс(?:ы)?|м[эе]шап|нейрокавер|пародия';
    if (preg_match('~(?<![\pL\pN])(?:'.$variants.')(?![\pL\pN])~iu',$line)) return true;
    return (bool)preg_match('~(?:^|[\s#])(?:cover by|originally performed by|my cover of|ai cover|кавер на|кавер от|перепевка песни|каверверсия|aicover)\b~iu',mb_substr($description,0,450));
}

// YouTube does not expose an isShort flag. Ask for the embed dimensions and
// only accept short recordings when the API confirms a landscape player.
function ytStudioRecording(array $video,int $seconds): bool {
    if ($seconds<60 || isset($video['liveStreamingDetails'])) return false;
    $s=$video['snippet']??[];
    if (($s['liveBroadcastContent']??'none')!=='none') return false;
    if ($seconds<=180) {
        $width=(int)($video['player']['embedWidth']??0);
        $height=(int)($video['player']['embedHeight']??0);
        if ($height<=0 || $width<=$height) return false;
    }
    $clean=static function(string $value): string {
        $value=html_entity_decode($value,ENT_QUOTES|ENT_HTML5,'UTF-8');
        $value=preg_replace('~https?://\S+~iu',' ',$value);
        return mb_strtolower(preg_replace('/[\p{Cf}]/u','',$value));
    };
    $title=$clean($s['title']??'');
    $desc=$clean($s['description']??'');
    $tags=$clean(implode("\n",$s['tags']??[]));
    $all=$title."\n".$tags."\n".$desc;
    if (preg_match('~#(?:youtube[ _-]?)?shorts?\b|#(?:шортс|ютубшортс|reels|tiktok)\b~u',$all)) return false;
    if (preg_match('~(?<![\pL\pN])(?:shorts?|youtube[ _-]?shorts|шортс\w*|reels?|snippet|preview|trailer|teaser|отрывок|фрагмент|сниппет|тизер|превью|концерт\w*|лайв\w*|живой звук|живое исполнение|акустический сет|concert\w*|unplugged|live[ -]?(?:session|version|performance|concert|recording|show|stream)|tiny desk|live (?:at|from|on stage)\b|live in [\pL-]+ \d{4})(?![\pL\pN])~u',$title)) return false;
    if (preg_match('~(?:^|[\[(|–—:/-])\s*live\s*(?:in\s+|[\])!.,:–—-]|$)|\blive\s*(?:\d{4})?\s*$~u',$title)) return false;
    if (preg_match('~^(?:#?(?:shorts?|youtubeshorts|шортс|live|concert|концерт|лайв|live performance|live session|unplugged|живой звук|сниппет))$~mu',$tags)) return false;
    if (preg_match('~(?:^|[\[(|–—:/-])\s*(?:live (?:in|at|from)\b|концерт(?:ная запись|ная версия)?\s*(?:$|[\])]))|#(?:live|concert|концерт|лайв)\b~mu',$desc)) return false;
    // Tour dates and ticket links are common even under official studio releases.
    return !preg_match('~\b(?:recorded (?:and filmed )?live|filmed live|performed live|live (?:at|from|performance|session|version|recording)|in concert|concert footage|full concert|live in [\pL-]+ \d{4}|live on stage|запись выступления|записан[ао]? вживую|запис(?:ь|ано|ан[ао]?) (?:с |на )?концерт\w*|снято на концерт\w*|концертн\w+ (?:запись|версия|исполнение)|жив(?:ой звук|ое исполнение|ая запись)|выступление на (?:фестивале|концерте)|фрагмент (?:из |с )?концерт\w*|отрывок (?:из |с )?(?:песни|трека|концерта)|full (?:song|track) (?:in|on) (?:bio|my channel)|полная версия в профиле)\b|#(?:liveperformance|livesession|концертнаяверсия)\b~u',$desc);
}
