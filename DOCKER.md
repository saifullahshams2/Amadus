# Running Amadus with Docker

Amadus is packaged as a lightweight **Alpine-based PHP 8.5 + Nginx** container image listening on port **9090**.

- **Image:** `ghcr.io/saifullahshams2/amadus:v0.2.2`
- **Runtime:** PHP 8.5 FPM + Nginx (Alpine Linux)
- **Default Port:** `9090`
- **Default Database:** SQLite (zero configuration), with **MySQL 8.0+** supported as a second option
- **Reverse Proxy Ready:** `TRUSTED_PROXIES=*` is enabled by default so you can place any reverse proxy (Nginx, Caddy, Traefik, Cloudflare, Pangolin, etc.) in front of port `9090` without extra container configuration.

---

## Quick Start (SQLite — Default)

Run Amadus with persistent volumes for storage and the SQLite database:

```bash
docker run -d \
  --name amadus \
  -p 9090:9090 \
  -v amadus_storage:/var/www/html/storage \
  -v amadus_database:/var/www/html/database \
  --restart unless-stopped \
  ghcr.io/saifullahshams2/amadus:v0.2.2
```

Then open `http://your-server-ip:9090` in your browser. You will be automatically redirected to the `/install` wizard to complete setup (keep SQLite selected, or switch to MySQL) and create your account.

---

## Using Docker Compose

1. Download [`docker-compose.yml`](docker-compose.yml):
   ```bash
   curl -O https://raw.githubusercontent.com/saifullahshams2/Amadus/main/docker-compose.yml
   ```
2. Start the container:
   ```bash
   docker compose up -d
   ```
3. Open `http://localhost:9090` (or your domain via reverse proxy) to complete the `/install` wizard.

---

## Using MySQL (2nd Option)

You can connect Amadus to an external MySQL/MariaDB server or uncomment the `mysql` service in [`docker-compose.yml`](docker-compose.yml):

- **Via the `/install` wizard:** Choose **MySQL** in Step 2 and enter your database host, port, database name, username, and password.
- **Via environment variables:** Pass `DB_CONNECTION=mysql`, `DB_HOST`, `DB_PORT=3306`, `DB_DATABASE`, `DB_USERNAME`, and `DB_PASSWORD` to the container.

---

## Reverse Proxy

The container listens on plain HTTP port `9090` and trusts standard `X-Forwarded-*` headers (`X-Forwarded-Proto`, `X-Forwarded-Host`, `X-Forwarded-For`) out of the box. Point any reverse proxy directly to `http://<container-or-host>:9090` — no extra reverse proxy config is required inside the container.

---

## Building Locally

```bash
docker build -t amadus:v0.2.2 .
```
