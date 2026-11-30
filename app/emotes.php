<?php
declare(strict_types=1);
function emoteMap(array $ch): array {
    $saved=pref($ch,'emotes');
    return $saved['items']??[];
}
function refreshEmotes(array $ch): void {
    if (!preg_match('/^\d{1,30}$/D',$ch['twitch_id']??'')) return;
    $saved=pref($ch,'emotes');
    if (($saved['checked']??0)>time()-1800) return;
    [$status,$body]=twitchHttp('https://7tv.io/v3/users/twitch/'.$ch['twitch_id'],'GET');
    if (!in_array($status,[200,404],true)) return;
    $values=[];
    foreach (array_slice($body['emote_set']['emotes']??[],0,500) as $emote) {
        $id=$emote['id']??''; $name=$emote['name']??'';
        if (preg_match('/^[a-zA-Z0-9]{20,35}$/D',$id) && preg_match('/^[\p{L}\p{N}_-]{1,50}$/Du',$name)) {
            $values[$name]=$id;
        }
    }
    setPref($ch,'emotes',['checked'=>time(),'items'=>$values,'found'=>$status===200]);
}
function renderPlainEmotes(string $text,array $emotes): string {
    if ($emotes===[]) return h($text);
    $html='';
    foreach (preg_split('/(\s+)/u',$text,-1,PREG_SPLIT_DELIM_CAPTURE) ?: [$text] as $part) {
        $html.=isset($emotes[$part])?'<img class="emote seven-emote" src="https://cdn.7tv.app/emote/'.h($emotes[$part]).'/1x.webp" alt="'.h($part).'" title="'.h($part).'">':h($part);
    }
    return $html;
}
function emotePicker(array $ch): string {
    $items=emoteMap($ch);
    $html='<details class="picker" open><summary>Эмоции</summary>';
    if (!$items) return $html.'<p>Набор канала пока недоступен.</p></details>';
    $html.='<label class="emote-search">Быстрый поиск<input id="emote-search" type="search" autocomplete="off"></label><div class="emote-grid">';
    foreach ($items as $name=>$id) $html.='<button type="button" data-emote="'.h($name).'" title="'.h($name).'"><img alt="'.h($name).'" loading="lazy" src="https://cdn.7tv.app/emote/'.h($id).'/1x.webp"></button>';
    return $html.'</div></details>';
}
