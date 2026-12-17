#!/bin/sh
# Prepare a private release only. Never change the live site, cron or MySQL.
set -eu
umask 077
rev=ee3949bd68ea75c7348344ded4cb1019f9ac0808
die() { echo "Ошибка: $*" >&2; exit 1; }
for tool in curl tar mktemp find; do
  command -v "$tool" >/dev/null || die "Нужна утилита $tool"
done
cd "$HOME" || exit 1
base="$HOME/.streops-releases"
[ ! -L "$base" ] || die 'Каталог релизов является ссылкой'
mkdir -p "$base"
chmod 700 "$base"
dir=$(mktemp -d "$base/release.XXXXXXXX")
echo "Закрытая папка: $dir"
echo "Загрузка PHP-сборки $rev"
curl --proto '=https' --proto-redir '=https' --connect-timeout 20 --max-time 240 --retry 2 -fsSL "https://codeload.github.com/zegatolf-eng/Streops.ru/tar.gz/$rev" -o "$dir/source.tgz"
mkdir "$dir/php"
tar -xzf "$dir/source.tgz" --strip-components=1 --no-same-owner -C "$dir/php"
cd "$dir/php"
for file in app/bootstrap.php app/auth.php app/twitch_login.php public/index.php public/.htaccess bin/setup.php bin/worker.php .env.example; do
  [ -s "$file" ] || die "Не найден $file"
done
[ ! -e .env ] || die 'В репозитории обнаружен .env'
[ -d db ] && [ -d public/assets ] || die 'Неполный релиз'
printf '%s\n' "$rev" > "$dir/revision"
echo "Скачано в $dir/php"
# The older Node build belongs to a separate project tree. Never overlay PHP.
zip="$HOME/streops-stage-20261217-1a7d4019.zip"
if [ -f "$zip" ]; then
  if command -v sha256sum >/dev/null && command -v unzip >/dev/null; then
    printf '%s  %s\n' '1a7d401944202d1eb2d5c4c405ae028eb036c23e8dc3971ef37bf30c357574f9' "$zip" | sha256sum -c - || die 'Контрольная сумма архива Node.js не совпала'
    mkdir "$dir/node"
    unzip -q "$zip" -d "$dir/node"
    test -f "$dir/node/streops-stage/worker.mjs" || die 'Неполная сборка Node.js'
    echo "Отдельная сборка Node.js: $dir/node/streops-stage"
  else
    echo 'Для распаковки локальной сборки Node.js нужны sha256sum и unzip. ZIP оставлен без изменений.'
  fi
else
  echo 'Локальный архив Node.js отсутствует. Загружен только проект PHP.'
fi
for php in /opt/php/8.4/bin/php /opt/php/8.3/bin/php php; do
  if "$php" -r 'exit(PHP_VERSION_ID >= 80300 && PHP_VERSION_ID < 80500 ? 0 : 1);' 2>/dev/null; then
    echo "Проверка через $php"
    find app public bin -type f -name '*.php' -print > "$dir/php-files"
    while IFS= read -r file; do
      "$php" -l "$file" >/dev/null || die "Проверьте $file"
    done < "$dir/php-files"
    "$php" -r '$bad=false; foreach(["pdo_mysql","curl","mbstring","sodium","openssl","session"] as $m) if(!extension_loaded($m)){echo "Нет расширения $m\n";$bad=true;} exit($bad?1:0);' || die 'Проверьте модули PHP CLI'
    mkdir -p var
    cp .env.example .env
    chmod 600 .env
    echo "PHP CLI проверен. Шаблон без рабочих ключей: $dir/php/.env"
    echo "Инструкция: $dir/php/docs/DEPLOY-REG-RU.md"
    echo 'Загрузка завершена. Публикация и миграции базы не выполнялись.'
    exit 0
  fi
done
die 'Файлы загружены. Для проверки нужен PHP CLI 8.3 или 8.4.'
