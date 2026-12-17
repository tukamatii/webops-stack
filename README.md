# webops-stack

Шаблон, по которому я подключаю сайт клиента на обслуживание: подготовка VPS, запуск сайта в Docker, ежедневные бэкапы с проверкой и мониторинг доступности.

Рассчитан на небольшие сайты на PHP (WordPress, Laravel, самописные) с MariaDB, по одному сайту на сервер.

## Состав

| Каталог | Что внутри |
| --- | --- |
| `ansible/roles/server_base` | Базовая настройка сервера: пользователь с SSH-ключом, запрет входа по паролю и под root, ufw, fail2ban, автоматические обновления безопасности, Docker с ротацией логов |
| `ansible/roles/restic_backup` | Ежедневный бэкап через restic в S3: дамп MariaDB из контейнера, файлы сайта, ротация снапшотов, выборочная проверка данных, пинг в healthchecks |
| `compose/site` | Сайт: Caddy (автоматический HTTPS), PHP-FPM 8.4 с типовыми расширениями, MariaDB 11.8 LTS |
| `compose/monitoring` | Uptime Kuma: проверки доступности, срок SSL-сертификатов, уведомления в Telegram |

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

2. Скопировать `inventory/hosts.example.yml` в `inventory/hosts.yml`, вписать адрес сервера, SSH-ключи, путь к бакету и контейнеры MariaDB.

3. Положить секреты в зашифрованный vault, например `inventory/group_vars/clients/vault.yml`:

   ```bash
   ansible-vault create inventory/group_vars/clients/vault.yml
   ```

   Нужны переменные `vault_restic_backup_password`, `vault_restic_backup_s3_access_key`, `vault_restic_backup_s3_secret_key`. Одинарные кавычки в секретах не допускаются, роль это проверяет.

4. Первый запуск идёт под root, потому что пользователя `ops` ещё нет. После него вход под root и по паролю закрыт:

   ```bash
   ansible-playbook playbooks/server.yml -e "target=client-shop" -u root --ask-vault-pass
   ```

   Дальше в инвентаре остаётся `ansible_user: "ops"`.

5. Развернуть сайт на сервере:

   ```bash
   ssh ops@203.0.113.10 'sudo mkdir -p /opt/site && sudo chown ops: /opt/site'
   rsync -a compose/site/ ops@203.0.113.10:/opt/site/
   ssh ops@203.0.113.10
   cd /opt/site
   cp .env.example .env
   chmod 600 .env
   ```

   В `.env` задать имя сайта, домен, почту для Let's Encrypt и пароли БД, затем:

   ```bash
   docker compose up -d --build --wait
   ```

   Файлы сайта лежат в `/opt/site/site`. Для WordPress корень сайта совпадает с каталогом, поэтому в `.env` нужно `SITE_WEBROOT="/var/www/site"`. PHP работает от `www-data` (UID 33), каталогам загрузок нужен этот владелец.

6. Имя контейнера БД в `restic_backup_mariadb_containers` совпадает с `${SITE_NAME}-mariadb` из `.env`.

## Сайт: что настроено

- HTTPS-сертификат Caddy получает и продлевает сам.
- Включены сжатие zstd/gzip и заголовки HSTS, `X-Content-Type-Options`, `Referrer-Policy`. Заголовки `Server`, `X-Powered-By` и `Via` убраны.
- `.git`, `.env`, `.htaccess`, `composer.json` отдают 404.
- PHP: OPcache, загрузка файлов до 64 МБ, расширения `bcmath exif gd intl mysqli opcache pdo_mysql zip`.
- У каждого контейнера есть healthcheck. Caddy стартует после PHP, PHP после MariaDB.
- Тестовая страница `site/public/index.php` показывает, что PHP и БД отвечают. Её нужно заменить файлами сайта.

## Бэкапы

Таймер `restic-backup.timer` запускается каждую ночь в 03:30 со случайной задержкой до 30 минут. Скрипт:

1. снимает дамп всех баз из каждого контейнера MariaDB в `/var/backups/db`;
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
gunzip -c /tmp/restore/var/backups/db/shop-mariadb.sql.gz | docker exec -i shop-mariadb sh -c 'MYSQL_PWD="$MARIADB_ROOT_PASSWORD" mariadb -uroot'
```

Восстановление стоит проверять раз в квартал на отдельном сервере. Бэкап, из которого ни разу не восстанавливали, бэкапом считать нельзя.

## Мониторинг

Uptime Kuma ставится на отдельный дешёвый VPS, а не на сервер клиента: если упадёт сервер, мониторинг должен это заметить.

```bash
cd compose/monitoring
docker compose up -d --wait
```

Веб-интерфейс слушает только `127.0.0.1:3001`. Доступ через SSH-туннель:

```bash
ssh -L 3001:127.0.0.1:3001 ops@monitoring-host
```

Для каждого сайта клиента: HTTP-проверка главной страницы с ключевым словом, уведомление об истечении сертификата за 14 дней, уведомления в Telegram.

## Ограничения

- Один сайт на сервер: Caddy занимает порты 80 и 443. Для нескольких сайтов на одном сервере Caddy выносится в отдельный стек с общей сетью.
- Docker публикует порты в обход ufw. Здесь наружу открыты только 80 и 443, остальные порты слушают localhost. При добавлении сервисов это надо учитывать.
- Роль `server_base` настраивает только Debian и Ubuntu.

## Проверки

CI на каждый push проверяет YAML (yamllint), роли (ansible-lint, профиль production), синтаксис плейбука и конфигурацию обоих compose-стеков.

Локально:

```bash
yamllint .
cd ansible && ansible-lint && ansible-playbook playbooks/server.yml --syntax-check
```
