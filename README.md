# webops-stack

Шаблон, по которому я подключаю сайт клиента на обслуживание: подготовка VPS, запуск сайта в Docker, ежедневные бэкапы с проверкой и мониторинг доступности.

Рассчитан на небольшие сайты на PHP (WordPress, Laravel, самописные) с MySQL, по одному сайту на сервер.

## Состав

| Каталог | Что внутри |
| --- | --- |
| `ansible/roles/server_base` | Усиленная защита сервера по мотивам CIS Benchmark: вход только по ключу, современная криптография SSH, ufw и fail2ban, sysctl и модули ядра, auditd, автоматические обновления, Docker с безопасными настройками по умолчанию. Подробности в [README роли](ansible/roles/server_base/README.md) |
| `ansible/roles/restic_backup` | Ежедневный бэкап через restic в S3: дамп MySQL из контейнера, файлы сайта, ротация снапшотов, выборочная проверка данных, пинг в healthchecks |
| `compose/site` | Сайт: Caddy (автоматический HTTPS), PHP-FPM 8.5 с типовыми расширениями и WP-CLI, MySQL 8.4 LTS (та же ветка, что у облачной БД Timeweb) или облачная БД. Отдельный режим для WordPress и WooCommerce с кодом только на чтение |
| `compose/monitoring` | Gatus: проверки сайтов, сертификатов, доменов и SSH, описанные в YAML, уведомления в Telegram |

## Требования

- Debian 12/13 или Ubuntu 22.04/24.04 на сервере.
- Ansible core 2.15 или новее на машине, с которой идёт настройка.
- S3-совместимое хранилище для бэкапов, лучше у другого провайдера, чем сервер.
- DNS-запись домена сайта указывает на сервер, порты 80 и 443 открыты.

## Подключение нового сервера

1. Установить коллекции:

   ```bash
   cd ansible
   ansible-galaxy collection install -r requirements.yml -p collections
   ```

2. Скопировать `inventory/hosts.example.yml` в `inventory/hosts.yml`, вписать адрес сервера, SSH-ключи, путь к бакету и контейнеры MySQL.

3. Положить секреты в зашифрованный vault, например `inventory/group_vars/clients/vault.yml`:

   ```bash
   ansible-vault create inventory/group_vars/clients/vault.yml
   ```

   Нужны переменные `vault_restic_backup_password`, `vault_restic_backup_s3_access_key`, `vault_restic_backup_s3_secret_key`. Одинарные кавычки в секретах не допускаются, роль это проверяет.

4. Первый запуск идёт под root, потому что пользователя `ops` ещё нет. После него вход под root и по паролю закрыт:

   ```bash
   ansible-playbook playbooks/server.yml -e "target=client-shop" -e "ansible_user=root" --ask-vault-pass
   ```

   Именно `-e`, а не `-u root`: `ansible_user` из инвентаря важнее ключа `-u`. Дальше запуск идёт без этого параметра, под `ops`. Если роль сообщает `Reboot required`, сервер нужно перезагрузить, чтобы применилось новое ядро.

5. Включить мультиплексирование SSH. ufw пропускает не больше 6 новых SSH-подключений за 30 секунд с одного адреса, а серия `ssh` и `rsync` подряд упирается в этот предел. Ansible держит одно соединение сам, для ручной работы нужна запись в `~/.ssh/config`:

   ```
   Host client-shop
     HostName 203.0.113.10
     User ops
     ControlMaster auto
     ControlPath ~/.ssh/cm/%C
     ControlPersist 10m
   ```

   Каталог `~/.ssh/cm` нужно создать заранее с правами 700.

6. Развернуть сайт на сервере:

   ```bash
   ssh client-shop 'sudo install -d -o ops -g ops -m 755 /opt/site'
   rsync -a --chmod=D755,F644 --exclude site/ compose/site/ client-shop:/opt/site/
   rsync -a --chown=33:33 --chmod=D755,F644 --rsync-path="sudo rsync" ./site-files/ client-shop:/opt/site/site/
   ssh client-shop
   cd /opt/site
   cp .env.example .env
   chmod 600 .env
   ```

   Права важны. Контейнеры работают без capabilities, поэтому root внутри Caddy не может обойти права доступа: Caddyfile и файлы сайта должны быть доступны на чтение всем (644). Файлы сайта принадлежат `www-data` (UID 33), от которого работает PHP. На сервере umask 027, поэтому файлы, созданные администратором вручную, контейнеры не прочитают.

   В `.env` задать имя сайта, домен, почту для Let's Encrypt и подключение к БД. Варианты БД:

   | Вариант | `COMPOSE_PROFILES` | `DB_HOST` |
   | --- | --- | --- |
   | MySQL в контейнере рядом с сайтом | `local-db` | `${SITE_NAME}-mysql`, например `shop-mysql` |
   | Облачная БД провайдера | пусто | приватный IP базы, например `192.168.10.20` |

   С облачной БД контейнер MySQL не запускается, а `MYSQL_ROOT_PASSWORD` не используется. Облачную базу стоит подключать только через приватную сеть, без публичного IP.

   Затем:

   ```bash
   docker compose up -d --build --wait
   ```

   Для WordPress шаги другие, они описаны в разделе [WordPress и WooCommerce](#wordpress-и-woocommerce).

7. Бэкап БД: для MySQL в контейнере его имя (`${SITE_NAME}-mysql`) указывается в `restic_backup_mysql_containers`, для облачной БД адрес и учётка задаются в `restic_backup_mysql_remote`.

## Сайт: что настроено

- HTTPS-сертификат Caddy получает и продлевает сам.
- Включены сжатие zstd/gzip и заголовки HSTS, `X-Content-Type-Options`, `Referrer-Policy`, `X-Frame-Options`, `Permissions-Policy`. Заголовки `Server`, `X-Powered-By` и `Via` убраны.
- Заголовок `Content-Security-Policy` разрешает скрипты, стили и запросы только с домена сайта. Политика рассчитана на WordPress и WooCommerce, подробности в таблице мер для WordPress ниже. Для другого PHP-сайта ее стоит проверить в браузере и при необходимости поправить в `compose/site/Caddyfile`.
- `.git`, `.env`, `.htaccess` на любой глубине, `composer.json` отдают 404.
- PHP 8.5: OPcache (в 8.5 встроен в ядро), загрузка файлов до 64 МБ, расширения `bcmath exif gd intl mysqli pdo_mysql zip`. PHP-FPM исполняет только файлы `.php`.
- У каждого контейнера есть healthcheck. Caddy стартует после PHP, PHP после MySQL.
- Контейнеры запущены с корневой ФС только на чтение, без всех capabilities, кроме нужных (Caddy: порты ниже 1024; PHP и MySQL: смена пользователя), и с `no-new-privileges`. PHP-воркеры работают от `www-data`, MySQL от `mysql`. Каталоги для записи: файлы сайта, данные БД и `/tmp` в памяти.
- Порты 80 и 443 опубликованы явно на `0.0.0.0` и `[::]`. Остальные порты на сервере по умолчанию публикуются только на localhost.
- Тестовая страница `site/public/index.php` показывает, что PHP и БД отвечают. Её нужно заменить файлами сайта.
- После правки Caddyfile нужен `docker compose restart caddy`, а не `caddy reload`. rsync заменяет файл новым, а Docker держит в контейнере старую версию, пока контейнер не перезапущен.

## Дополнительные статичные сайты

Тот же Caddy может отдавать статичные сайты рядом с основным, например визитку или страницу статуса. Отдельный сервер и второй Caddy для этого не нужны.

- В конце `Caddyfile` стоит `import /etc/caddy/sites/*.caddy`. Пока папка `sites` пустая, Caddy пишет предупреждение `No files matching import glob pattern`, основной сайт работает как раньше.
- Папки `sites` и `static` подключены в контейнер только на чтение: `sites` в `/etc/caddy/sites`, `static` в `/srv/static`.

Чтобы добавить сайт:

```bash
ssh client-shop 'install -d -m 755 /opt/site/static/example'
rsync -a --delete --chmod=D755,F644 ./public/ client-shop:/opt/site/static/example/
rsync --chmod=F644 example.caddy client-shop:/opt/site/sites/example.caddy
ssh client-shop 'cd /opt/site && docker compose exec caddy caddy reload --config /etc/caddy/Caddyfile --adapter caddyfile'
```

Минимальный `example.caddy`:

```
static.example.com {
	root * /srv/static/example
	file_server
}
```

Папка `sites` подключена целиком, поэтому Caddy видит новые и заменённые файлы без перезапуска, и хватает `caddy reload`. Если новый конфиг с ошибкой, reload отказывает и Caddy продолжает работать со старым. Заголовки безопасности из основного сайта на дополнительные не распространяются, каждый файл в `sites` задаёт свои. Сертификат для нового имени Caddy получает сам, если A-запись уже указывает на сервер.

## WordPress и WooCommerce

Режим включается файлом `docker-compose.wordpress.yml` поверх основного. Проверено на WordPress 7.1.5, WooCommerce 11.3.2, PHP 8.5 и облачной MySQL 8.4 Timeweb.

### Что настроено

| Мера | Зачем |
| --- | --- |
| Код WordPress, плагины и темы принадлежат root и подключены в PHP только на чтение | Взломанный плагин или подобранный пароль администратора не дадут записать веб-шелл или поправить код |
| Запись разрешена только в `wp-content/uploads`, исполнять PHP оттуда Caddy не даёт | Загрузка файла через форму не превращается в выполнение кода |
| `wp-config.php` лежит над корнем сайта, все секреты (БД, соли) берутся из `.env` | Конфиг не отдаётся по HTTP ни при какой ошибке и хранится в git без секретов |
| `DISALLOW_FILE_MODS`, `DISALLOW_FILE_EDIT`, автообновления выключены | Обновления идут только через WP-CLI после проверки, а не сами по себе ночью |
| Отдельный контейнер `wp-cron` запускает задачи раз в минуту, `DISABLE_WP_CRON` | WooCommerce (Action Scheduler) работает по расписанию, а не по визитам посетителей |
| Закрыты `xmlrpc.php`, `readme.html`, `license.txt`, `wp-config*`, `debug.log` | Нет точки для перебора паролей через XML-RPC и нет утечки версии |
| Закрыты `uploads/woocommerce_uploads` и `uploads/wc-logs` | WooCommerce защищает их только через `.htaccess`, который Caddy не читает: без этого платные файлы и логи заказов доступны всем |
| mu-плагин `webops-hardening` убирает метатег `generator`, выключает XML-RPC и заменяет `?ver=` у скриптов и стилей на хэш от версии с солью сайта | Сканеры не видят точные версии WordPress, WooCommerce и библиотек ни в HTML, ни в адресах файлов. Хэш меняется вместе с версией, поэтому кэш браузера сбрасывается при обновлении как раньше |
| Тот же mu-плагин прячет пользователей от неавторизованных: `?author=`, архивы авторов, `/wp-json/wp/v2/users`, автора в oEmbed и карту сайта пользователей. Сообщение об ошибке входа одинаковое для любого логина | Логин администратора не узнать со стороны. Проверка идёт внутри WordPress, а не в Caddy: Caddy не знает, вошёл ли пользователь на самом деле, и видит строку запроса до декодирования, поэтому `?%61uthor=1` или поддельная cookie обходили бы правило |
| Публичное имя администратора (`user_nicename`, `display_name`) отличается от логина | Даже если имя автора где-то покажется, логина в нём нет |
| Плагины Two Factor и Limit Login Attempts Reloaded | Второй фактор для администраторов и блокировка перебора пароля по IP |
| Подключение к облачной БД по TLS (`DB_SSL="true"`) | Пароли и данные заказов не идут открытым текстом даже по приватной сети. Сертификат сервера не проверяется: Timeweb выдаёт его на внутреннее имя `cluster-*.dbaas.internal`, которое из VPS не резолвится. Перехватить трафик в приватной сети может только сам провайдер, а у него и так есть доступ к управляемой БД |
| Статика из `wp-content` и `wp-includes` кэшируется браузером на 30 дней | WordPress добавляет к файлам `?ver=`, поэтому кэш сбрасывается при обновлении |
| Заголовок `Content-Security-Policy` на всех страницах, кроме `/wp-admin/` | Скрипты, стили, шрифты и запросы идут только с домена сайта, картинки ещё с `s.w.org` (эмодзи) и `secure.gravatar.com` (аватары в отзывах). Запрещены плагины `<object>`, подмена `<base>`, отправка форм на чужой домен и встраивание сайта во фрейм на чужом домене. `'unsafe-inline'` для скриптов и стилей оставлен: WordPress и WooCommerce выводят встроенные скрипты с настройками на каждой странице. В админке политика не ставится, ей нужны `unsafe-eval` и внешние домены WordPress.org и WooCommerce. Политика проверена в браузере на главной, каталоге, товаре, корзине, оформлении заказа, личном кабинете и странице входа. Если на сайте появится внешний сервис (метрика, оплата во фрейме, карты), его домен нужно добавить в `compose/site/Caddyfile` |

### Установка

1. Развернуть стек как в шаге 6 выше, но взять `.env` из `wordpress/.env.example` и задать соли: восемь переменных `WP_*_KEY` и `WP_*_SALT`, каждая из 64 букв и цифр. Символ `$` в `.env` не подходит, его съест подстановка переменных Compose.

2. Подготовить каталог сайта:

   ```bash
   cd /opt/site
   sudo chown -R root:root site
   sudo install -d -o 33 -g 33 -m 755 site/public/wp-content/uploads
   sudo install -o root -g root -m 644 wordpress/wp-config.php site/wp-config.php
   sudo install -d -o root -g root -m 755 site/public/wp-content/mu-plugins
   sudo install -o root -g root -m 644 wordpress/mu-plugins/webops-hardening.php site/public/wp-content/mu-plugins/
   ```

   Каталог `uploads` нужно создать до запуска. Иначе Docker создаст его сам от root, и PHP не сможет туда писать.

3. Скачать WordPress и установить его:

   ```bash
   docker compose build php
   docker compose run --rm wp core download --version=7.1.5 --locale=ru_RU
   docker compose run --rm wp core verify-checksums --version=7.1.5 --locale=ru_RU
   docker compose run --rm -T wp core install --url="https://shop.example.ru" --title="Магазин" \
     --admin_user=shop-admin --admin_email=admin@example.ru --skip-email --prompt=admin_password >/dev/null < password-file
   ```

   Пароль администратора передаётся через stdin. `--prompt` выводит прочитанное значение на экран, поэтому вывод команды отправляется в `/dev/null`.

   Затем развести логин и публичное имя администратора:

   ```bash
   docker compose run --rm --user 33:33 wp user update shop-admin --user_nicename=team --display_name="Команда магазина"
   ```

4. Плагины, затем запуск:

   ```bash
   docker compose run --rm wp plugin install woocommerce --version=11.3.2
   docker compose run --rm wp language plugin install woocommerce ru_RU
   docker compose run --rm --user 33:33 wp plugin activate woocommerce
   docker compose up -d --wait
   ```

### Два режима WP-CLI

| Команда | Кто | Что может |
| --- | --- | --- |
| `docker compose run --rm wp ...` | root | Менять код: ставить и обновлять ядро, плагины, темы, переводы. В `uploads` писать не может |
| `docker compose run --rm --user 33:33 wp ...` | `www-data` | Работать с контентом и настройками: активация плагинов, товары, заказы, опции. Код менять не может |

Активировать плагины нужно от `www-data`: при активации WooCommerce создаёт свои каталоги в `uploads`.

### Обновления

```bash
docker compose run --rm wp core update --minor
docker compose run --rm wp plugin update --all --dry-run
docker compose run --rm wp plugin update woocommerce --version=<версия>
docker compose run --rm --user 33:33 wp core update-db
docker compose run --rm --user 33:33 wp wc update
```

Мажорную версию WordPress ставить, когда WooCommerce указал её в `Tested up to`. Перед обновлением сделать внеплановый бэкап: `sudo systemctl start restic-backup.service`.

### Ограничения

- Почта не отправляется: в контейнере нет `sendmail`. Для писем о заказах нужен SMTP-плагин с почтовым сервисом (Unisender Go, Postmark, Яндекс 360).
- Кэша страниц и объектов нет, первый байт отдаётся примерно за 0,5 с. Для нагруженного магазина добавляется Redis и кэш страниц.
- Site Health в админке пишет, что автообновления выключены. Это сделано намеренно.

## Бэкапы

Таймер `restic-backup.timer` запускается каждую ночь в 03:30 со случайной задержкой до 30 минут. Скрипт:

1. снимает дамп всех баз из каждого контейнера MySQL и дамп облачных баз по приватной сети в `/var/backups/db`;
2. создаёт репозиторий при первом запуске;
3. делает снапшот файлов сайта и дампов;
4. оставляет 7 дневных, 4 недельных и 6 месячных снапшотов;
5. читает и проверяет 5% данных репозитория;
6. отправляет пинг в healthchecks (`/start`, успех, `/fail`), если задан `restic_backup_healthcheck_url`.

Ручной запуск и просмотр:

```bash
sudo systemctl start restic-backup.service
sudo journalctl -u restic-backup.service -n 50
sudo bash -c 'set -a; . /etc/restic/env; restic snapshots'
```

Восстановление в отдельный каталог:

```bash
sudo bash -c 'set -a; . /etc/restic/env; restic restore latest --target /tmp/restore'
gunzip -c /tmp/restore/var/backups/db/shop-mysql.sql.gz | docker exec -i shop-mysql sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -uroot'
```

Восстановление стоит проверять раз в квартал на отдельном сервере. Бэкап, из которого ни разу не восстанавливали, бэкапом считать нельзя.

## Мониторинг

Gatus ставится на отдельный дешёвый VPS, а не на сервер клиента: если упадёт сервер, мониторинг должен это заметить. Все проверки описаны YAML-файлами в `compose/monitoring/config/` и живут в git вместе с остальной инфраструктурой. Gatus читает все файлы каталога и объединяет их, поэтому на каждого клиента удобно заводить отдельный файл.

Что проверяется для клиента (пример в `config/client-shop.yaml`):

| Проверка | Интервал | Условие |
| --- | --- | --- |
| Сайт | 1 мин | ответ 200, быстрее 2 с, сертификат действует ещё 14 дней, страница отдала `</html>` |
| Домен | 1 ч | регистрация домена действует ещё 30 дней (RDAP/WHOIS); для `.ru` и `.рф` Gatus 5.38 срок не получает и проверка всегда падает, такие домены убрать из проверки и включить автопродление у регистратора |
| SSH | 5 мин | порт 22 отвечает |

Уведомление в Telegram уходит после трёх неудачных проверок подряд, а после восстановления приходит сообщение «всё снова работает».

Ночной бэкап тоже отчитывается в Gatus: скрипт роли `restic_backup` после удачного или упавшего прогона отправляет результат во внешнюю точку (`external-endpoints` с `heartbeat`). Если бэкап упал или не запускался 26 часов, приходит уведомление. Адрес и токен точки задаются переменными `restic_backup_gatus_url` и `restic_backup_gatus_token`, токен — тот же `GATUS_BACKUP_TOKEN`, что в `.env` Gatus.

Настоящие проверки автора лежат в `live/tukamat.yaml`: прод ПЛАЗМА-МС (`/healthz` и `/healthz/backup`), демо-магазин, визитка и бэкап демо-стенда. При развёртывании в `config/` на сервер кладутся `00-base.yaml` и нужные файлы из `live/`, без примера `client-shop.yaml`.

Запуск:

```bash
cd compose/monitoring
cp .env.example .env
chmod 600 .env
install -d -o 65534 -g 65534 data
docker compose up -d --build --wait
```

В `.env` задаются токен Telegram-бота и ID чата. Gatus работает от `nobody` (UID 65534), поэтому каталогу `data` с историей проверок нужен этот владелец.

Образ Gatus собран без оболочки и утилит. Для healthcheck в него добавлен статический busybox, иначе Docker не сможет проверить, жив ли контейнер.

Веб-интерфейс слушает только `127.0.0.1:8080`. Доступ через SSH-туннель:

```bash
ssh -L 8080:127.0.0.1:8080 ops@monitoring-host
```

Страницу статуса можно открыть клиентам, если поставить перед Gatus Caddy с отдельным доменом.

## Ограничения

- Один сайт на сервер: Caddy занимает порты 80 и 443. Для нескольких сайтов на одном сервере Caddy выносится в отдельный стек с общей сетью.
- Docker публикует порты в обход ufw. Поэтому `server_base` ставит Docker адрес публикации по умолчанию `127.0.0.1`: наружу попадает только порт, явно опубликованный на `0.0.0.0` или `[::]`.
- Роль `server_base` настраивает только Debian и Ubuntu.

## Проверки

CI на каждый push проверяет YAML (yamllint), роли (ansible-lint, профиль production), синтаксис плейбука и конфигурацию обоих compose-стеков.

Локально:

```bash
yamllint .
cd ansible && ansible-lint && ansible-playbook playbooks/server.yml --syntax-check
```
