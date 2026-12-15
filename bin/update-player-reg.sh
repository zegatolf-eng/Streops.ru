#!/bin/sh
set -eu
app="$HOME/Streops.ru-1.0.0"
web="$HOME/www/streops.ru"
test -f "$app/app/bootstrap.php" && test -f "$web/index.php" || { echo 'Проверьте каталоги установки STREOPS'; exit 1; }
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
curl -fsSL https://github.com/zegatolf-eng/Streops.ru/archive/refs/tags/v1.9.0.tar.gz -o "$tmp/release.tgz"
tar -xzf "$tmp/release.tgz" -C "$tmp"
cd "$tmp/Streops.ru-1.9.0"
for file in app/listening.php app/covers.php app/artists.php app/mix_ai.php app/radio_catalog.php app/radio.php app/radio_view.php app/music_filter.php app/help.php app/soundcloud.php app/library.php app/song_search.php app/access.php app/music_view.php app/twitch.php app/emotes.php app/orbit_error.php public/index.php app/jobs.php app/panel.php app/rules.php app/screens.php app/views.php bin/worker.php; do
    /opt/php/8.3/bin/php -l "$file" >/dev/null
done
/opt/php/8.3/bin/php -r 'json_decode(file_get_contents("app/artist_seed.json"),true,512,JSON_THROW_ON_ERROR);'
/opt/php/8.3/bin/php -r 'if (count(json_decode(file_get_contents("public/assets/music/russian.v1.json"),true,512,JSON_THROW_ON_ERROR))<700) exit(1);'
# Store only application files in the private tree. Never package .env, music, logs or credentials.
mkdir -p "$app/var"
backup=$(mktemp -d "$app/var/before-player.XXXXXX")
tar -czf "$backup/app.tar.gz" -C "$app" app public bin
cp -p "$web/index.php" "$backup/web-index.php"
if test -d "$web/assets"; then tar -czf "$backup/assets.tar.gz" -C "$web" assets; fi
echo "Резервная копия файлов сайта: $backup"
stage=$(mktemp "$app/app/artist_seed.json.XXXXXX")
install -m 644 app/artist_seed.json "$stage"
mv "$stage" "$app/app/artist_seed.json"
for root in "$app/public" "$web"; do
    mkdir -p "$root/assets/figma/mod" "$root/assets/orbit" "$root/assets/seven"
    mkdir -p "$root/assets/music"
    install -m 644 public/assets/music/* "$root/assets/music/"
    install -m 644 public/assets/orbit/* "$root/assets/orbit/"
    cp public/assets/figma/mod/*.svg "$root/assets/figma/mod/"
    install -m 644 public/assets/seven/* "$root/assets/seven/"
    install -m 644 public/assets/fonts.css public/assets/pixel-signs.v1.woff2 "$root/assets/"
    install -m 644 public/assets/emoji.v1.json public/assets/extra-global.json public/assets/unicode-license.txt public/assets/chat.v1.js public/assets/chat.v1.css public/assets/plus.v1.js public/assets/site.v4.js "$root/assets/"
    cp public/assets/site.v5.css public/assets/moderation.v1.css "$root/assets/"
done
for file in app/listening.php app/covers.php app/artists.php app/mix_ai.php app/radio_catalog.php app/radio.php app/radio_view.php app/music_filter.php app/help.php app/soundcloud.php app/library.php app/song_search.php app/access.php app/music_view.php app/orbit_error.php app/emotes.php app/twitch.php app/rules.php app/jobs.php bin/worker.php app/panel.php app/screens.php app/views.php public/index.php; do
    stage=$(mktemp "$app/$file.XXXXXX")
    install -m 644 "$file" "$stage"
    mv "$stage" "$app/$file"
done
# A thin REG.RU loader already delegates to the private front controller.
# For copied controllers, keep the account-specific bootstrap and patch only known routes.
if grep -q 'foreach (DOCS as' "$web/index.php" || grep -q 'Content-Security-Policy:' "$web/index.php"; then
    stage="$tmp/front.php"
    /opt/php/8.3/bin/php -- "$web/index.php" public/index.php "$stage" <<'PATCH'
<?php
[$oldFile,$newFile,$out]=array_slice($argv,-3);
$old=file_get_contents($oldFile);
$new=file_get_contents($newFile);
$from="    if (\$path==='/docs') {";
$to="    if (str_starts_with(\$path,'/legal/')";
$a=strpos($old,$from); $b=strpos($old,$to);
if ($a!==false && $b!==false && $a<$b) {
    $old=substr_replace($old,substr($new,strpos($new,$from),strpos($new,$to)-strpos($new,$from)),$a,$b-$a);
}
if (!str_contains($old,'homeMusic($ch)')) $old=str_replace('$result[\'stream\']=streamInner($ch);','$result[\'homeMusic\']=homeMusic($ch); $result[\'stream\']=streamInner($ch);',$old);
if (!str_contains($old,'https://w.soundcloud.com')) $old=str_replace(["script-src 'self'","frame-src "],["script-src 'self' https://w.soundcloud.com","frame-src https://w.soundcloud.com "],$old);
if (!str_contains($old,'https://*.mzstatic.com')) $old=str_replace("img-src 'self'","img-src 'self' https://*.mzstatic.com",$old);
if (!str_contains($old,'https://*.sndcdn.com')) $old=str_replace("img-src 'self'","img-src 'self' https://*.sndcdn.com",$old);
$old=str_replace([' https://www.youtube-nocookie.com',' https://www.youtube.com',' https://s.ytimg.com'],'',$old);
if (!str_contains($old,'https://embed.music.apple.com')) $old=str_replace('frame-src ','frame-src https://open.spotify.com https://music.yandex.ru https://embed.music.apple.com ',$old);
if (!str_contains($old,'media-src ')) $old=str_replace('frame-src ',"media-src 'self' https:; frame-src ",$old);
if (!str_contains($old,'https://creatornode.audius.co')) $old=str_replace("img-src 'self'","img-src 'self' https://creatornode.audius.co",$old);
file_put_contents($out,$old);
PATCH
    /opt/php/8.3/bin/php -l "$stage" >/dev/null
    if ! cmp -s "$web/index.php" "$stage"; then
        install -m 644 "$stage" "$web/index.php"
    fi
fi
echo 'STREOPS 1.9.0 установлен. Откройте раздел «Музыка» и обновите страницу.'
echo 'Если используете OBS, обновите источник «Текущий трек» в OBS.'
