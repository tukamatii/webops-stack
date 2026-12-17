# server_base

Базовая настройка VPS под сайт клиента.

## Возможности

- Пользователь-администратор с входом по SSH-ключу и sudo без пароля.
- SSH: вход под root и по паролю запрещён, разрешён только администратор.
- ufw: входящие соединения запрещены, кроме перечисленных портов. fail2ban банит перебор паролей SSH.
- Ежедневная установка обновлений безопасности (unattended-upgrades).
- Docker Engine и Compose plugin из официального репозитория Docker, ротация логов контейнеров.

## Требования

- Debian или Ubuntu.
- Коллекции `community.general` и `ansible.posix`.
- Непустой список `server_base_admin_ssh_keys`, иначе роль остановится: после неё вход по паролю закрыт.

## Структура

| Файл | Что делает |
| --- | --- |
| `tasks/packages.yml` | Базовые пакеты, часовой пояс |
| `tasks/users.yml` | Администратор, ключи, sudoers |
| `tasks/ssh.yml` | Drop-in `/etc/ssh/sshd_config.d/10-hardening.conf` с проверкой `sshd -t` |
| `tasks/firewall.yml` | ufw и fail2ban |
| `tasks/updates.yml` | unattended-upgrades |
| `tasks/docker.yml` | Docker, `daemon.json`, группа `docker` для администратора |

## Переменные

| Переменная | Описание | Значение по умолчанию |
| --- | --- | --- |
| `server_base_timezone` | Часовой пояс | `Europe/Moscow` |
| `server_base_admin_user` | Пользователь-администратор | `ops` |
| `server_base_admin_ssh_keys` | Публичные SSH-ключи администратора, список | `[]` |
| `server_base_packages` | Базовые пакеты | `ca-certificates curl gnupg htop jq rsync vim` |
| `server_base_firewall_allowed_tcp` | Открытые TCP-порты | `22 80 443` |
| `server_base_firewall_allowed_udp` | Открытые UDP-порты (HTTP/3) | `443` |
| `server_base_fail2ban_bantime` | Время бана | `1h` |
| `server_base_fail2ban_maxretry` | Попыток до бана | `5` |
| `server_base_docker_enabled` | Ставить Docker | `true` |
| `server_base_docker_log_max_size` | Размер файла лога контейнера | `20m` |
| `server_base_docker_log_max_file` | Сколько файлов лога хранить | `3` |

## Теги

| Тег | Описание |
| --- | --- |
| `server_base` | Все задачи роли |
| `server_base_packages` | Пакеты и часовой пояс |
| `server_base_users` | Администратор и sudo |
| `server_base_ssh` | Настройки SSH |
| `server_base_firewall` | ufw и fail2ban |
| `server_base_updates` | Автообновления |
| `server_base_docker` | Docker |

## Пример

```yaml
---
- name: "Prepare client server"
  hosts: "client-shop"
  become: true
  roles:
    - role: "server_base"
      vars:
        server_base_admin_ssh_keys:
          - "ssh-ed25519 AAAA... ops@laptop"
```
