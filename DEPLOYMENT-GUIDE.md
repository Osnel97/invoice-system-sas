# Deploying Rafa Lifetime Group's Invoice System to the Cloud

This is a step-by-step runbook for moving the app off your local XAMPP install onto a real
cloud server, running it with **Docker** (an app container + a MariaDB container). It's written
so you can follow it top to bottom, running each command yourself via SSH - the same pattern
we've used for every migration script so far.

**Why Docker instead of installing Apache/PHP/MariaDB directly on the server:** the project now
ships with a `Dockerfile`, `docker-compose.yml`, and `docker/db-init/` scripts that fully
describe the stack. `docker compose up -d` builds and starts everything - correct PHP
extensions, correct Apache config, a fresh MariaDB with the schema and least-privilege user
already set up - in one command, instead of a long sequence of `apt install` and manual config
edits that can drift from what actually works on your machine. It also sidesteps the class of
problem you hit with the XAMPP MariaDB corruption: a container's database starts from a clean
data volume every time, and if it ever gets corrupted, the fix is "restore the volume from the
last backup," not "hunt for the right repair tool."

**Three things that will trip you up if you don't know about them going in** (all found the
hard way during local testing - see the full [Troubleshooting](#troubleshooting) section near
the end for the complete list):

1. **The MariaDB client tools got renamed.** Newer MariaDB images (11.x) don't ship `mysql`,
   `mysqladmin`, or `mysqldump` anymore - they're `mariadb`, `mariadb-admin`, and
   `mariadb-dump`. Every command in this guide already uses the new names. If you ever see
   `executable file not found in $PATH` when running a command against the `db` container,
   this is why.
2. **The app container's host port depends on the situation.** `docker-compose.yml` maps
   `"80:80"` right now (host port 80 -> container port 80), which is what you want for a quick
   local demo through a tool like ngrok. For the actual cloud server in this guide, you need
   `"8080:80"` instead, because Nginx (Step 5) needs port 80 for itself. **Check which one is
   set before you deploy** - see the callout in Step 4.
3. **If you're testing locally on Windows via WSL2/Docker Desktop**, expect occasional WSL
   integration or Docker Hub network hiccups that have nothing to do with this project's config.
   They're covered in [Troubleshooting](#troubleshooting) too.

## Why DigitalOcean over AWS, for this app specifically

Given the app is used internally by Rafa Lifetime Group's own staff (not resold to other
companies, no heavy public traffic), the deciding factors are cost predictability and
simplicity - and DigitalOcean wins on both for a workload this size:

- **Flat, predictable pricing.** A DigitalOcean "Droplet" (their name for a VPS) has one
  monthly price that includes CPU, RAM, SSD storage, and a generous bandwidth allowance. AWS's
  equivalent (EC2 + EBS storage + RDS + data transfer, billed separately) can produce a
  surprise bill if any one of those creeps up - exactly the "storage price issues" you flagged
  wanting to avoid.
- **No managed-database tax needed.** AWS pushes you toward RDS (a separate managed database
  service, often $15-30+/month on its own) for anything "production." DigitalOcean lets you run
  MySQL directly on the same small server as the app - completely fine for one company's
  internal invoicing tool - which keeps the whole stack on a single $12/month bill.
- **Simpler surface area.** AWS's IAM, VPCs, security groups, and dozens of adjacent services
  are built for large, complex infrastructures. For a single PHP+MySQL app, DigitalOcean's
  control panel gets you from zero to a running server in about 10 minutes, with far less to
  misconfigure.

AWS would make more sense if this ever became a multi-tenant product serving other contractors,
needed to scale elastically, or had to integrate with other AWS services already in use. None
of that applies here.

## Recommended plan and monthly cost

| Item | Choice | Cost |
|---|---|---|
| Droplet | Basic, 2 GiB RAM / 1 vCPU / 50 GiB SSD, Ubuntu 24.04 LTS | $12.00/mo |
| Automated backups (weekly, DigitalOcean-managed) | 20% of Droplet cost | $2.40/mo |
| Database | Self-hosted MariaDB on the same Droplet | $0 (included) |
| HTTPS certificate | Let's Encrypt (Certbot) | $0 |
| **Total** | | **~$14.40/mo** |

That's comfortably inside your $10-25/month budget, with room to spare. A domain name (e.g.
`invoices.rafalifetimegroup.co.tz`, or a subdomain of the existing site) is a separate ~$10-15/
**year** from a registrar, not a monthly cost, and isn't strictly required - you can run on the
Droplet's raw IP address if you'd rather skip it for now.

If this ever needs more headroom (heavier use, more staff, project photo uploads adding up),
the same Droplet can be resized up in place (to $18/mo, $24/mo, etc.) without rebuilding
anything - DigitalOcean lets you scale the same server rather than migrating to a new one.

---

## Optional: test it on your own computer first

Since the whole stack is now defined in `Dockerfile`/`docker-compose.yml`, you can try it on your
Windows machine before paying for a Droplet at all:

1. Install **Docker Desktop for Windows** (docker.com/products/docker-desktop), with the WSL2
   backend enabled.
2. Open a terminal (WSL or PowerShell) in `C:\NELLY\PROJECTS\SMART-BARBER\invoice-system` and
   run `docker compose up -d --build`.
3. Visit `http://localhost` if the compose file's port mapping is `"80:80"`, or
   `http://localhost:8080` if it's `"8080:80"` - see the callout above and in Step 4 for which
   one you want and when. Note: if XAMPP's Apache is also running, it's very likely already
   using port 80, and Docker will fail to bind with a "port is already allocated" error - stop
   XAMPP's Apache first, or use the `8080:80` mapping instead to avoid the conflict entirely.
4. `docker compose down` stops everything; add `-v` to also delete the database volume if you
   want to start completely fresh next time (needed if you change anything in `docker/db-init/`,
   since those scripts only run once against an empty volume).
5. First login on any fresh volume: `docker compose exec -T db mariadb -uroot
   -p"$(grep DB_ROOT_PASSWORD .env | cut -d= -f2)" invoice_system < insert-admin.sql` (edit the
   placeholder email in that file first). If you ever forget that password later, see
   [Recovering a lost password](#recovering-a-lost-password) below - it's designed to be
   unrecoverable by lookup, on purpose.

This is a good way to confirm the whole thing works before spending anything on a server. If
anything misbehaves along the way - Docker Desktop's WSL integration, network errors pulling
images, a container stuck "unhealthy" - jump to [Troubleshooting](#troubleshooting), all of it
was hit and solved once already.

---

## Step 1 - Create the Droplet

1. Sign up at digitalocean.com and add a payment method.
2. **Create -> Droplets.**
3. Image: **Ubuntu 24.04 (LTS) x64**.
4. Plan: **Basic -> Regular SSD -> $12/mo (2 GiB / 1 vCPU / 50 GiB SSD)**.
5. Datacenter region: pick whichever is closest to Dar es Salaam with good latency - usually
   Amsterdam or Frankfurt from East Africa (test both if unsure; DigitalOcean doesn't have an
   Africa region yet).
6. Authentication: choose **SSH Key**, not password. Follow DigitalOcean's prompt to generate
   one on your computer if you don't already have one - password-only root login is one of the
   most common ways small servers get compromised within days of going live.
7. Enable the **Backups** add-on in the creation screen (this is the +$2.40/mo line above).
8. Create the Droplet. You'll get a public IP address - that's your server's address for
   every step below.

## Step 2 - Lock down the server before installing anything

SSH in as root first: `ssh root@your_droplet_ip`

```bash
# Create a non-root user for day-to-day work - never operate as root directly
adduser deploy
usermod -aG sudo deploy

# Copy your SSH key to the new user too
rsync --archive --chown=deploy:deploy ~/.ssh /home/deploy

# Firewall: only allow SSH, HTTP, and HTTPS - nothing else reaches this server
ufw allow OpenSSH
ufw allow 80/tcp
ufw allow 443/tcp
ufw enable

# Automatic security patches, unattended, so known vulnerabilities get
# patched even if nobody logs in for a while
apt update && apt install -y unattended-upgrades
dpkg-reconfigure -plow unattended-upgrades

# fail2ban: bans an IP after repeated failed SSH login attempts
apt install -y fail2ban
systemctl enable --now fail2ban
```

From here on, log in as `ssh deploy@your_droplet_ip`, not root.

### Close the one gap application-level hardening couldn't reach

Earlier in this project we found that the login page has no protection against someone trying
many *different* email addresses from the same IP (only one account at a time gets locked out).
That's genuinely a server-level fix, not an app one - and it's a good one to set up now. The app
already writes every failed login to `auth-failures.log` in the app folder. Because
`docker-compose.yml` bind-mounts the whole project folder into the app container, that file
shows up on the **host** at `/opt/invoice-system/auth-failures.log` (once you've deployed the
project there in Step 4 below) exactly as if it weren't containerized at all - fail2ban runs on
the host and never needs to know Docker is involved:

```bash
cat > /etc/fail2ban/filter.d/invoice-login.conf << 'EOF'
[Definition]
failregex = FAILED_LOGIN ip=<HOST>
ignoreregex =
EOF

cat > /etc/fail2ban/jail.d/invoice-login.conf << 'EOF'
[invoice-login]
enabled = true
port = http,https
filter = invoice-login
logpath = /opt/invoice-system/auth-failures.log
maxretry = 8
findtime = 600
bantime = 1800
EOF

systemctl restart fail2ban
```

This bans an IP for 30 minutes after 8 failed logins in 10 minutes, no matter which account(s)
it was aimed at - closing the exact gap flagged during the app-level security review. (Run this
after Step 4, once the project folder actually exists at that path - `systemctl restart
fail2ban` is safe to re-run any time.)

## Step 3 - Install Docker

```bash
# Docker's official convenience script - installs Docker Engine and the
# "docker compose" plugin (the current, actively-maintained tool; not the
# older standalone "docker-compose" Python tool)
curl -fsSL https://get.docker.com | sudo sh
sudo usermod -aG docker deploy

# Log out and back in (or run `newgrp docker`) so the group change applies
```

Verify it worked: `docker --version` and `docker compose version` should both print something.

## Step 4 - Move the project over and start it

**Before you copy anything: check `docker-compose.yml`'s port mapping.** Open it and find the
`app` service's `ports:` line. For this cloud setup (Nginx reverse proxy in Step 5 needs port 80
for itself), it must read:

```yaml
    ports:
      - "8080:80"
```

If it currently says `"80:80"` (e.g. left over from local ngrok testing), change it back to
`"8080:80"` now, before deploying - otherwise Nginx won't be able to start in Step 5.

On your **local machine**:

```bash
scp -r "C:\NELLY\PROJECTS\SMART-BARBER\invoice-system" deploy@your_droplet_ip:/tmp/invoice-system
```

Back on the **server**:

```bash
sudo mkdir -p /opt/invoice-system
sudo chown deploy:deploy /opt/invoice-system
mv /tmp/invoice-system/* /opt/invoice-system/
mv /tmp/invoice-system/.env /opt/invoice-system/    # dotfiles need a separate mv - `*` doesn't match them
cd /opt/invoice-system

docker compose up -d --build
```

**What just happened:** Docker built the app image (Apache + PHP + the mysqli/gd/mbstring
extensions it needs), started a fresh MariaDB container, and - because that MariaDB container's
data volume was empty - automatically ran everything in `docker/db-init/` once: created the
schema, seed permissions/roles/service types, and the least-privilege `invoice_app` database
user. No manual phpMyAdmin import needed for a fresh install.

Check both containers are healthy: `docker compose ps` (both should show as `Up`, the db one as
`healthy` - this should take a few seconds, not minutes, if the healthcheck is behaving; see
[Troubleshooting](#troubleshooting) if `db` sits at "unhealthy"). Then create your admin login:

```bash
docker compose exec -T db mariadb -uroot -p"$(grep DB_ROOT_PASSWORD .env | cut -d= -f2)" invoice_system < insert-admin.sql
```

(Edit `insert-admin.sql`'s placeholder email to your real one *before* running this, same as the
local install. Note the client is `mariadb`, not `mysql` - see the callout at the top of this
guide.)

Visit `http://your_droplet_ip:8080` - you should see the login page.

### Migrating your EXISTING data instead of starting fresh

If you already have real invoices/customers in the XAMPP database and want to bring that data
over (rather than starting empty), skip relying on `docker/db-init/` for schema+seed data - it
only ever runs once, against an empty volume - and restore your export instead:

```bash
# On your local machine: phpMyAdmin -> Export -> Custom -> gzip compression -> download
scp invoice_system.sql.gz deploy@your_droplet_ip:/opt/invoice-system/

# On the server, with the containers already running from Step 4:
cd /opt/invoice-system
gunzip -c invoice_system.sql.gz | docker compose exec -T db mariadb -uroot -p"$(grep DB_ROOT_PASSWORD .env | cut -d= -f2)" invoice_system
```

Since your exported dump won't yet have the least-privilege `invoice_app` user (that only exists
locally, tied to your XAMPP MySQL instance, not exported with the data), also run:

```bash
docker compose exec -T db mariadb -uroot -p"$(grep DB_ROOT_PASSWORD .env | cut -d= -f2)" invoice_system < docker/db-init/02-db-security-setup.sql
```

And if your exported database predates the soft-delete/service-type changes, run `migrate.sql`
the same way before logging in. (If you're restoring into a *freshly built* Docker database
instead - one where `docker/db-init/01-database.sql` already ran - you can skip `migrate.sql`
entirely: that init file is kept in sync with the current `database.sql`, so a fresh volume
already has every column and table the app needs. `migrate.sql` only matters for catching up an
*existing* database that predates a change.)

## Step 5 - HTTPS (free, via Let's Encrypt), via a host-level Nginx reverse proxy

The app container listens on port 8080 (mapped from its internal port 80) - it's never meant to
face the internet directly. A small Nginx installed straight on the server (not containerized)
sits in front of it purely to terminate TLS and forward everything else through:

```bash
sudo apt install -y nginx certbot python3-certbot-nginx

sudo tee /etc/nginx/sites-available/invoice-system > /dev/null << 'EOF'
server {
    listen 80;
    server_name your-domain.com;

    location / {
        proxy_pass http://127.0.0.1:8080;
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
    }
}
EOF

sudo ln -s /etc/nginx/sites-available/invoice-system /etc/nginx/sites-enabled/
sudo rm -f /etc/nginx/sites-enabled/default
sudo nginx -t && sudo systemctl reload nginx

# Requires a domain's A record already pointed at the Droplet's IP
sudo certbot --nginx -d your-domain.com
```

Certbot edits the Nginx config to redirect HTTP to HTTPS and sets up auto-renewal - nothing else
to maintain. The `X-Forwarded-Proto` header set above is what lets the app correctly detect
HTTPS through the proxy, which is what the app's existing `Strict-Transport-Security` header
(already conditional on this in `db.php`) needs to start sending automatically.

Update the firewall from Step 2 now that Nginx (not the app container directly) faces port 80/443:
those rules already covered 80/443, so nothing more to change there - just note the app
container's port 8080 itself is never opened in `ufw`, so it's unreachable except through Nginx
or from the server itself.

---

## Step 6 - File size, compression, and storage cost

This is the part you specifically asked about. A few concrete things that keep both page load
times and your storage bill down:

**1. Turn on gzip compression for everything text-based.** Add this to the Apache config (or a
`.htaccess` in the app root):

```apache
<IfModule mod_deflate.c>
    AddOutputFilterByType DEFLATE text/html text/css text/plain text/xml
    AddOutputFilterByType DEFLATE application/javascript application/json
</IfModule>
```

CSS/JS/HTML typically shrink 60-80% over the wire with this on - it costs nothing and reduces
bandwidth usage against your Droplet's transfer allowance.

**2. Compress and resize images on upload, not just cap the file size.** Already implemented:
`settings.php`'s logo upload now calls a new `compress_image_file()` helper (in `db.php`) after
saving, which shrinks anything over 800px on its longest side and re-encodes it (PNG level 6 /
JPEG quality 85 / WEBP quality 85) using PHP's GD extension. A full-resolution phone photo
uploaded as a logo now gets cut down automatically instead of being stored (and served on every
page load) at its original size. Requires the `php-gd` package, already in the Step 3 install
command above - it fails silently (keeps the original file) if GD isn't available, never a hard
error.

**3. Compress database backups.** Always pipe the dump through `gzip` for any scheduled backup -
running it through `docker compose exec` instead of directly, since MariaDB lives inside the
`db` container. Note the client tool is `mariadb-dump`, not the older `mysqldump` name:

```bash
cd /opt/invoice-system
docker compose exec -T db mariadb-dump -uroot -p"$(grep DB_ROOT_PASSWORD .env | cut -d= -f2)" invoice_system \
    | gzip > /var/backups/invoice_system_$(date +%F).sql.gz
```

Put that in a daily cron job (`sudo crontab -e` as `deploy`, or a `/etc/cron.d/` entry). A gzip'd
SQL dump of this app's data (mostly text: invoices, customers, line items) typically comes out
80-90% smaller than the raw dump. Keep a rotation (e.g. `find /var/backups -mtime +30 -delete` in
the same cron job) so backups don't accumulate forever on the 50GB disk.

**4. Rotate logs.** Docker's default logging driver (`json-file`) grows indefinitely just like a
plain Apache log would. Already handled: both services in `docker-compose.yml` cap logs at 10MB
x 3 files (30MB max each) instead of growing forever.

**5. Right-size instead of over-provisioning.** The $12/mo 2GB Droplet is already the
conservative choice for this traffic level - don't jump to a bigger one preemptively. Check
actual usage after a few weeks (`htop` for RAM/CPU, `df -h` for disk) before deciding whether to
scale up. Scaling later takes a few minutes and zero data loss; paying for headroom you don't
use yet doesn't.

**6. Offload backups/attachments to object storage only if/when it's worth it.** DigitalOcean
Spaces (S3-compatible storage) starts at $5/month for 250GB - useful if project photos or
documents start piling up, since it's cheaper per-GB than expanding the Droplet's own disk. At
today's data volume (invoices, a couple of logo files, small SQL dumps), this isn't needed yet -
the 50GB included with the $12 Droplet has plenty of headroom. Revisit this if/when photo
uploads for projects become a real feature.

---

## Troubleshooting

Everything below actually happened once during local testing and was solved - if you hit any of
these on the live server, this is the fix that already worked.

### "executable file not found in $PATH" for `mysql`, `mysqladmin`, or `mysqldump`

Newer MariaDB images (11.x) dropped the old MySQL-named client binaries entirely. Use the
MariaDB-named equivalents instead - every command in this guide already does:

| Old name | Use instead |
|---|---|
| `mysql` | `mariadb` |
| `mysqladmin` | `mariadb-admin` |
| `mysqldump` | `mariadb-dump` |

If you ever hand-write a new command against the `db` container, use the right-hand column.

### `db` container stuck "unhealthy" and `app` never starts ("dependency failed to start")

Check what the server itself is doing first: `docker compose logs db --tail 100`. If it shows
`mariadbd: ready for connections` near the top, the *server* is fine and the *healthcheck* is
what's failing - check its actual error with:

```bash
docker inspect --format="{{json .State.Health}}" invoice-system-db-1
```

The specific version of this hit during testing was the healthcheck itself calling `mysqladmin`,
which doesn't exist in this image (see above). The `docker-compose.yml` shipped with this project
already uses the correct fix - MariaDB's own bundled `healthcheck.sh` script instead:

```yaml
    healthcheck:
      test: ["CMD", "healthcheck.sh", "--connect", "--innodb_initialized"]
```

If you ever edit the healthcheck line, don't reintroduce `mysqladmin ping`.

### `docker compose up --build` fails pulling the base image (DNS lookup or TLS handshake errors)

Errors like `failed to resolve source metadata`, `no such host`, or `TLS handshake timeout` when
pulling `php:8.2-apache` or `mariadb:11` are network connectivity problems reaching Docker Hub,
not something wrong with this project's files. In order:

1. Just retry - `docker compose up -d --build` again. These are often transient.
2. Check whether the image is already cached locally: `docker images | grep php`. If it's there,
   the build doesn't need the network at all; try `DOCKER_BUILDKIT=0 docker compose up -d
   --build` to force using the local copy.
3. If it keeps failing, test general connectivity: `curl -I https://google.com`. If that also
   fails, it's your network/DNS, not Docker specifically.
4. On the cloud server this is unlikely (data centers have solid connectivity), but if it
   happens: try again after a minute, or check the Droplet's outbound firewall/DNS resolver
   (`cat /etc/resolv.conf`).

### (Windows/WSL2 only) Docker Desktop's WSL integration breaks

Symptoms: a "WSL integration with distro 'Ubuntu' unexpectedly stopped" popup, or `docker`
commands returning `The command 'docker' could not be found in this WSL 2 distro.` This can
happen after running `wsl --shutdown` or after a Windows/Docker Desktop update. Fix:

1. If Docker Desktop shows a popup about it, click **"Restart the WSL integration"**.
2. If that doesn't appear or doesn't fix it: open Docker Desktop -> **Settings -> Resources ->
   WSL Integration**, confirm "Enable integration with my default WSL distro" is on and your
   distro (e.g. Ubuntu) is toggled on in the list, then **Apply & Restart**.
3. Close and reopen your WSL terminal afterward - an old terminal session won't pick up the fix.
4. Confirm with `docker --version` before retrying anything else.

This only applies to local Windows testing - the cloud Droplet runs Docker natively on Linux and
has no WSL layer to break.

### Port 80 already in use / Docker can't bind to it

On your local Windows machine, this almost always means XAMPP's Apache is already running and
holding port 80. Either stop Apache in the XAMPP Control Panel, or set `docker-compose.yml`'s
app port mapping to `"8080:80"` instead of `"80:80"` so there's no conflict. On the cloud Droplet,
this would mean something other than Nginx is already bound to 80/443 - check with
`sudo ss -tlnp | grep -E ':80|:443'` and stop whatever else is running there.

### Recovering a lost password

By design, no plaintext password for this app is ever stored anywhere - not in the database, not
in a log file, not in this repo. If an admin (or any user) loses their password and can't use the
in-app "Forgot password" flow (e.g. SMTP isn't configured yet), reset it directly:

1. Generate a fresh bcrypt hash (cost 12, same algorithm the app uses):
   ```bash
   php -r "echo password_hash('a-new-strong-password', PASSWORD_BCRYPT, ['cost' => 12]);"
   ```
2. Open `reset-admin-password.sql`, paste that hash in, and change the email to the account
   being reset.
3. Run it against the database:
   ```bash
   docker compose exec -T db mariadb -uroot -p"$(grep DB_ROOT_PASSWORD .env | cut -d= -f2)" invoice_system < reset-admin-password.sql
   ```
4. Log in with the new password - `must_change_password` is set, so you'll be forced to pick
   your own immediately.

This is the expected, designed-for recovery path - not a workaround for a bug.

---

## Post-launch checklist

- [ ] `docker-compose.yml`'s app port mapping is `"8080:80"` (not `"80:80"` left over from local
      testing) - required for Nginx in Step 5 to bind port 80
- [ ] `docker compose ps` shows both containers `Up`, `db` marked `healthy`
- [ ] Ran `insert-admin.sql` (fresh install) or restored your export + `02-db-security-setup.sql`
      + `migrate.sql` as needed (migrating existing data) - all using `mariadb`, not `mysql`
- [ ] Confirm the fail2ban jail is active: `sudo fail2ban-client status invoice-login`
- [ ] Confirm HTTPS redirect works and the padlock shows in the browser
- [ ] Set up the compressed-backup cron job (Step 6, item 3) and confirm it runs once manually
- [ ] Log in and change every account's password one more time now that it's on a public server
- [ ] Point the domain's DNS at the new server and update any bookmarks/shortcuts staff use
- [ ] `docker compose logs -f` once while testing, to confirm no unexpected errors on startup
