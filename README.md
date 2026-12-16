# STREOPS

Русскоязычная панель стримера для PHP и MySQL. Публичные страницы и кабинет отрисовываются на сервере. JavaScript автоматически получает новые сообщения и обновляет эфир, очередь модерации и счётчик уведомлений. Секреты провайдеров заполняет владелец в приватной конфигурации.
- [Streops AI Music Engine · установка, API и тесты](docs/MUSIC_ENGINE.md)

- [Развёртывание на REG.RU](docs/DEPLOY-REG-RU.md)
- [Настройка интеграций](docs/INTEGRATIONS.md)
- [Данные и фоновые задачи](docs/DATA.md)
- [Отчёт о проверках и статус функций](docs/ACCEPTANCE.md)

Код рассчитан на PHP 8.3–8.4 с `pdo_mysql`, `curl`, `mbstring`, `sodium`, `openssl` и `session`. Проверка выполнена на PHP 8.4 и MariaDB 11.4. База использует InnoDB и utf8mb4. Клиентские CSS, JavaScript и шрифты уже собраны и лежат в `public/assets/`. Установки Node.js и Composer на хостинге не требуется.

```bash
cp .env.example .env
chmod 600 .env
php bin/setup.php key
# Запишите выведенный ключ и параметры базы в приватный .env.
php bin/setup.php
php bin/worker.php
```

Для локального HTTP используйте отдельную базу, тестовую почту и `APP_URL=http://localhost:3000`.

```bash
php -S 127.0.0.1:3000 -t public bin/router.php
find app public bin -name '*.php' -exec php -l {} \;
node --check public/assets/site.v4.js
```

Название и параметры маршрутов Twitch, шаблон конфигурации, миграции базы, тесты и ассеты входят в архив. Страница оплаты показывает статус ожидания провайдера. Для production потребуются утверждённые правовые материалы, конфигурация сервисов и проверка на staging.
