<?php
declare(strict_types=1);

// Jamendo catalogue adapter. Metadata only; callers must enforce licence and
// application-use terms before offering playback. No audio is downloaded.
function jamendoTracks(string $query, int $limit = 20): array {
    $client = cfg('JAMENDO_CLIENT_ID', '');
    if ($client === '') return [];
    $query = trim(mb_substr($query, 0, 140));
    if ($query === '') return [];
    $limit = max(1, min(50, $limit));
    [$status, $body] = songLookup('https://api.jamendo.com/v3.0/tracks/', [
        'client_id' => $client, 'format' => 'json', 'search' => $query,
        'limit' => $limit, 'track_type' => 'single albumtrack',
        'include' => 'licenses', 'audioformat' => 'mp32',
    ]);
    if ($status !== 200 || ($body['headers']['status'] ?? '') !== 'success') {
        throw new UserError('Каталог Jamendo недоступен.');
    }
    $items = [];
    foreach ($body['results'] ?? [] as $track) {
        $id = (string)($track['id'] ?? '');
        $name = trim((string)($track['name'] ?? ''));
        $artist = trim((string)($track['artist_name'] ?? ''));
        if (!preg_match('/^[0-9]{1,20}$/D', $id) || $name === '' || $artist === '') continue;
        $audio = (string)($track['audio'] ?? '');
        $license = (string)($track['license_ccurl'] ?? '');
        $page = (string)($track['shareurl'] ?? '');
        if (!filter_var($audio, FILTER_VALIDATE_URL) || parse_url($audio, PHP_URL_SCHEME) !== 'https') continue;
        if (!filter_var($license, FILTER_VALIDATE_URL) || !in_array(parse_url($license, PHP_URL_SCHEME), ['http','https'], true)) continue;
        $items[] = [
            'url' => 'jamendo:'.$id, 'source' => 'jamendo', 'id' => $id,
            'title' => $artist.' — '.$name, 'artist' => $artist, 'track' => $name,
            'duration' => max(0, (int)($track['duration'] ?? 0)),
            'audio' => $audio, 'license' => $license, 'page' => $page,
            'album' => (string)($track['album_name'] ?? ''),
            'image' => (string)($track['image'] ?? ''),
        ];
    }
    return $items;
}
