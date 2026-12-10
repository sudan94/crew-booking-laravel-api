# Deploying to Railway

One Railway project with three services. Both app services build from the same `Dockerfile` in this repo.

| Service | What it runs |
|---|---|
| **MySQL** | Railway's MySQL database |
| **web** | FrankenPHP serving the API and GraphiQL on port 8080 (the image's default command) |
| **worker** | `php artisan queue:work`, which sends the queued `BookingConfirmed` emails |

Why there's no `railway.json`: see [DECISIONS.md](DECISIONS.md).

## 1. Project and database

1. Railway → **New Project** → **Deploy from GitHub repo** → pick this repo. That creates the first service. Rename it to `web`.
2. In the project: **+ Create** → **Database** → **MySQL**. Keep the name `MySQL`. The variable references below use it.

## 2. Variables

Generate an app key locally and keep the output: `php artisan key:generate --show`

Set these on **web** (Variables tab → Raw Editor):

```
APP_KEY=<the key you generated>
APP_URL=https://${{RAILWAY_PUBLIC_DOMAIN}}
DB_CONNECTION=mysql
DB_URL=${{MySQL.MYSQL_URL}}
QUEUE_CONNECTION=database
MAIL_MAILER=log
```

`APP_ENV=production`, `APP_DEBUG=false` and `LOG_CHANNEL=stderr` are already set in the Dockerfile.

If the MySQL service has a different name, change the `MySQL.` prefix. The dashboard autocompletes `${{`.

## 3. web service settings

- **Settings → Deploy → Pre-deploy command:** `app-predeploy`
  It runs `php artisan migrate --force` and then `php artisan app:seed-demo`, which seeds only an empty database. On the first deploy it creates the demo data (~60k bookings, about 10 s locally). Later deploys only migrate.
- **Settings → Deploy → Healthcheck path:** `/up`
- **Settings → Networking → Generate Domain.** The app listens on **8080**. If Railway doesn't pick that port by itself, set the domain's target port to 8080.

## 4. worker service

1. **+ Create** → **GitHub Repo** → the same repo. Name it `worker`.
2. Variables: the same as web, except `APP_URL`. Use the same `APP_KEY`.
3. **Settings → Deploy → Custom start command:** `php artisan queue:work --tries=3`
4. No pre-deploy command, no healthcheck and no domain.

## 5. Check it works

1. `https://<domain>/up` returns 200.
2. `https://<domain>/graphiql` loads, and the docs panel shows the schema.
3. In GraphiQL, log in:
   ```graphql
   mutation { login(email: "planner@example.com", password: "password") { token } }
   ```
   Add the header `{"Authorization": "Bearer <token>"}` and run `{ me { name role } }`.
4. Create a `CONFIRMED` booking. The worker's logs should show `BookingConfirmed ... DONE` and the email text.
5. Create the same booking again. Expect `extensions.code = "BOOKING_CONFLICT"`.

## Resetting the demo data

Anyone can change the demo data (see DECISIONS.md). To start over, run `php artisan migrate:fresh --force && php artisan app:seed-demo` from a shell on the web service.

## Tested locally, not yet on Railway

These were checked by simulating Railway in Docker:

- Railway's docs don't say whether the image's entrypoint runs for pre-deploy and start commands. The app works either way: the pre-deploy script, the web server and the worker were each run **without** the entrypoint, with a `DB_URL`-style connection and `MAIL_MAILER=log`.
- The pre-deploy script seeds the empty database (60,973 bookings), and the next run skips seeding.
