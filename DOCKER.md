# Running Amadus with Docker

Amadus is packaged as a lightweight **Alpine-based PHP 8.5 + Nginx** container image listening on port **9090**.

## Start from this checkout

```bash
docker compose up -d --build
docker compose exec amadus php artisan app:install
```

The service listens on port 9090 and stores its SQLite database and installation configuration on the Compose volumes. The CLI prompts for the account password.

For browser setup, supply a random `INSTALLER_TOKEN` in the Compose environment before starting the container. Open `/install` over HTTPS, enter `installer` as the username and the token as the password. Remove the token from the environment after provisioning.

## Upgrade an existing installation

Before replacing an older container, back up its database, storage volume, and current `/var/www/html/.env`. Copy that environment file into `/var/www/html/storage/installer/.env` on the persistent storage volume with owner-only permissions. It contains the key needed to read existing encrypted settings. Back up externally supplied environment settings separately.

If the old image contained an application key, treat that key as exposed. Rotate the application key and re-enter the SMTP credentials under the new key. Invalidate existing sessions and rotate any exposed SMTP credentials.

## MySQL and reverse proxies

Set the service environment variables `DB_HOST` and `DB_PORT` to the approved MySQL destination before opening the wizard. The connectivity check verifies server credentials. Completing installation creates the selected database when the account has permission.

Terminate public HTTPS at your reverse proxy. Set `TRUSTED_PROXIES` in the container environment to the addresses of the proxies you control and restrict direct access to port 9090.
