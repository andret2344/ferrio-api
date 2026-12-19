# Deploying ferrio-api

Production is a Docker Compose stack on the VPS, defined in `docker/compose.prod.yaml` (installed on
the server as `compose.yaml`): php-fpm plus nginx, both pulled from GHCR, and MySQL 9.7 as the
stack's own `database` service, its data in the `database_data` volume. Host Apache terminates TLS
and reverse-proxies to nginx on `127.0.0.1:8081`. Nothing is built on the server.

CI publishes releases, it never deploys them. Every push to `main` runs every check (PHPUnit,
frozen contract fixtures, destructive migrations); when all are green it builds both images, pushes
them to GHCR tagged with the commit SHA, and prints the deploy command on the run's summary page.
Pull requests run the checks only. GitHub holds no key to the server.

A deploy is that command, run on the server:

```bash
sudo /opt/docker-images/ferrio-api/deploy.sh <full commit sha>
```

`deploy.sh` pulls the release's images and, from the new image while the old release keeps
serving, checks for pending migrations. If there are any, it dumps the database and runs them. Only
then does it start the new release. If anything before that fails, production stays on the old
release. Afterwards open the site and log in - nothing tests the release for you.

Related document: [`docs/database-migrations.md`](docs/database-migrations.md) - how to write and
ship a database migration safely. Read it before any change to an entity's mapping.

## Rollback

Deploy an older commit (full SHA) the same way:

```bash
sudo /opt/docker-images/ferrio-api/deploy.sh <full commit sha>
```

Images of the last week are still local; older ones are pulled from GHCR again. A rollback never
undoes a migration - see the migrations guide for why that is safe.

## Operations

All commands from `/opt/docker-images/ferrio-api`.

```bash
docker compose logs -f php
```
```bash
docker compose logs -f nginx
```
```bash
docker compose exec php tail -n 100 var/log/reports.log
```
```bash
docker compose exec php bin/console doctrine:migrations:status
```

`docker/compose.prod.yaml` and `docker/deploy.sh` are **not** shipped by a deploy. When either changes in the repo,
copy it to the server again ("Files on the server" below).

## Server from scratch

For a rebuilt or new VPS. The database comes back from the newest nightly dump on Google Drive.
Placeholders: `<api host>` - the API's public host name; `<host>`, `<port>`, `<admin>` - the VPS, its
SSH port and your login on it; `<db>` - the database name; `<sha>` - the full commit SHA of the
release to run. Commands run on the server unless they say otherwise.

Needed first: Docker with Compose v2.24 or newer (`docker compose version`), and Apache serving
`<api host>` over TLS (certbot).

### Directory

```bash
sudo install -d -m 755 /opt/docker-images/ferrio-api
```

Everything in it belongs to root, and `deploy.sh` runs as root.

### Files on the server

From your machine, in the repository root:

```bash
scp -P <port> docker/compose.prod.yaml docker/deploy.sh <admin>@<host>:/tmp/
```

On the server:

```bash
sudo install -m 644 /tmp/compose.prod.yaml /opt/docker-images/ferrio-api/compose.yaml
```
```bash
sudo install -m 755 /tmp/deploy.sh /opt/docker-images/ferrio-api/deploy.sh
```

Check: `file /opt/docker-images/ferrio-api/deploy.sh` must not say "CRLF" - bash cannot run it then.

### Secrets

1. `db.env` - the stack's MySQL:

   ```bash
   sudo vim /opt/docker-images/ferrio-api/db.env
   ```

   ```bash
   MYSQL_ROOT_PASSWORD=<root password>
   MYSQL_DATABASE=<db>
   MYSQL_USER=<db user>
   MYSQL_PASSWORD=<password>
   ```
2. `secrets.env` - start from `secrets.env.dist` and fill every value in. `DATABASE_URL` takes the
   user, password and database from `db.env`. A new `APP_SECRET` logs every admin out once:
   `php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"`.

   ```bash
   sudo vim /opt/docker-images/ferrio-api/secrets.env
   ```

   When `FIREBASE_CREDENTIALS` is a file, copy it to `/opt/docker-images/ferrio-api/firebase.json`
   readable by the container user only (`sudo install -o root -g 33 -m 640 <file> ...`), uncomment
   its volume in `compose.yaml` and set `FIREBASE_CREDENTIALS=/run/secrets/firebase.json`.
3. `deploy.env` - the database `deploy.sh` dumps before a migration:

   ```bash
   printf 'DB_NAME=<db>\nKEEP_BACKUPS=10\n' | sudo tee /opt/docker-images/ferrio-api/deploy.env
   ```
4. Lock them down:

   ```bash
   sudo chmod 600 /opt/docker-images/ferrio-api/db.env /opt/docker-images/ferrio-api/secrets.env
   ```

### Database

`compose.yaml` refuses to load without `IMAGE_TAG`, so set it first (`deploy.sh` rewrites the file
on every deploy):

```bash
echo "IMAGE_TAG=<sha>" | sudo tee /opt/docker-images/ferrio-api/.env
```
```bash
cd /opt/docker-images/ferrio-api && sudo docker compose up -d database
```

Wait until `sudo docker compose ps database` says `healthy`. On first start the image creates
`<db>` and its user from `db.env`. Then load the newest dump from `gdrive:backups/ferrio`
(downloaded to `/tmp/<dump>.sql.gz`):

```bash
cd /opt/docker-images/ferrio-api && gunzip -c /tmp/<dump>.sql.gz | sudo docker compose exec -T database sh -c 'exec mysql -uroot -p"$MYSQL_ROOT_PASSWORD" "$MYSQL_DATABASE"'
```

### First deploy

The images on GHCR are public, so the server needs no registry login. (A package created anew
starts private: GitHub -> Packages -> the package -> Package settings -> Change visibility.)

```bash
sudo /opt/docker-images/ferrio-api/deploy.sh <sha>
```

It ends with `Release <sha> is live`, the stack listening on `127.0.0.1:8081`.

### Apache

```bash
sudo a2enmod proxy proxy_http headers
```

In the `*:443` vhost of `<api host>` (with certbot usually a separate `...-le-ssl.conf`), next to
`ServerName`, the TLS lines and the logs, and with no `DocumentRoot`:

```apache
ProxyPreserveHost On
ProxyPass        / http://127.0.0.1:8081/
ProxyPassReverse / http://127.0.0.1:8081/
RequestHeader set X-Forwarded-Proto "https"
```

`ProxyPreserveHost` keeps the public host name in generated URLs; `X-Forwarded-Proto` makes Symfony
see the request as HTTPS, so login redirects stay on https and the session cookie keeps its Secure
flag. The `*:80` vhost only redirects, and certbot renewals go through it.

```bash
sudo apache2ctl configtest
```
```bash
sudo systemctl reload apache2
```

### Nightly backup

`/usr/local/sbin/backup-ferrio.sh` dumps the database from the `database` service of the
`ferrio-api` Compose project (and onepixel's from host MySQL) and uploads it to Google Drive with rclone, keeping 14 days. A copy
lives in `docker/backup-ferrio.sh`: a change made on the server goes into the repository, and a
change made here is copied to the server, as with `deploy.sh`. It runs from root's crontab:

```
30 3 * * * /usr/local/sbin/backup-ferrio.sh >> /var/log/mysql-backup-ferrio.log 2>&1
```

Two root-only files are not kept anywhere, so create them anew:

1. `/root/.config/rclone/rclone.conf` - the Drive OAuth token: `sudo rclone config`, naming the
   remote `gdrive`.
2. `/root/.config/backup-ferrio/healthcheck-url` - one line, the ping URL of the backup's check on
   healthchecks.io. Each run reports its result there, and the check alerts when a run fails or no
   ping arrives at all. Without the file the backup still runs, but nobody hears of a failure.

### Check

```bash
curl -sS -o /dev/null -w "%{http_code}\n" "https://<api host>/v3/holidays?lang=pl"
```

`200`, then log in at `https://<api host>/` and open a holiday and `/admin/stats`.
