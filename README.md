# Maple POS

Point-of-sale for a board game cafe. Laravel + Inertia React (TypeScript, Tailwind v4, shadcn), Postgres, Pest.

## Setup

```bash
cp .env.example .env && php artisan key:generate
composer install && npm install
docker compose up -d          # Postgres 17 on port 5434 (maple_pos + maple_pos_test)
php artisan migrate
herd link maple-pos           # http://maple-pos.test
npm run dev
```

## Tests

```bash
npx playwright install chromium   # once
npm run build                     # browser tests need built assets
php artisan test                  # Unit + Feature + Browser, on the maple_pos_test database
```

Design and plan: `docs/`.
