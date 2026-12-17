# server_base

Базовая настройка и усиленная защита VPS под сайт клиента. За основу взяты рекомендации CIS Benchmark для Debian и Ubuntu и проверки Lynis. Исключено то, что ломает Docker или обслуживание сайта.

## Возможности

**Доступ**

- Вход только по SSH-ключу и только для пользователя-администратора. Root и пароли запрещены, пароль root заблокирован.
- В SSH оставлены только современные алгоритмы: постквантовый обмен ключами (`mlkem768x25519` на OpenSSH 9.9+, `sntrup761x25519`), ChaCha20 и AES-GCM, MAC с encrypt-then-mac. DH-модули короче 3072 бит и ключи хоста ECDSA/DSA удалены.
- Проброс агента, X11, туннели и удалённый проброс портов запрещены. Локальный проброс оставлен для SSH-туннеля к мониторингу.
- sudo пишет журнал в `/var/log/sudo.log` и всегда выделяет pty.
- cron и at доступны только root, umask по умолчанию 027, баннер при входе, политика паролей в `login.defs` и `pam_pwquality` на случай появления парольных учёток, `pam_tmpdir` для отдельного `/tmp` каждой сессии.

**Сеть**

- ufw: входящие запрещены, кроме 80 и 443. SSH открыт с ограничением частоты подключений или только с доверенных адресов.
- fail2ban банит перебор SSH в агрессивном режиме, срок бана растёт с каждым повтором. Отдельный jail `recidive` банит повторных нарушителей на неделю.
- Docker по умолчанию публикует порты только на `127.0.0.1`. Порт, случайно опубликованный без адреса, наружу не попадёт. Наружу открываются только явно указанные `0.0.0.0:…` и `[::]:…`.

**Ядро**

- sysctl: скрыты адреса ядра и dmesg, ограничены ptrace, kexec, SysRq, непривилегированный BPF и perf, защищены жёсткие и символические ссылки, отключены core dump у suid-программ. В сети включены syncookies и rp_filter, ICMP-редиректы и source routing отключены, пакеты с поддельными адресами пишутся в лог. `ip_forward` не трогается, он нужен Docker.
- Заблокирована загрузка модулей редких файловых систем, протоколов (DCCP, SCTP, RDS, TIPC), USB-накопителей, FireWire и Bluetooth.
- Core dump отключены, `/dev/shm` смонтирован с `nodev,nosuid,noexec`.

**Аудит и обновления**

- auditd пишет изменения пользователей, sudo, SSH, cron, systemd, sysctl и модулей, смену времени и команды, выполненные от root администратором.
- Журнал systemd хранится на диске с ограничением размера.
- Обновления безопасности ставятся ежедневно, после обновления библиотек службы перезапускаются автоматически (needrestart). Перезагрузка после обновления ядра включается отдельно.
- AppArmor и синхронизация времени (chrony) включены. Lynis установлен для проверки результата.
- При запуске ставятся накопившиеся обновления, роль сообщает, если нужна перезагрузка.
- Удалены telnet, rsh, avahi, cups, rpcbind, nfs-common, вместе с остатками конфигов ранее удалённых пакетов.

**Docker**

- `no-new-privileges` для всех контейнеров, `icc: false` на стандартном bridge, без userland-proxy, ротация логов, `live-restore`.

## Что сознательно не сделано

| Мера | Почему |
| --- | --- |
| `noexec` на `/tmp` | Ломает часть установщиков пакетов и сборку PHP-расширений |
| Блокировка `overlay` и `squashfs` | Нужны Docker и snap |
| userns-remap в Docker | Ломает владельцев файлов в bind mount сайта |
| Неизменяемые правила auditd (`-e 2`) | Любая правка правил потребует перезагрузки |
| Пароль для sudo | Администратор входит только по ключу, пароль усложнит автоматизацию. Компенсируется журналом sudo и auditd |
| Смена порта SSH | Не защищает от целевой атаки, усложняет обслуживание. Вместо неё ограничение частоты, fail2ban и список доверенных адресов |

## Требования

- Debian 12/13 или Ubuntu 22.04/24.04.
- Коллекции `community.general` и `ansible.posix`.
- Непустой список `server_base_admin_ssh_keys`, иначе роль остановится: после неё вход по паролю и под root закрыт.
- Доступ к консоли провайдера на случай ошибки в SSH-ключах.

## Структура

| Файл | Что делает |
| --- | --- |
| `tasks/packages.yml` | Пакеты, удаление лишних служб, часовой пояс, AppArmor, chrony, needrestart, Lynis |
| `tasks/users.yml` | Администратор, ключи, sudo, блокировка root, umask, cron |
| `tasks/ssh.yml` | `/etc/ssh/sshd_config.d/10-hardening.conf` с проверкой `sshd -t`, ключи хоста, DH-модули |
| `tasks/kernel.yml` | sysctl, чёрный список модулей, core dump, `/dev/shm` |
| `tasks/firewall.yml` | ufw и fail2ban |
| `tasks/audit.yml` | auditd и journald |
| `tasks/updates.yml` | unattended-upgrades |
| `tasks/docker.yml` | Docker, `daemon.json`, группа `docker` для администратора |

## Переменные

| Переменная | Описание | Значение по умолчанию |
| --- | --- | --- |
| `server_base_timezone` | Часовой пояс | `Europe/Moscow` |
| `server_base_admin_user` | Пользователь-администратор | `ops` |
| `server_base_admin_ssh_keys` | Публичные SSH-ключи администратора | `[]` |
| `server_base_lock_root_password` | Заблокировать пароль root | `true` |
| `server_base_packages` | Базовые пакеты | `ca-certificates curl gnupg htop jq rsync vim` |
| `server_base_security_packages` | Пакеты защиты и аудита | `apparmor apparmor-utils chrony needrestart lynis debsums apt-show-versions libpam-tmpdir libpam-pwquality` |
| `server_base_login_defs` | Параметры `/etc/login.defs`, словарь | umask 027, срок пароля 365 дней, раунды SHA-crypt |
| `server_base_login_banner` | Текст баннера при входе | `Authorized access only. All activity is logged.` |
| `server_base_removed_packages` | Пакеты, которые удаляются вместе с конфигами | `telnet rsh-client talk avahi-daemon cups rpcbind nfs-common xinetd` |
| `server_base_ssh_allow_tcp_forwarding` | Проброс портов в SSH: `no`, `local`, `yes` | `local` |
| `server_base_ssh_client_alive_interval` | Интервал проверки SSH-сессии, секунды | `300` |
| `server_base_ssh_client_alive_count_max` | Пропущенных проверок до разрыва | `2` |
| `server_base_ssh_min_moduli_bits` | Минимальный размер DH-модуля | `3071` |
| `server_base_firewall_allowed_tcp` | Открытые TCP-порты, кроме SSH | `80 443` |
| `server_base_firewall_allowed_udp` | Открытые UDP-порты (HTTP/3) | `443` |
| `server_base_firewall_ssh_sources` | Адреса, с которых разрешён SSH. Пусто — отовсюду с ограничением частоты | `[]` |
| `server_base_fail2ban_bantime` | Первый бан | `1h` |
| `server_base_fail2ban_maxretry` | Попыток до бана | `5` |
| `server_base_fail2ban_recidive_bantime` | Бан повторных нарушителей | `1w` |
| `server_base_upgrade_on_run` | Ставить накопившиеся обновления при запуске роли | `true` |
| `server_base_unattended_reboot` | Перезагружать после обновления ядра | `false` |
| `server_base_unattended_reboot_time` | Время перезагрузки | `04:00` |
| `server_base_sysctl` | Параметры ядра, словарь | см. `defaults/main.yml` |
| `server_base_blacklisted_modules` | Запрещённые модули ядра | см. `defaults/main.yml` |
| `server_base_auditd_enabled` | Ставить auditd | `true` |
| `server_base_journald_max_use` | Предел размера журнала | `1G` |
| `server_base_docker_enabled` | Ставить Docker | `true` |
| `server_base_docker_default_bind_ip` | Адрес по умолчанию для опубликованных портов | `127.0.0.1` |
| `server_base_docker_log_max_size` | Размер файла лога контейнера | `20m` |
| `server_base_docker_log_max_file` | Сколько файлов лога хранить | `3` |

## Теги

| Тег | Описание |
| --- | --- |
| `server_base` | Все задачи роли |
| `server_base_packages` | Пакеты, службы, часовой пояс |
| `server_base_users` | Учётные записи и sudo |
| `server_base_ssh` | Настройки SSH |
| `server_base_kernel` | sysctl, модули, core dump |
| `server_base_firewall` | ufw и fail2ban |
| `server_base_audit` | auditd и journald |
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
        server_base_firewall_ssh_sources:
          - "198.51.100.7"
```

## Проверка результата

```bash
sudo lynis audit system --quick
sudo ausearch -k sshd --start today
sudo fail2ban-client status sshd
sudo ufw status verbose
```

Индекс защищённости Lynis до и после настройки удобно показывать клиенту в отчёте.

## Результат на чистом сервере

Debian 13 в Timeweb Cloud, 1 vCPU, 1 ГБ, Lynis 3.1.4:

| | До | После |
| --- | --- | --- |
| Индекс Lynis | 64 | 82 |
| Предупреждения | 3 | 1 |
| Рекомендации | 47 | 26 |

Оставшееся предупреждение `PKGS-7388` ложное: Timeweb подключает репозиторий безопасности через `mirror+file://`, и Lynis эту запись не распознаёт. Обновления безопасности при этом ставятся.

Остальные рекомендации касаются разделов диска (`/home`, `/var` отдельно), пароля на GRUB и ограничений systemd-юнитов. Разделы задаются при установке ОС у провайдера, пароль GRUB бесполезен на облачном сервере без физического доступа.

Повторный запуск роли ничего не меняет (`changed=0`), настройки переживают перезагрузку.
