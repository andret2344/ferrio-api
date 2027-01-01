---
paths:
  - "migrations/**"
  - "Dockerfile"
  - "compose.yaml"
  - "docker/**"
  - ".dockerignore"
  - ".github/**"
  - "composer.json"
  - "config/packages/**"
  - "DEPLOY.md"
  - "docs/**"
---

## Deploy

Production is a Docker Compose stack (`Dockerfile`, `docker/compose.prod.yaml` - installed on the server as
`/opt/docker-images/ferrio-api/compose.yaml`; the root `compose.yaml` is only the local dev database): php-fpm
and nginx images from GHCR behind host Apache, and MySQL 9.7 as the stack's own `database` service (data in
the `database_data` volume, credentials in the server-only `db.env`). `DEPLOY.md` is the deploy guide
(its "Server from scratch" section is the full server setup), `docs/database-migrations.md` the procedure
for every schema change (with a catalog of changes and their expand/contract phases). CI publishes releases but never deploys: on every push to `main` the `image` job `needs:`
every check, builds both images tagged with the commit SHA and prints the deploy command on the run's
summary page. GitHub holds no key to the server - the deploy is
`sudo /opt/docker-images/ferrio-api/deploy.sh <sha>` run by hand there. Every Docker stack on the VPS lives
under `/opt/docker-images/<stack>`. `docker/deploy.sh` accepts only a full commit SHA, migrates from the new image while
the old release serves (with a `mysqldump` first when anything is pending) and only then runs `up -d`.

Consequences for code:

- **Migrations must be additive** - the old release runs on the new schema for a few seconds, and a rollback
  to an older image never undoes a migration. Destructive changes go expand/contract across two or three deploys - follow
  `docs/database-migrations.md` and its catalog whenever a mapping changes, and check every `diff` by hand (a
  renamed property comes out as `DROP` + `ADD`).
  The `destructive-migrations` job (`.github/scripts/check-destructive-migrations.php`) fails on `DROP` of a
  table/column, `RENAME`, `CHANGE`, `MODIFY` and `ADD ... NOT NULL` without `DEFAULT` in `up()` of any
  migration after its `BASELINE`, unless the file carries `// destructive-migration: <reason>`. Keep one
  table per migration: MySQL DDL is not transactional. A hand-written migration extends
  `App\Migration\NonTransactionalMigration`; `transactional: false` in the config only shapes generated
  ones, and without either Doctrine logs an "already committed" deprecation on every deploy.
- There is no CI job running the migrations on MySQL: the first migration renames tables that predate
  Doctrine, so they cannot run on an empty database.
- The image is built `--no-dev`: a package production code uses must be in `require`, never `require-dev`
  (`symfony/http-client` had to move for this), and `config/packages/` files that only make sense in one
  environment need a `when@<env>` guard, because the Kernel imports that whole directory in every
  environment (`services_test.yaml` registers `tests/Fixture/`, absent from the image).
- `when@prod` in `framework.yaml` trusts `PRIVATE_SUBNETS` as proxies (Apache + nginx in front of php-fpm)
  and keeps sessions in `var/sessions`, a named volume, so a deploy does not log the admin out. `var/log`
  is a volume too, for `reports.log` and `ai_usage.log`; every other log goes to stderr.
- php-fpm runs two pools (`docker/php/zz-ferrio-pools.conf`): `www` (port 9000, `/v<N>/` only) and `admin`
  (9001, everything else - panel, login on `/`, `/agent`); nginx picks one by `map $request_uri`. A new public
  route outside `/v<N>/` would land on `admin` - widen the map. A new pool needs `clear_env = no`, or it loses
  the secrets from the environment.
- nginx gzips JSON under `/v<N>/` only (its own `location` in `docker/nginx/default.conf`, apart from the one for
  the panel): a FastCGI change that should cover the whole app goes into both.
- The images are public: `.dockerignore` must keep anything secret out of the build context.
