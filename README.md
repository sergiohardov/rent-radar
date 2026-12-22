# Rent Radar

Telegram-бот, который следит за новыми объявлениями об аренде в Украине. Человек описывает, что ищет, а бот присылает в личный чат только подходящее.

Проект в разработке.

**Стек:** Laravel 13, PHP 8.4, MariaDB 11.4, Filament 5, Nutgram, Pest, Docker.

## Запуск

Нужен только Docker.

```bash
cp .env.example .env
docker compose up -d --wait php mariadb
docker compose exec php composer install
docker compose exec php php artisan key:generate
docker compose exec php php artisan migrate --seed
docker compose run --rm node npm ci
docker compose run --rm node npm run build
docker compose up -d
```

Админка откроется на http://localhost:8080/admin, главной страницы пока нет. Порты меняются в `.env`: `APP_PORT` и `FORWARD_DB_PORT`.

## Telegram-бот

1. Создайте бота в [@BotFather](https://t.me/BotFather) и впишите в `.env` его токен `TELEGRAM_TOKEN=...` и имя без `@` `TELEGRAM_BOT_USERNAME=...`.
2. Поднимите туннель - временный публичный адрес, на который Telegram присылает сообщения:

   ```bash
   docker compose --profile tunnel up -d
   ```

3. Сообщите этот адрес Telegram:

   ```bash
   docker compose exec php php artisan telegram:tunnel
   ```

Отправьте боту `/start`: он ответит, что пускает только по приглашению. Приглашение создайте в админке и откройте его ссылку. При каждом запуске туннеля адрес новый, поэтому шаг 3 нужно повторить. Состояние подключения показывает `php artisan nutgram:hook:info`.

## Админка

Адрес: http://localhost:8080/admin. Пароля нет: на почту приходит одноразовый код. Первого админа добавьте в базу сами, подставив свои имя и почту:

```bash
docker compose exec php php artisan tinker --execute 'App\Models\Admin::create(["name" => "Имя", "email" => "you@example.com"]);'
```

В разработке письма никуда не уходят, код виден в `storage/logs/laravel.log`.

В админке видно людей, которые писали боту, и можно закрыть им доступ. Следующих админов добавляют там же, как и приглашения - ссылки для новых людей.

## Объявления

Бот читает площадки сам, без ключей. Контейнер `scheduler` раз в минуту запускает `feeds:poll`: он опрашивает ленты, которым пора, и сохраняет новые объявления, каждое один раз. Лента - одна площадка в одном городе, их задаёт `database/seeders/CitySeeder.php`. Новая лента опрашивается сразу, дальше раз в 5 минут, пока в её городе есть хотя бы один активный поиск.

Что сделал каждый опрос, пишется в лог Laravel:

```bash
tail -f storage/logs/laravel.log
```

Запустить опрос вручную или посмотреть, что отдаёт площадка, не трогая базу:

```bash
docker compose exec php php artisan feeds:poll
docker compose exec php php artisan sources:fetch dimria state_id=12 city_id=12 --limit=10
```

## Отбор

Новое объявление попадает в базу вместе с задачей в очереди. Сразу после опроса `scheduler` разбирает очередь: сверяет каждое новое объявление с активными поисками его города. Подошедшие пары «поиск + объявление» сохраняются в таблице `decisions`, и владельцу поиска уходит карточка в Telegram: фото, цена, параметры, место и ссылка. Туннель для этого не нужен, достаточно `TELEGRAM_TOKEN` в `.env`.

Поиск - это город и условия: цена, комнаты, этаж, площадь. Пустое условие ничего не ограничивает. Бот пока не умеет создавать поиски, поэтому один пример добавляет `database/seeders/SearchSeeder.php`: двухкомнатная в Одессе до 10 этажа и до 15 000 гривен. Он достаётся первому, кто вошёл в бота, поэтому сначала войдите по приглашению, потом выполните:

```bash
docker compose exec php php artisan db:seed
```

Посмотреть, какие из сохранённых объявлений подходят поиску, а какие отсеяны и почему:

```bash
docker compose exec php php artisan searches:preview 1 --limit=50
```

Если площадка не указала значение, объявление не отсеивается, а проходит с пометкой. Цену в другой валюте бот сравнивает с бюджетом по курсу НБУ.

Евродвушку - кухню-гостиную и одну спальню - площадки часто записывают как однокомнатную. Бот узнаёт её по тексту и показывает с пометкой тем, кто ищет две комнаты. Поиск может от неё и отказаться: `euro_two_room = reject`.

### Курс валют

Курс доллара и евро бот берёт у НБУ, ключ не нужен. `scheduler` обновляет его раз в час. Если НБУ не отвечает, до 7 дней действует последний полученный курс. Обновить вручную, например сразу после установки:

```bash
docker compose exec php php artisan rates:refresh
```

## Проверки

```bash
docker compose exec php composer check
```

Команда по очереди запускает стиль кода (Pint), поиск ошибок типов (Larastan) и тесты (Pest). Тесты идут на отдельной базе MariaDB, выход в сеть в них закрыт. Исправить стиль: `composer format`.

Те же проверки GitHub Actions запускает на каждый pull request.

## Контейнеры

| Контейнер | Зачем |
|---|---|
| `php` | Apache и приложение, лимиты как на shared-хостинге |
| `scheduler` | раз в минуту запускает `schedule:run`, как cron на хостинге |
| `mariadb` | рабочая база и база для тестов |
| `node` | сборка фронтенда, запускается по команде |
| `cloudflared` | временный публичный адрес для Telegram: `docker compose --profile tunnel up -d` |

## Лицензия

[MIT](LICENSE)
