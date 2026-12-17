# restic_backup

Ежедневный бэкап сервера клиента через restic в S3-совместимое хранилище.

## Возможности

- Дамп всех баз из контейнеров MySQL (`mysqldump --single-transaction`) перед снапшотом.
- Дамп облачных баз MySQL по приватной сети. Клиент `mysqldump` запускается из официального образа MySQL нужной версии, на сервер ничего ставить не надо. Учётка базы лежит в `/etc/restic/mysql-<имя>.cnf` с правами 0600 и не попадает в список процессов.
- Снапшот файлов сайта и дампов, исключения по шаблонам.
- Автоматическая инициализация репозитория при первом запуске.
- Ротация снапшотов (дневные, недельные, месячные) и `restic check` по части данных.
- Пинг в healthchecks: начало, успех, ошибка. Если ночью бэкап не прошёл, придёт уведомление.
- Результат в Gatus: успех или ошибка уходят во внешнюю точку с heartbeat. Если бэкап не прошёл или не запускался дольше интервала, Gatus пишет в Telegram.
- Запуск по systemd-таймеру с `Persistent=true`: пропущенный из-за выключения запуск выполнится после загрузки.

## Требования

- Debian или Ubuntu, пакет `restic` из репозитория дистрибутива.
- Бакет в S3 и ключи с правами только на него.
- Для дампа БД: контейнер MySQL с переменной `MYSQL_ROOT_PASSWORD`, как в `compose/site`.

## Структура

| Файл | Что делает |
| --- | --- |
| `tasks/install.yml` | restic, `/etc/restic/env` (0600), список исключений, скрипт `/usr/local/bin/restic-backup` |
| `tasks/timer.yml` | `restic-backup.service` и `restic-backup.timer` |

## Переменные

| Переменная | Описание | Значение по умолчанию |
| --- | --- | --- |
| `restic_backup_repository` | Репозиторий, например `s3:https://s3.example.ru/bucket/host` | `""` |
| `restic_backup_password` | Пароль шифрования репозитория, хранить в vault | `""` |
| `restic_backup_s3_access_key` | Access key S3 | `""` |
| `restic_backup_s3_secret_key` | Secret key S3 | `""` |
| `restic_backup_s3_region` | Регион S3. Нужен провайдерам, у которых регион не `us-east-1`, например `ru-1` в Timeweb, иначе запросы отвергаются с `SignatureDoesNotMatch` | `""` |
| `restic_backup_paths` | Каталоги и файлы для бэкапа | `[]` |
| `restic_backup_exclude` | Шаблоны исключений | `*/cache/* */node_modules/*` |
| `restic_backup_mysql_containers` | Контейнеры MySQL для дампа | `[]` |
| `restic_backup_mysql_remote` | Облачные базы: список словарей `name`, `host`, `port`, `user`, `password`, `databases`, `ssl_mode`, `ssl_ca` | `[]` |
| `restic_backup_mysql_client_image` | Образ с `mysqldump` для облачных баз, версия как у сервера | `mysql:8.4.13-oraclelinux9` |
| `restic_backup_dump_dir` | Каталог дампов | `/var/backups/db` |
| `restic_backup_keep_daily` | Сколько дневных снапшотов хранить | `7` |
| `restic_backup_keep_weekly` | Сколько недельных | `4` |
| `restic_backup_keep_monthly` | Сколько месячных | `6` |
| `restic_backup_check_subset` | Доля данных для `restic check` | `5%` |
| `restic_backup_on_calendar` | Расписание systemd | `*-*-* 03:30:00` |
| `restic_backup_randomized_delay` | Случайная задержка старта | `30m` |
| `restic_backup_healthcheck_url` | URL пинга healthchecks, пусто — без пинга | `""` |
| `restic_backup_gatus_url` | адрес внешней точки Gatus (`.../api/v1/endpoints/<ключ>/external`), пусто — без отправки | `""` |
| `restic_backup_gatus_token` | токен этой точки из конфига Gatus, держать в vault | `""` |
| `restic_backup_timeout` | Предел времени одного запуска. restic долго повторяет запросы при ошибках S3, без предела сервис может висеть часами | `4h` |

## Теги

| Тег | Описание |
| --- | --- |
| `restic_backup` | Все задачи роли |
| `restic_backup_timer` | Только systemd-юниты |

## Пример

```yaml
---
- name: "Backups"
  hosts: "client-shop"
  become: true
  roles:
    - role: "restic_backup"
      vars:
        restic_backup_repository: "s3:https://s3.example.ru/backups/client-shop"
        restic_backup_password: "{{ vault_restic_backup_password }}"
        restic_backup_s3_access_key: "{{ vault_restic_backup_s3_access_key }}"
        restic_backup_s3_secret_key: "{{ vault_restic_backup_s3_secret_key }}"
        restic_backup_paths:
          - "/opt/site/site"
          - "/opt/site/.env"
        restic_backup_mysql_remote:
          - name: "shop-db"
            host: "192.168.10.20"
            user: "shop"
            password: "{{ vault_shop_db_password }}"
            databases:
              - "shop"
```

Соединение с облачной базой по умолчанию шифруется (`ssl_mode: REQUIRED`). Если провайдер выдаёт CA-сертификат, его стоит передать в `ssl_ca` (текст PEM) и поставить `ssl_mode: VERIFY_IDENTITY`: тогда клиент проверит, что подключился именно к базе провайдера.

Пользователю облачной базы хватает прав на чтение своей базы: дамп идёт с `--single-transaction --no-tablespaces`, без глобальных привилегий.
