# Deploy on Dokploy

One Docker image (`Dockerfile` at the repo root) runs every role; the role is the container command.
Postgres is not in the image: use a Dokploy Postgres service.

## Services

Create the app from the GitHub repo with build type **Dockerfile**, then add the same image as four services (Dokploy "Application" per role, same repo/Dockerfile, different **Command**):

| Service | Command | Port | Notes |
|---|---|---|---|
| web | `/entrypoint.sh web` (default) | 8080 | health check `GET /up`; the only role that runs migrations, keep it at **1 replica** |
| reverb | `/entrypoint.sh reverb` | 8081 | websocket server |
| queue | `/entrypoint.sh queue` | – | `queue:work --tries=3` |
| scheduler | `/entrypoint.sh scheduler` | – | `schedule:work`. **Required** since Phase 3b (late-order, staff, supplier and daily-summary notices, attendance auto-close, notification pruning); one replica, no health check, same env as web. See `dokploy.md` section 6b |

Health check: the image has a built-in HEALTHCHECK on `http://127.0.0.1:8080/up`; it only fits `web`. For reverb/queue/scheduler disable the health check in Dokploy (or they show unhealthy).

Deploy `web` first so migrations exist before `queue`/`reverb` start (they restart on failure until then).

## Domains (Traefik)

- `pos.example.com` -> web, port 8080, HTTPS.
- Reverb: a domain (e.g. `ws.example.com`) -> reverb, port 8081, HTTPS. Traefik terminates TLS and proxies websockets automatically, so the browser connects with `wss://ws.example.com:443`. The PHP side publishes through the same ws domain (`/apps/{id}/events`), protected by `REVERB_APP_SECRET`.

## Environment (all services)

```
APP_NAME="Maple POS"
APP_ENV=production
APP_DEBUG=false
APP_KEY=base64:...            # php artisan key:generate --show
APP_URL=https://pos.example.com
APP_TIMEZONE=Asia/Jakarta     # default is Asia/Jakarta too; business-day logic depends on it
# TRUSTED_PROXIES defaults to the private ranges 10/8,172.16/12,192.168/16 (Docker networks); set a comma list to narrow it, or `*` to trust any caller (only if 8080 is never published).
SESSION_SECURE_COOKIE=true
LOG_CHANNEL=stderr
DB_CONNECTION=pgsql
DB_HOST=<dokploy postgres internal host>
DB_PORT=5432
DB_DATABASE=maple_pos
DB_USERNAME=...
DB_PASSWORD=...
SESSION_DRIVER=database
CACHE_STORE=database
QUEUE_CONNECTION=database
BROADCAST_CONNECTION=reverb
OWNER_USERNAME=...            # first Owner, used by db:seed
OWNER_PIN=123456              # exactly 6 digits
GEMINI_API_KEY=               # optional, web AND queue: Gemini words the Insights cards (dokploy.md 6c); empty = template texts
# GEMINI_MODEL=gemini-4-hydrogen

# Reverb server + what the PHP side uses to publish
REVERB_APP_ID=maple
REVERB_APP_KEY=<random>
REVERB_APP_SECRET=<random>
REVERB_HOST=ws.example.com    # public hostname
REVERB_PORT=443
REVERB_SCHEME=https
```

### Build args (web image build, baked into the JS)

`VITE_*` values are read by Vite at **build time**, so set them as Dokploy **Build Args**, not runtime env, and redeploy after changing them:

```
VITE_REVERB_APP_KEY=<same as REVERB_APP_KEY>
VITE_REVERB_HOST=ws.example.com
VITE_REVERB_PORT=443
VITE_REVERB_SCHEME=https
VITE_APP_NAME=Maple POS
```

The build downloads the Poppins font from Bunny, so the build host needs internet access.

## First deploy

After `web` is up (migrations ran), once, in the web container terminal:

```
su-exec www-data php artisan db:seed --force
```

It seeds permissions, units, categories and the Owner from `OWNER_USERNAME` / `OWNER_PIN` (idempotent).

## Locked out?

Five wrong PINs lock an account, and only an Owner can reset PINs, so a locked Owner needs the CLI. In the web container terminal:

```
su-exec www-data php artisan maple:unlock <username>
```

It clears the lock and the failed-attempt counter and writes a `user.unlocked` audit entry. Create two Owner accounts so one can reset the other.

## Volumes and backups

- Mount a volume at `/var/www/html/storage/app/public` on `web` so uploads survive redeploys.
- Daily DB backup: use Dokploy's Postgres backup schedule, or cron on the host:
  `docker exec <postgres-container> pg_dump -U <user> -Fc maple_pos > /backups/maple_pos_$(date +%F).dump`
