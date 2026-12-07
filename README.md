# Moodle Migrate

A small standalone PHP web app for copying selected courses from one Moodle site to
another using Moodle's native backup/restore. Built for Moodle 3.8 → 5.3.1, but the
remote helpers are version-tolerant.

The app does **not** require a Moodle plugin. It uploads short helper scripts over SSH,
runs them with the target/source site's own PHP CLI, and uses the Moodle core backup and
restore APIs.

## How it works

1. You configure SSH access to a source and a target Moodle site.
2. The app runs `remote/list_courses.php` on each site to cache the course catalogue
   (release, categories, visibility, and last-modified timestamp).
3. You select courses and queue migration jobs.
4. A CLI worker processes each job:
   - backup the course on the source (users included when supported),
   - download the `.mbz` to `data/backups/`,
   - optionally make a safety backup of an existing target course,
   - upload the `.mbz` to the target temp directory,
   - restore the course, matching by `shortname` and overwriting when enabled,
   - clean up remote files.

The web UI only queues and displays jobs. A worker process must be running.

## Requirements

- PHP 8.1+ (tested on PHP 8.5) with `pdo_sqlite`, `sodium`, `proc_open`.
- `ssh`, `scp`, and ideally `timeout` on the app server.
- `sshpass` only if you use SSH password authentication (key auth is recommended).
- A web server with `.htaccess` support (the bundled rules block `config/`, `src/`,
  `data/`, `bin/`, `remote/`, `tests/`, and `views/`).
- SSH access from the app server to both Moodle sites.
- On each Moodle site: PHP CLI and a user able to write to the configured temp
  directory and run Moodle CLI scripts. If Moodle files belong to another account,
  configure **run-as user** and a passwordless sudo rule.

## Setup

```sh
cp config/config.dist.php config/config.php
php -r 'echo base64_encode(random_bytes(32)), PHP_EOL;'   # put into app_secret
```

Edit `config/config.php`:

- set `app_secret` to the generated value (used to encrypt stored SSH secrets),
- optionally change `admin_user` and `admin_password_hash`,
- keep `db_path` and `data_dir` inside `data/`.

The database schema is created automatically on first boot. The default login is
`admin` / `admin`; **change it immediately** on the Settings page.

Make `data/` writable by the web user and the worker user. For example:

```sh
setfacl -R -m u:apache:rwX -m d:u:apache:rwX data
setfacl -R -m u:charlie:rwX -m d:u:charlie:rwX data
```

Serve the app from your document root. If another vhost is the default for the IP,
test with an explicit Host header (example for this deployment):

```sh
curl -I -H 'Host: cerberus' http://127.0.0.1/moodlemigrate/
```

## Configuring sites

On **Settings**, fill in for source and target:

- SSH host, port, username.
- **Moodle directory (dirroot)**: the directory containing `config.php`
  (Moodle 5.x may also keep a `public/config.php` wrapper; detection handles both).
- **config.php path** (optional): overrides auto-detection.
- PHP binary (for example `php` or `/usr/bin/php8.2`).
- Remote temp directory (default `/tmp`; must not contain spaces or shell characters).
- Authentication: private key path, pasted private key, or password.
- Host key policy: `accept-new` (default), `yes` (strict), or `no` (insecure).
- Sudo / run-as: use this when the SSH user is not the web server user. The app runs
  `sudo -n -u <user> ...`, so the SSH user needs passwordless sudo for that command.

Use **Test saved connection** after saving. It checks SSH, the remote PHP version, and
locates `config.php`. Then open **Courses** and sync each catalogue.

## Worker

Process all currently queued jobs once:

```sh
php bin/worker.php
```

Limit the number of jobs, run continuously, or set a wall-clock timeout:

```sh
php bin/worker.php --max=5
php bin/worker.php --loop --sleep=10
php bin/worker.php --loop --sleep=10 --timeout=3600
```

`--timeout=<seconds>` stops the worker gracefully before claiming the next job (`0` disables it). It does not kill an in-progress backup/restore.

Example systemd unit:

```ini
[Unit]
Description=Moodle Migrate worker
After=network.target

[Service]
User=charlie
WorkingDirectory=/var/www/moodlemigrate
ExecStart=/usr/bin/php bin/worker.php --loop --sleep=5
Restart=always

[Install]
WantedBy=multi-user.target
```

Logs are written to `data/logs/job-<id>.log` and also stored on the job record.

## Migration behaviour

- Courses are matched by `shortname` (case-insensitive).
- With **overwrite** enabled, an existing target course is restored with
  `TARGET_EXISTING_DELETING`; otherwise a new course is created in the configured
  category (or the lowest available category).
- **Safety backup** creates a target-side backup of the existing course before
  overwriting it and keeps it in `data/backups/`.
- **Keep backups** controls whether the downloaded source `.mbz` is retained after a
  successful restore.
- Source backups force `users`, `activities`, `blocks`, `filters`, `comments`,
  `completion`, `grade_histories`, `groups`, and `groupings` on where those settings
  exist. Logs are excluded. Restore forces `users`, `role_assignments`, `groups`, and
  `groupings` on where possible.

## Security

- Change the default administrator password immediately.
- Use HTTPS in front of the app.
- Keep `config/config.php` and `data/` out of web access (bundled `.htaccess` does this;
  verify your server honours it).
- SSH secrets are encrypted at rest with `app_secret`, but anyone who can read the
  config file and database can decrypt them. Restrict file permissions.
- Prefer dedicated SSH keys with limited privileges and a forced sudo rule over broad
  sudo access.
- `hostkey=no` disables host verification and is not recommended.

## Compatibility and troubleshooting

- **Moodle 5.x layout**: helpers locate `backup_includes.php` / `restore_includes.php`
  via `$CFG->libdir` first, then `$CFG->dirroot`, then `dirroot/public`. This covers the
  restructured layout where code moves under `public/`.
- **Missing plugins/activities on the target** can make a restore precheck fail. Install
  the same activity/resource plugins on the target, or remove the unsupported activities
  from the source course before backing it up.
- **Helper failed / connection refused**: check SSH from the app server, the PHP binary
  path, `config.php` detection, and the remote temp directory.
- **Permission errors writing Moodle temp dirs/dataroot** (e.g. “Can not create local file pool
  directories…”): run remote helpers as the Moodle file owner. In site settings set
  **Run as user** (and enable sudo with a passwordless rule), or SSH directly as that owner.
- **Password authentication**: install `sshpass` on the app server or switch to a key.
- **Strict host keys**: with `hostkey=yes`, the app stores host keys in `data/ssh/known_hosts`.
  Pre-seed that file (or connect once with `accept-new`) so both hosts are trusted.
- Always run a pilot migration on a copy/staging target before migrating production
  courses, especially across major Moodle versions.
