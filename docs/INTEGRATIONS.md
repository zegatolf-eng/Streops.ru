# Интеграции STREOPS

Все значения находятся в закрытом `.env`. Шаблон содержит пустые поля для ключей и паролей.

## Twitch

В Twitch Developer Console зарегистрируйте приложение типа Confidential. Для основного домена зарегистрируйте redirect URI `https://streops.ru/oauth/twitch/callback`. Для staging добавьте отдельный точный HTTPS URL либо используйте отдельное приложение. Заполните `TWITCH_CLIENT_ID`, `TWITCH_CLIENT_SECRET` и `TWITCH_EVENTSUB_SECRET`. Секрет EventSub должен быть отдельной случайной строкой длиной 10–100 символов.

Callback EventSub на основном домене — `https://streops.ru/webhooks/twitch`. Подписки создаются планировщиком после автоматического подключения канала при входе через Twitch. Планировщик восстанавливает отсутствующие подписки. Сервер проверяет подпись исходного тела и timestamp, отвечает на challenge и хранит идентификаторы доставленных сообщений. Подключайте Twitch-аккаунт владельца вещания. Выданный OAuth-доступ хранится в зашифрованном виде и обновляется при истечении или отказе API.

Запрашиваемые scopes

- Чат — `user:read:chat`, `user:write:chat`, `user:bot`, `channel:bot`.
- События — `moderator:read:followers`, `channel:read:subscriptions`, `channel:read:redemptions`, `channel:moderate`.
- Действия модерации — `moderator:manage:banned_users`, `moderator:manage:automod`, `moderator:manage:chat_messages`, `moderator:manage:warnings`.
- Роли канала Twitch — `channel:manage:vips`, `channel:manage:moderators`.

Заказы за баллы принимаются для настроенной награды с вводом текста. Укажите ID существующей награды, затем проверьте её на тестовом канале. Исполнение или возврат награды подтверждается вручную в Twitch. Доступы и роли STREOPS управляются в разделе «Команда».

- [Twitch OAuth](https://dev.twitch.tv/docs/authentication/getting-tokens-oauth/)
- [Twitch OAuth scopes](https://dev.twitch.tv/docs/authentication/scopes/)
- [Типы EventSub](https://dev.twitch.tv/docs/eventsub/eventsub-subscription-types/)
- [Подпись, challenge и повтор событий](https://dev.twitch.tv/docs/eventsub/handling-webhook-events/)

## Вход и почта

Заполните `MAIL_HOST`, `MAIL_PORT`, `MAIL_ENCRYPTION`, `MAIL_USERNAME`, `MAIL_PASSWORD` и `MAIL_FROM_ADDRESS`. Для STARTTLS обычно используются `tls` и 587, для SMTPS — `ssl` и 465. Используйте выделенную учётную запись или ключ SMTP. При необходимости для тестового SMTP укажите доверенный приватный CA-файл в `MAIL_CA_FILE`. Проверьте SPF, DKIM и DMARC для используемого отправителя и реальную доставку на staging. Вход и создание аккаунтов идут через Twitch и работают без SMTP. Для входа достаточно Client ID, Client Secret и настроенного HTTPS callback. Twitch запрашивает разрешения канала при входе. Доставка сообщений и событий требует секрета EventSub и планировщика. Существующие аккаунты автоматически связываются по ранее подключённому Twitch ID. Доступ к старым аккаунтам без такой привязки автоматически не переносится.

## YouTube и Яндекс Музыка

Ручная очередь использует официальный видимый YouTube embed. Для автоматической проверки длительности, просмотров и возможности встраивания включите YouTube Data API v3 и укажите ограниченный ключ `YOUTUBE_API_KEY`. Запросы `!song` в поддерживаемом тарифе принимаются по ссылке. Для заказа по названию требуется ручной выбор видео. Ссылки Яндекс Музыки сохраняются для ручной проверки. YouTube OAuth для текущего сценария не используется.

- [YouTube Data API videos.list](https://developers.google.com/youtube/v3/docs/videos/list)
- [Политики YouTube API](https://developers.google.com/youtube/terms/developer-policies)

## 7TV, Telegram, Discord и FACEIT

Набор 7TV загружается автоматически для подключённого Twitch-канала и кешируется. Пикер показывает доступные эмоции 7TV. Сообщения Twitch используют ID эмоций из доставленных фрагментов.

Для Telegram задайте `TELEGRAM_BOT_TOKEN`, добавьте бота в чат или канал с правом публикации и сохраните числовой ID в кабинете. Для Discord задайте `DISCORD_BOT_TOKEN`, добавьте бота на сервер с разрешениями View Channel и Send Messages, укажите ID текстового канала. На Плюс и Про начало эфира ставит анонс в очередь. Проверка при настройке подтверждает доступ к каналу. Фактическую отправку проверяют на staging. Повтор Telegram после неоднозначного сетевого ответа может продублировать публикацию.

Для FACEIT задайте `FACEIT_API_KEY` и сохраните никнейм. Кабинет загружает профиль и доступную сводку CS2 при сохранении или повторной проверке. Для отсутствующих данных отображается «—».

## OBS

Выпустите отдельную ссылку на чат, статус или название текущего трека. В OBS добавьте источник «Браузер» и вставьте адрес. Ссылки читают только данные виджета. При отзыве старый URL возвращает 404, а открытый браузерный источник очищается после следующего запроса.

- [OBS Browser Source](https://obsproject.com/kb/browser-source)

## Донаты и платежи

Подключение требует утверждённого провайдера донатов, платёжного провайдера и правил тарификации, возвратов, бонусов и выплат. В текущем релизе покупки, вывод, начисления за платежи и интеграция донатов закрыты. Для ручного теста прав на тариф подходит закрытая команда `bin/entitlement.php`. Она меняет доступ к функциям и пишет аудит без финансовой операции.
