# webops-stack

Шаблон, по которому я подключаю сайт клиента на обслуживание: подготовка VPS, запуск сайта в Docker, ежедневные бэкапы с проверкой и мониторинг доступности.

Рассчитан на небольшие сайты на PHP (WordPress, Laravel, самописные) с MySQL, по одному сайту на сервер.

## Состав

| Каталог | Что внутри |
| --- | --- |
| `ansible/roles/server_base` | Усиленная защита сервера по мотивам CIS Benchmark: вход только по ключу, современная криптография SSH, ufw и fail2ban, sysctl и модули ядра, auditd, автоматические обновления, Docker с безопасными настройками по умолчанию. Подробности в [README роли](ansible/roles/server_base/README.md) |
| `ansible/roles/restic_backup` | Ежедневный бэкап через restic в S3: дамп MySQL из контейнера, файлы сайта, ротация снапшотов, выборочная проверка данных, пинг в healthchecks |
| `compose/site` | Сайт: Caddy (автоматический HTTPS), PHP-FPM 8.5 с типовыми расширениями, MySQL 9.7 LTS |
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

   Для WordPress корень сайта совпадает с каталогом, поэтому нужно `SITE_WEBROOT="/var/www/site"`. Затем:

   ```bash
   docker compose up -d --build --wait
   ```

7. Бэкап БД: для MySQL в контейнере его имя (`${SITE_NAME}-mysql`) указывается в `restic_backup_mysql_containers`, для облачной БД адрес и учётка задаются в `restic_backup_mysql_remote`.

## Сайт: что настроено

- HTTPS-сертификат Caddy получает и продлевает сам.
- Включены сжатие zstd/gzip и заголовки HSTS, `X-Content-Type-Options`, `Referrer-Policy`, `X-Frame-Options`, `Permissions-Policy`. Заголовки `Server`, `X-Powered-By` и `Via` убраны.
- `.git`, `.env`, `.htaccess`, `composer.json` отдают 404.
- PHP 8.5: OPcache (в 8.5 встроен в ядро), загрузка файлов до 64 МБ, расширения `bcmath exif gd intl mysqli pdo_mysql zip`.
- У каждого контейнера есть healthcheck. Caddy стартует после PHP, PHP после MySQL.
- Контейнеры запущены с корневой ФС только на чтение, без всех capabilities, кроме нужных (Caddy: порты ниже 1024; PHP и MySQL: смена пользователя), и с `no-new-privileges`. PHP-воркеры работают от `www-data`, MySQL от `mysql`. Каталоги для записи: файлы сайта, данные БД и `/tmp` в памяти.
- Порты 80 и 443 опубликованы явно на `0.0.0.0` и `[::]`. Остальные порты на сервере по умолчанию публикуются только на localhost.
- Тестовая страница `site/public/index.php` показывает, что PHP и БД отвечают. Её нужно заменить файлами сайта.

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
| Домен | 1 ч | регистрация домена действует ещё 30 дней (RDAP/WHOIS) |
| SSH | 5 мин | порт 22 отвечает |

Уведомление в Telegram уходит после трёх неудачных проверок подряд, а после восстановления приходит сообщение «всё снова работает».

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
