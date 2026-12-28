## Server Requirements

- PHP version `8.2` to `8.4` are supported, PHP version `≤ 8.1` is NOT supported. Please note that PHP needs to have the extensions `php-json`, `php-gd`, `php-bcmath`, `php-intl`, `php-openssl`, `php-mbstring`, `php-curl` and `php-xml` installed and enabled. An unstable master build can be downloaded in the releases section.
- MySQL `5.7` is supported, also MariaDB replacement `10.x` is supported and might offer better performance.
- Apache `2.4` is supported. Nginx should work fine too, see [wiki page here](https://github.com/opensourcepos/opensourcepos/wiki/Local-Deployment-using-LEMP).
- Raspberry PI based installations proved to work, see [wiki page here](<https://github.com/opensourcepos/opensourcepos/wiki/Installing-on-Raspberry-PI---Orange-PI-(Headless-OSPOS)>).
- For Windows based installations please read [the wiki](https://github.com/opensourcepos/opensourcepos/wiki). There are closed issues about this subject, as this topic has been covered a lot.

## Security Configuration

### Allowed Hostnames (REQUIRED for Production)

⚠️ **CRITICAL**: OpenSourcePOS validates the Host header to prevent Host Header Injection attacks (GHSA-jchf-7hr6-h4f3). **You MUST configure `app.allowedHostnames` for production deployments. If not configured, the application will fail to start.**

**Add to your `.env` file:**

```bash
# Comma-separated list of allowed hostnames (no protocols or ports)
app.allowedHostnames = 'yourdomain.com,www.yourdomain.com'
```

**For local development:**

```bash
app.allowedHostnames = 'localhost'
```

**If you see this error at startup:**

```text
RuntimeException: Security: allowedHostnames is not configured.
```

**Solution**: Add `app.allowedHostnames` to your `.env` file with your domain(s).

**Why this matters:**
- Prevents Host Header Injection attacks (GHSA-jchf-7hr6-h4f3)
- Ensures URLs are generated with the correct domain
- Security advisory: https://github.com/opensourcepos/opensourcepos/security/advisories/GHSA-jchf-7hr6-h4f3
- Fixes issue #4480: .env configuration now works via comma-separated values

### HTTPS Behind Proxy

If your installation is behind a proxy with SSL offloading, set:
```
FORCE_HTTPS = true
```

## Desktop install (recommended)

The easiest way to run BeamLink POS on your own Windows machine is the native desktop app. It bundles its own PHP runtime and its own portable MariaDB database — there is nothing to install or configure separately, and **no Docker is required**.

1. Download the latest Windows installer from the [GitHub Releases page](https://github.com/opensourcepos/opensourcepos/releases) (or from the build artifacts, if you build it yourself — see `installer/README.md`): `BeamLink POS Setup <version>.exe`
2. Install and launch "BeamLink POS" like any other desktop app.
3. On first launch, the app initializes its bundled MariaDB database, creates the `ospos` schema, and runs migrations automatically.
4. The setup wizard opens in your default browser so you can set the admin password and company details.
5. Done — the app manages starting and stopping its own database and web server every time you open/close it.

This is the right choice for a single POS terminal or a small shop running on one machine. For a multi-terminal setup where several machines need to share one database, or for a headless Linux server, use the manual or Docker install methods below instead.

## Local install (manual)

First of all, if you're seeing the message `system folder missing` after launching your browser, that most likely means you have cloned the repository and have not built the project. To build the project from a source commit point instead of from an official release check out [Building OSPOS](BUILD.md). Otherwise, continue with the following steps.

1. Download the a [pre-release for a specific branch](https://github.com/opensourcepos/opensourcepos/releases) or the latest stable [from GitHub here](https://github.com/opensourcepos/opensourcepos/releases). A repository clone will not work unless know how to build the project.
2. Create/locate a new MySQL database to install Open Source Point of Sale into.
3. Unzip and upload Open Source Point of Sale files to the web-server.
4. If `.env` does not exist, copy `.env.example` to `.env`.
5. Open `.env` and modify credentials to connect to your database if needed.
6. The database schema will be automatically created when you first access the application. Migrations run automatically on fresh installs.
7. Go to your install `public` dir via the browser.
8. Log in using
   - Username: admin
   - Password: pointofsale
9. If everything works, then set the `CI_ENVIRONMENT` variable to `production` in the .env file
10. Enjoy!
11. Oops, an issue? Please make sure you read the FAQ, wiki page, and you checked open and closed issues on GitHub. PHP `display_errors` is disabled by default. Create an` app/Config/.env` file from the `.env.example` to enable it in a development environment.

## Docker install (optional — self-hosted/server)

> **Note:** Docker is no longer the recommended way to run BeamLink POS on a single desktop machine — use the [Desktop install](#desktop-install-recommended) above instead, which bundles its own database and needs no containers at all. Docker remains a supported option for self-hosting on a Linux server or sharing one install across multiple terminals.

OSPOS can be deployed using Docker on Linux, Mac, and Windows. Locally or on a host (server).
This setup dramatically reduces the number of possible issues as all setup is now done in a Dockerfile.
Docker runs natively on Mac and Linux. Windows requires WSL2 to be installed. Please refer to the Docker documentation for instructions on how to set it up on your platform.

**Be aware that this setup is not suited for production usage! Change the default passwords in the compose file before exposing the containers publicly.**

Start the containers using the following command

```
    docker-compose up
```

### Nginx install using Docker

Since OSPOS version `3.3.0` the Docker installation offers a reverse proxy based on Nginx with a Let's Encrypt TLS certificate termination (aka HTTPS connection).
Let's Encrypt is a free certificate issuer, requiring a special installation that this Docker installation would take care of for you.
Any Let's Encrypt TLS certificate renewal will be managed automatically, therefore there is no need to worry about those details.

Before starting your installation, you should edit the `docker/.env` file and configure it to contain the correct MySQL/MariaDB and phpMyAdmin passwords (don't use the defaults!).
You will also need to register to Let's Encrypt. Configure your host domain name and Let's Encrypt email address in the `docker/.env` file.
The variable `STAGING` needs to be set to `0` when you are confident your configuration is correct so that Let's Encrypt will issue a final proper TLS certificate.

Follow local install steps, but instead use

```
    docker/install-nginx.sh
```

Do **not** use below command on live deployments unless you want to tear everything down. All your disk content will be wiped!

```
    docker/uninstall.sh
```

## Branches and head office

One install is **head office** and collects every shop's sales, stock, expenses, print jobs, laybys and cash-ups. Each shop runs its own install, sells without internet, and catches up when the line is back.

### 1. Head office

Branches must be able to reach head office, so it runs on a server. The desktop app only listens on its own computer and cannot be head office.

1. Point a domain name at the server and open ports 80 and 443.
2. Get the code, then run `composer install --no-dev` and `npm install && npm run build`.
3. Create `hq.env` next to `docker-compose.hq.yml`. Use your own long passwords, and `openssl rand -hex 32` for the encryption key. Never commit this file, and keep a copy somewhere safe.

    ```
    HQ_DOMAIN=pos.example.co.zw
    DB_PASSWORD=
    DB_ROOT_PASSWORD=
    ENCRYPTION_KEY=
    ```

4. Start it: `docker compose -f docker-compose.hq.yml --env-file hq.env up -d --build`
5. Sign in, change the admin password, and open **Branches > Connection > Make this head office**.

Not using Docker? Keep `php spark sync:worker` running with your service manager, or run `php spark sync:worker --once` every minute from cron.

### 2. Each branch

1. At head office: **Branches > Add branch**, then **Create key**. The key is shown once.
2. At the branch: install the desktop app, then **Branches > Connection > This is a branch**. Enter the head office address and the key.

The desktop app runs the sync worker itself. **Branches > Connection** shows when it last synced and how much is waiting.

### Good to know

- Head office owns the item list and prices. Items are matched by barcode, or by name when there is no barcode. Quantities always belong to the shop.
- Stock moves with **Branches > Stock transfers**. It leaves the sender's shelf at once and arrives when the other shop receives it.
- One key works on one computer. To replace a branch computer, restore its backup on the new one. A fresh install under the same key is refused, because its sale numbers would start again and overwrite the old sales.
- Set the same time zone in every install, under **Settings > Configuration > Localization**. A new install starts on Harare time; one that has already recorded sales keeps the time zone it had.
- Employees, customers and settings are not copied to other branches.

## ZIMRA fiscal receipts

Every sale and return can get a ZIMRA fiscal receipt with a QR code. It is off until you set it up under **Money > ZIMRA**. You need the **Configuration** permission.

1. Get a device from ZIMRA for **each till**: a device ID, a serial number and an activation key. Two systems must never share a device, because ZIMRA numbers its receipts in one sequence. Ask for a **test** device first.
2. Set `encryption.key` in `.env` and keep a copy. It protects the device's private key in the database.
3. Enter the device under **Money > ZIMRA**. The POS creates its own key and gets its certificate from ZIMRA. Going live needs `CI_ENVIRONMENT = production` and typing LIVE.
4. Give items an **HS code** (4 or 8 digits, 8 for zero-rated and exempt items), or set one default. Check that the VAT rate on your items is one ZIMRA lists for the device.
5. Switch it on. Keep `php spark sync:worker` running: it sends receipts, retries when there is no internet and closes the fiscal day.

**What gets a fiscal receipt:** everything, until you say otherwise. Untick categories under **Stock > ZIMRA fiscal receipt**, set it on a single item, or press **ZIMRA: yes/no** on a line at the till. Every line left off is listed on the ZIMRA page with the cashier's name.

Ring up returns by scanning the original receipt, because ZIMRA needs to know which sale is being credited. A sale with a fiscal receipt cannot be deleted. For testing without ZIMRA, `ZIMRA_TEST_URL` and `ZIMRA_TEST_CA` point the **test** system at the `zimra-fdms` simulator.

## Forgotten passwords

**Forgot password?** on the login screen works in two ways: a code sent to the person's own email, or an administrator who signs on the same screen. The code needs an SMTP server under **Settings > Configuration > Email** and an email address on the employee.

If the only administrator is locked out and email is not set up, run this on the POS computer, in the application folder:

    php spark admin:reset

It asks for an email address, which also becomes the username, and a new password.

## Moving from Retail Man POS

1. On the day you switch, stop selling on the old till and export its tables, so the quantities are right.
2. In the POS, open **Settings > Data tools** as an administrator. Choose the export's `stock.csv` and `sgroup.csv`, then press **Check the files**. Nothing changes yet.
3. Read the list of problems, check the VAT rate, type REPLACE STOCK and confirm. Items that are not in the file are taken off sale; sales, customers and reports stay. The stock from before is saved in `writable/backups`.
4. Set up ZIMRA after that.

Never put the export in the repository.

## Cloud install

If you choose DigitalOcean:
[Through this link](https://m.do.co/c/ac38c262507b), you will get a [**free $100, 60-day credit**](https://m.do.co/c/ac38c262507b). [Check the wiki](https://github.com/opensourcepos/opensourcepos/wiki/Getting-Started-installations) for further instructions on how to install the necessary components.
