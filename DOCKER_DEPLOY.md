# Multi-Container Docker + Reverse Proxy Deployment Guide

This project uses a **3-container Docker Compose stack** with health-checked `depends_on` ordering:

```text
Internet (Ports 80 / 443)
        │
        ▼
  [proxy] Caddy 2  ── depends_on: app (service_healthy)
        │  (private Docker network: aip_internal)
        ▼
  [app] PHP 8.2 + Apache  ── depends_on: db (service_healthy)
        │  (private Docker network: aip_internal)
        ▼
  [db] MariaDB 10.11  (persistent volume: db_data)
```

### How `depends_on` Works Here
1. **`db` starts first** and initializes `annual_investment_program_ledger.sql` on first run. Docker checks its health until MariaDB accepts connections.
2. **`app` waits until `db` is healthy**, then starts PHP/Apache connected to `AIP_DB_HOST=db`. Docker verifies `login.php` responds.
3. **`proxy` waits until `app` is healthy**, then opens ports `80` and `443` and forwards traffic to `app:80` with `X-Forwarded-Proto` and `X-Forwarded-For` headers (so HTTPS session cookies work automatically).

Only **`proxy`** is exposed to the outside world. Both `app` and `db` stay isolated inside the `aip_internal` network.

---

## Prerequisites
- **Local:** [Docker Desktop](https://www.docker.com/products/docker-desktop/)
- **Cloud VM (Ubuntu/Debian):** Docker Engine + Docker Compose plugin (`docker compose version`)

---

## Step 1: Create Your `.env` File
Copy `.env.example` to `.env`:

- **Windows PowerShell:**
  ```powershell
  Copy-Item .env.example .env
  ```
- **Linux / macOS:**
  ```bash
  cp .env.example .env
  ```

Edit `.env` and set strong passwords:
```env
# Use :80 for local testing, or your domain (e.g. aip.yourdomain.gov.ph) in the cloud for auto-HTTPS
APP_DOMAIN=:80

MYSQL_ROOT_PASSWORD=your_strong_root_password
AIP_DB_NAME=annual_investment_program_ledger
AIP_DB_USER=aip_user
AIP_DB_PASSWORD=your_strong_app_password
AIP_DEBUG=0
```

> **Note:** `.env` and `config.local.php` are excluded from Git and Docker images so credentials stay private.

---

## Step 2: Build and Start All Containers
Run from the project root:

```bash
docker compose up -d --build
```

Check that all 3 containers started and became healthy:
```bash
docker compose ps
```

---

## Step 3: Run Schema Migrations (Recommended)
Apply any incremental schema updates after the stack is up:

```bash
docker compose exec app php migrate.php
```

Now open the app:
- **Local:** `http://localhost`
- **Cloud (with domain):** `https://your-domain.com`

---

## Cloud Deployment (Automatic HTTPS)
1. Provision a cloud VM (e.g., DigitalOcean, AWS EC2, Azure VM, Vultr) with ports **80** and **443** open in the firewall/security group.
2. Point your domain's **A record** (e.g., `aip.yourdomain.gov.ph`) to the VM's public IP address.
3. Clone this repo onto the VM and create `.env` with:
   ```env
   APP_DOMAIN=aip.yourdomain.gov.ph
   ```
4. Start the stack:
   ```bash
   docker compose up -d --build
   docker compose exec app php migrate.php
   ```
   Caddy will automatically obtain and renew a free Let's Encrypt SSL certificate and redirect HTTP → HTTPS.

---

## Useful Operations

### View Logs
```bash
docker compose logs -f
docker compose logs -f app
docker compose logs -f proxy
```

### Deploy Code Updates
```bash
git pull
docker compose up -d --build
docker compose exec app php migrate.php
```

### Backup the Database
```bash
docker compose exec db sh -c 'mysqldump -u"$MARIADB_USER" -p"$MARIADB_PASSWORD" "$MARIADB_DATABASE"' > backup_$(date +%F).sql
```

### Restore the Database
```bash
docker compose exec -T db sh -c 'mysql -u"$MARIADB_USER" -p"$MARIADB_PASSWORD" "$MARIADB_DATABASE"' < backup_YYYY-MM-DD.sql
```

### Stop the Stack
```bash
docker compose down
```
*(Your database data stays safe in the `db_data` volume unless you explicitly pass `-v`.)*
