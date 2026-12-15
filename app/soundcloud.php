<?php
declare(strict_types=1);

function sourceMode(array $ch): string {
    $mode=pref($ch,'library-mode');
    if (!empty($mode['enabled']) || ($mode['source']??'')==='library') return 'library';
    return !$mode && pref($ch,'library')?'library':'audius';
}

function soundUrl(string $input): string {
    if (!preg_match('~^(?:https?://)?(?:(?:www|m)\.)?soundcloud\.com/([a-z0-9_-]+)/([a-z0-9_-]+)/?(?:[?#].*)?$~iD',trim($input),$m) ||
        in_array(strtolower($m[1]),['discover','search','you','charts','stations','sets'],true) ||
        in_array(strtolower($m[2]),['sets','likes','tracks','albums','reposts','followers','following','popular-tracks'],true))
        throw new UserError('Вставьте публичную ссылку SoundCloud на одну песню, например soundcloud.com/artist/track.');
    return 'https://soundcloud.com/'.$m[1].'/'.$m[2];
}
function songLabel(array $track): string {
    if (str_starts_with($track['url'],'jamendo:')) return 'Jamendo';
    if (str_starts_with($track['url'],'audius:')) return 'Audius';
    if (str_starts_with($track['url'],'library:')) return 'MP3';
    return 'Нужна аудиоверсия';
}
