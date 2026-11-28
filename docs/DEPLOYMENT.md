# Deployment & Operations

Laravel 10 + Filament + Livewire app, containerized and deployed with **Dokploy**.

---

## 1. How the container behaves

One image runs **nginx + php-fpm + queue worker + scheduler** (via supervisor).
On every start, [`docker/entrypoint.sh`](../docker/entrypoint.sh) does:

| Boot                     | What happens                                                            |
| ------------------------ | ---------------------------------------------------------------------- |
| **First boot** (empty DB) | Imports the seed dump → runs `php artisan migrate` (only newer files run) |
| **Every redeploy**        | Skips the import → runs `php artisan migrate` (only *pending* migrations) |

"Empty DB" is detected by the absence of the `migrations` table. Because the
seed dump already contains the `migrations` table with its rows, migrations you
add *after* the dump was taken are the only ones that ever run on redeploys.
**Seeding never repeats** and existing data is never overwritten.

> To add a schema change in the future: commit a new migration file. The next
> redeploy runs it automatically. No manual DB steps.

**Forcing a re-seed (`FORCE_SEED`).** The auto-seed only runs on a truly empty
DB. If a database got half-initialized (e.g. migrations ran before the seed
file was mounted, so you have tables but no data), set the env var
`FORCE_SEED=true` on the app and redeploy. It **drops all tables** and re-imports
the dump for a clean slate — so it is **destructive**; use it only on dev or
during first-time recovery, and **remove the var afterward** so a later redeploy
never wipes real data.

---

## 2. Seeding

The prod and dev databases were seeded once from the original dump during
initial setup, and that dump was then **removed from the repo/history** — no
production data lives in git anymore. The seeding *plumbing* stays in place so a
brand-new environment can still be bootstrapped:

The entrypoint imports a dump only on a **fresh** DB (no `migrations` table). It
looks for one, in order:
1. `SEED_FILE=/path` (explicit override)
2. a mount at `/var/www/seed/init.sql` or `/var/www/seed/init.sql.gz`
3. a bundled `database/seed/init.sql[.gz]` (not committed by default)

**To bootstrap a new environment**, pick one:
- **Mount** the dump at `/var/www/seed/init.sql[.gz]` for the first deploy (then
  remove the mount), **or**
- temporarily drop `init.sql.gz` into `database/seed/` and deploy (then remove it
  again — remember it's production PII), **or**
- import manually via the DB terminal / `php artisan db:seed` (`SqlDumpSeeder`
  imports a dump from `database/seed/` when present).

`FORCE_SEED=true` forces a clean re-import on an already-initialized DB
(destructive — see §1).

---

## 3. Local development

```bash
cp .env.docker.example .env.docker
# set APP_KEY:  php artisan key:generate --show   (paste into .env.docker)
docker compose up --build
```

- App:      http://localhost:8080
- Mailpit:  http://localhost:8025
- DB:       localhost:3307 (MariaDB)

The first `up` imports the seed dump. To start over from scratch:
`docker compose down -v` (wipes the DB volume) then `up` again.

---

## 4. Dokploy setup

### 4a. Create the database (managed service)
1. **Create → Database → MariaDB** (v11).
2. Note the internal host, database name, user, password.

### 4b. Create the application
1. **Create → Application**, source = this GitHub repo.
   - **prod** app → branch `main`
   - (optional) **staging** app → branch `dev`
2. Build type: **Dockerfile** (`./Dockerfile`).
3. **Port:** the container listens on **80** (Dokploy's default Target Port), so
   just attach your domain — no port change needed.

### 4c. Environment variables
Paste from `.env.docker.example`. Minimum required:

```
APP_ENV=production
APP_DEBUG=false
APP_KEY=base64:...            # php artisan key:generate --show
APP_URL=https://your-domain
DB_CONNECTION=mysql
DB_HOST=<dokploy-mariadb-host>
DB_PORT=3306
DB_DATABASE=<db>
DB_USERNAME=<user>
DB_PASSWORD=<password>
LOG_CHANNEL=stderr
```

> **APP_KEY must be stable.** Generate it once and keep it. Changing it
> invalidates existing sessions and any encrypted values. The container refuses
> to start without it.

### 4d. First deploy
For a **new** environment that needs the initial data, provide a dump first
(see §2 — mount it or drop it in `database/seed/`), then **Deploy**. On a fresh
DB the logs show: `Fresh database detected` → `Importing seed dump: ...` →
`Running migrations`. Afterwards, remove the dump.

The existing prod & dev DBs are already seeded, so their redeploys just run
`migrate` — nothing to do here.

### 4e. Persist uploads
User uploads (ticket photos) live in `storage/app/public`. Add a **persistent
volume** on the app service mounted at:

```
/var/www/html/storage/app/public
```

so uploads survive redeploys.

### 4f. Aplikasi Web (hosted HTML apps)
IT staff upload HTML apps at `/kelola-aplikasi`; each is served at
`/{category}/{year}/{slug}/`. Their files are stored **in the database**
(`hosted_apps`, `hosted_app_files`), not on disk, so no extra volume is needed
and they can never be fetched around the access check (unlike files under
`/storage`). The migration only adds those two tables.

`docker/nginx.conf` has a `location` that sends `/{category}/{year}/{slug}/{file}`
to Laravel. It must stay **above** the static-asset regex: without it, an app's
images/JS 404 in nginx before Laravel sees them.

#### App databases (replacing Supabase)
**Each app chooses** where its data lives (Upload / Edit form → section 2
"Database"), and can change it later both ways:
- **Supabase (sesuai HTML):** RENTAK only serves the files; the app calls
  whatever its HTML calls (its developer's Supabase, another backend, or
  none). Nothing else is set up. This is the default.
- **Database RENTAK:** the app's tables, rows and logins live in RENTAK's
  database, filled from the developer's SQL file (optional; without one it
  starts empty), and the HTML's Supabase addresses are switched to it.

Going back to Supabase only turns the switch off: the RENTAK data stays and
is used again if RENTAK is chosen later; data entered meanwhile on either
side is not copied to the other. Moving an app to RENTAK runs the firewall
check first (below) and warns that data already in Supabase does not move by
itself (move it with the Database tab's import first). The app list shows
"Database RENTAK" or "Database RENTAK disiapkan · belum dipakai".

Apps written for Supabase (SIMPATI) reach their RENTAK database at
`/{category}/{year}/{slug}/_db`, which answers in Supabase's formats
(Kelola Aplikasi → app → **Database** for tables, accounts and imports).

- **Switch "Pakai Database RENTAK"** (Database → 1): while on, the app's
  Supabase / `*.workers.dev` addresses are replaced by its `_db` address as
  the files are served. The stored HTML never changes, so new versions can be
  uploaded as-is and turning the switch off goes straight back to Supabase.
  Enabling the database does *not* move the app; the switch does. Order:
  enable → import from Supabase → check accounts → switch on.
- Without the switch, the app's config line can be changed by hand instead:
  `const SB_DIRECT=new URL('_db',location.href).href, SB_PROXY=SB_DIRECT, SB_KEY='rentak';`.

- Migration `2026_11_27_000002` only **adds** tables (`hosted_app_tables`,
  `hosted_app_rows`, `hosted_app_users`, `hosted_app_refresh_tokens`,
  `hosted_app_snapshots`) and two columns on `hosted_apps`. Verified against a
  copy of the production dump: every existing table identical afterwards,
  rollback restores it exactly.
- App rows are JSON documents, so an app adding columns/tables never needs a
  migration. The app's server logic (SIMPATI numbering, user functions,
  triggers) is PHP: `app/Services/HostedDb/Packs/`.
- **Data safety:** uploading a new HTML version never touches data, and an
  automatic copy is saved first. "Simpan Data Prod" saves copies by hand;
  copies can be downloaded or restored. All of it lives in the RENTAK DB, so
  the DB backups cover it too.
- **WAF:** `_db` calls carry PostgREST-style queries (`?select=*&kunci=like.desk:%`,
  `order=…`) and users' free text, which a WAF may mistake for SQL injection.
  **Check it from the app's Database page → "Cek firewall"** (run on each
  domain: dev goes through SafeLine, prod through Cloudflare). It sends the
  usual kinds of calls to `…/_db/cek-firewall/…`, which reads and writes
  nothing; it also runs by itself before the switch is turned on. If anything
  is blocked, exempt `_db` and check again:
  - Cloudflare: Security → WAF → Custom rules → *URI Path* contains `/_db/`
    → action **Skip** (managed rules).
  - SafeLine: the app's custom rules → *URL path* contains `/_db/` → **Allow**.

  Exempting `_db` is safe: that code never puts request text into SQL (rows
  are JSON documents; filters run in PHP, values are bound parameters), and
  every `_db` answer carries an `X-Rentak-Db: 1` header.
- **Importing from Supabase (Database → 5):** a PostgreSQL file (.sql /
  .sql.gz: an app's install script, or a pg_dump with COPY data and
  `auth.users`) is read without running it: tables, keys, defaults, unique
  columns, RLS policies → access rules, rows, and accounts with their password
  hashes. "Tambah & perbarui" works like re-running the script in Supabase's
  SQL editor; "Ganti seluruh data" makes the database exactly the file. The
  report (kept on the page) lists SQL functions the app's pack doesn't cover
  and writes the app makes that the imported rules would refuse.
- **New app in one step (Kelola Aplikasi → Upload):** choose "Database
  RENTAK", then HTML + SQL file (+ an optional first login account). The
  database is turned on (with the function
  pack matching the SQL's functions, if any), the file imported, and the HTML's
  Supabase addresses switched to it. All or nothing: a bad SQL file creates no
  app. **New version (Edit):** a new HTML never changes data; an SQL file there
  only *adds* (new tables, columns, rules, starter rows, accounts); existing
  rows and accounts are never changed, and a table's rules change only if the
  file sets its RLS/policies.
- **Moving SIMPATI:** import its install script
  (`00_instalasi_lengkap_gabungan_updated.sql`, from its developer), then its
  production data with the export SQL shown on the page, then turn the switch
  on. SIMPATI's functions, triggers and rules (`Packs/SimpatiPack.php`) follow
  that script; open question for its developer: the script lets admins only
  *update* `pengaturan`, while the app also inserts/deletes there.

---

## 5. Git workflow (dev → main)

- `dev`  — integration branch. Do work here (or in feature branches merged into `dev`).
- `main` — production. Dokploy's prod app auto-deploys on push/merge to `main`.

```bash
git checkout dev
# ...work...
git commit -am "feature: ..."
git push origin dev            # deploys to staging (if configured)

# promote to production
git checkout main
git merge --ff-only dev
git push origin main           # deploys to production
```

---

## 6. One-time history cleanup (already performed)

`vendor/`, `node_modules/`, and `public/build/` used to be committed (they were
commented out in `.gitignore`). They were purged from the **entire git history**
and the branches were force-pushed.

**Anyone with an existing clone must re-clone** (or reset to the rewritten
remote) — old local copies still contain the removed history and will conflict:

```bash
# discard local copy and get the clean one
git fetch origin
git reset --hard origin/main
```
