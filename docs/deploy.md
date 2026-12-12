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
| scheduler | `/entrypoint.sh scheduler` | – | `schedule:work` |

Deploy `web` first so migrations exist before `queue`/`reverb` start (they restart on failure until then).

## Domains (Traefik)

- `pos.example.com` -> web, port 8080, HTTPS.
- Reverb: a domain (e.g. `ws.example.com`) -> reverb, port 8081, HTTPS. Traefik terminates TLS and proxies websockets automatically, so the browser connects with `wss://ws.example.com:443`.

## Environment (all services)

```
APP_NAME="Maple POS"
APP_ENV=production
APP_DEBUG=false
APP_KEY=base64:...            # php artisan key:generate --show
APP_URL=https://pos.example.com
APP_TIMEZONE=Asia/Jakarta
TRUSTED_PROXIES=*             # default; Traefik is the only way in (port 8080 is not published). Or a comma list of the docker network CIDR.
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
php artisan db:seed --force
```

It seeds permissions, units, categories and the Owner from `OWNER_USERNAME` / `OWNER_PIN` (idempotent).

## Volumes and backups

- Mount a volume at `/var/www/html/storage/app/public` on `web` so uploads survive redeploys.
- Daily DB backup: use Dokploy's Postgres backup schedule, or cron on the host:
  `docker exec <postgres-container> pg_dump -U <user> -Fc maple_pos > /backups/maple_pos_$(date +%F).dump`
