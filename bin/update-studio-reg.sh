#!/bin/sh
set -eu
app="$HOME/Streops.ru-1.0.0"
web="$HOME/www/streops.ru"
test -f "$app/app/bootstrap.php" && test -f "$web/index.php" || { echo 'Проверьте каталоги установки STREOPS'; exit 1; }
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
curl -fsSL https://github.com/zegatolf-eng/Streops.ru/archive/refs/tags/v1.5.0.tar.gz -o "$tmp/release.tgz"
tar -xzf "$tmp/release.tgz" -C "$tmp"
cd "$tmp/Streops.ru-1.5.0"
for file in app/soundcloud.php app/library.php app/song_search.php app/access.php app/music_view.php app/twitch.php app/emotes.php app/orbit_error.php public/index.php app/jobs.php app/panel.php app/rules.php app/screens.php app/views.php bin/worker.php; do
    /opt/php/8.3/bin/php -l "$file" >/dev/null
done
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
for file in app/soundcloud.php app/library.php app/song_search.php app/access.php app/music_view.php app/orbit_error.php app/emotes.php app/twitch.php app/rules.php app/jobs.php bin/worker.php app/panel.php app/screens.php app/views.php public/index.php; do
    stage=$(mktemp "$app/$file.XXXXXX")
    install -m 644 "$file" "$stage"
    mv "$stage" "$app/$file"
done
if grep -q 'Content-Security-Policy:' "$web/index.php" && ! grep -q 'https://w.soundcloud.com' "$web/index.php"; then
    cp -p "$web/index.php" "$app/var/index-before-studio-$(date +%s).php.bak"
    stage=$(mktemp "$tmp/index.XXXXXX")
    sed "/Content-Security-Policy:/s|script-src 'self'|script-src 'self' https://w.soundcloud.com|; /Content-Security-Policy:/s|frame-src |frame-src https://w.soundcloud.com |" "$web/index.php" > "$stage"
    /opt/php/8.3/bin/php -l "$stage" >/dev/null
    install -m 644 "$stage" "$web/index.php"
fi
echo 'STREOPS 1.5.0 установлен'
