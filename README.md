# Contractor Invoicing & Payment Management System (PHP + MySQL)

Web-based invoicing system built for a construction/finishing contractor (built for Rafa Lifetime Group Limited), accessed through the browser. Tracks client projects/contracts directly (no unit inventory), milestone billing, quotations, partial payments, and construction retention — priced and labeled for Tanzania (TSh, VAT, TIN/VRN). Secured with role-based access control, CSRF protection, account lockout, audit logging, and OWASP Top 10 hardening throughout.

## Security & access control

**No self-service signup, anywhere.** The very first account is seeded directly in the database via `insert-admin.sql` — there is no "create the first admin" screen in the app itself, since an unauthenticated account-creation form is a security liability.

**Roles & permissions (RBAC):** every backend endpoint and every nav link/button is gated by a specific permission (e.g. `invoices.create`, `sales.manage`, `settings.manage`). Four roles are seeded — Administrator, Manager, Sales Staff, Accountant — and admins can create additional custom roles with any combination of permissions from **Roles & Permissions** (`roles.php` / `role-edit.php`). The Administrator role is protected and always has every permission, so nobody can accidentally lock everyone out of user/role management.

**Passwords:** hashed with bcrypt (`password_hash`, cost 12). Every password set through the app (new accounts, resets, self-service changes) must meet a policy of 10+ characters with at least 3 of: lowercase, uppercase, numbers, symbols. New accounts are created with `must_change_password` set, forcing a change on first login.

**Account lockout:** 5 failed login attempts locks the account for 15 minutes. Login errors are generic ("Incorrect email or password") so an attacker can't tell whether an email exists.

**Password reset by email:** any user (including admins) can request a reset from the login screen (`forgot-password.php`), or an admin can trigger one for someone else from **Users**. Reset links are single-use, expire after 60 minutes, and only a SHA-256 hash of the token is stored — the raw token exists only in the emailed link. Configure the mail server under **Settings → Email (SMTP)**; until configured, sending is skipped gracefully (logged, not an error) so the rest of the app keeps working.

**Sessions:** custom cookie name, `httponly` + `samesite=Lax` (and `secure` once served over HTTPS), regenerated on login/logout, with a configurable idle timeout (**Settings**, default 30 minutes). Deactivating a user or changing their role takes effect on their very next request, not just their next login.

**CSRF protection:** every form and every state-changing link (mark paid, delete, etc.) carries a token verified server-side before anything happens.

**Injection defense:** every SQL query uses parameterized `mysqli` prepared statements — no string-built queries with user input, anywhere in the codebase.

**Other hardening:** security headers (CSP, X-Frame-Options, X-Content-Type-Options, Referrer-Policy, HSTS over HTTPS), generic error pages with server-side logging (no stack traces shown to users), uploaded logos validated by actual image content (not just filename) and served from a folder that refuses to execute scripts, a full **Audit Log** (`audit-log.php`, needs the `audit.view` permission) recording logins, permission denials, and every state-changing action with who/when/from-where, and a root `.htaccess` blocking direct web access to `.sql`/`.md`/`.log`/`.bak`/`.ini`/`.env` files so setup scripts and docs can't be downloaded by visiting their URL.

**Soft delete, never permanent delete:** "deleting" an invoice, payment, role, service type, or stage template only sets a `deleted` flag — the row always stays in the database. Nothing in the app can permanently erase business data; every listing/lookup query filters `deleted = 0`, so removed items just disappear from view. Recovering something is a direct database update (`UPDATE ... SET deleted = 0 WHERE id = ...`), not a restore-from-backup exercise. (Line items that get rewritten on every invoice edit, and a role's permission set on every save, are the one exception - those are "replace the child rows" operations, not deleting a business record, so they still fully replace the old rows.)

**Form input validation, both ends:** every date field is validated on the server (never trust the browser) with logical rules - invoice/quote due dates can't be before their issue date, a payment can't be dated before its invoice or in the future, and issue dates can't be set in the future or before a sanity floor. The same rules are mirrored in the HTML (`min`/`max` on each date input, updated live via JS as the paired date changes) so the browser guides the user before the request is even sent - but the server-side check is what actually enforces it, since a browser control is only a convenience, never a security boundary.

## Database security

**Least-privilege database account:** the app connects as a dedicated `invoice_app` MySQL user (created by `db-security-setup.sql`), not `root`. That account can only `SELECT`/`INSERT`/`UPDATE`/`DELETE` inside the `invoice_system` database — it can't alter the schema, create other users, grant privileges, or touch any other database on the server. This limits the damage a future app-level bug could do: at worst, an attacker inherits this narrow account, not full database-administrator access.

**Secrets encrypted at rest:** the SMTP password (**Settings → Email**) is encrypted with AES-256-GCM before it's stored, using a key that lives in `db.php`, never in the database — so a raw database dump/leak doesn't hand over your mail account credentials in plain text. (User login passwords were already one-way bcrypt-hashed, which is a stronger guarantee than reversible encryption; SMTP needs its password back in plaintext to authenticate with the mail server, so encryption — not hashing — is the right tool there.)

**Secure the MySQL root account too:** XAMPP's default `root` user has no password. `db.php` no longer uses it, but it's still worth setting one so nothing on the machine (or network, if MySQL is ever exposed) can connect as root unauthenticated:
```sql
ALTER USER 'root'@'localhost' IDENTIFIED BY 'choose-a-strong-password-here';
FLUSH PRIVILEGES;
```
Do this carefully — if phpMyAdmin's config uses a hardcoded blank root password (`config.inc.php`, `auth_type = 'config'`), you'll need to update it to match, or switch it to `auth_type = 'cookie'` so it just prompts you for the password at login instead.

## Features

**Projects (client contracts):** every client job is a single project/contract (`projects.php` list, `project.php` detail) — no unit inventory layer, since each job is built or finished directly for the client who hired it. A project has a client, an optional service type, a contract price, a retention %, and a milestone payment schedule. Service types (Building Construction, Gypsum & Ceiling, Tiles & Flooring, Electrical Installations, Painting & Finishing, Interior Design, Plumbing & Sanitary, ...) are managed in **Settings → Service Types**, not hardcoded.

**Milestone billing:** create a project (`new-project.php`) with a payment-stage schedule (e.g. Mobilization/Deposit 20%, Structural/Rough-in 30%, Finishing 30%, Handover 20%, or any custom split). One-click fill from reusable **Stage Templates** (**Settings → Payment Stage Templates**). Each stage becomes its own invoice on demand (`project.php` → Create Invoice), so the client is billed as work progresses, not all at once.

**Retention/holdback:** a configurable % is withheld from every milestone invoice until handover, tracked per project, and released as a final invoice once the client accepts (`release-retention.php`).

**Quotations:** send a pro-forma quote before there's a contract (`create-quotation.php`), track its status (draft/sent/accepted/declined), and convert it to a real invoice in one click (`convert-quotation.php`) once the client agrees.

**Partial payments:** any invoice can be paid in installments. Each payment is recorded with a date, amount, method, and note; balance due and status (unpaid / partial / paid / overdue) update automatically.

**Settings (`settings.manage` permission, `settings.php`):** company name, address, phone, email, logo, TIN, VRN, tax label (defaults to "VAT"), default tax %, default retention %, brand theme colors, SMTP email settings, dashboard widget selection, service types, and payment stage templates. Company details/branding appear on every invoice and quotation.

**Theming:** each company can pick its own primary/secondary brand colors (**Settings → Brand Theme**), applied across the whole system via CSS custom properties.

**Configurable dashboard:** choose which stat cards appear on the dashboard (**Settings → Dashboard Widgets**).

**Export, from the invoice view:** a real downloadable PDF (`.pdf`), Word document (`.doc`), and Excel spreadsheet (`.xlsx`) — all generated natively in PHP with no external libraries, so nothing but the invoice itself ever reaches the file (no browser-added headers/footers, no format-mismatch warnings). Quotations currently still use the browser's print dialog for a PDF copy.

Currency is set to Tanzanian Shillings (`TSh`, no decimals) in `db.php` — change `CURRENCY` there if this is reused for a different market.

## First-time setup

1. Import `database.sql` in phpMyAdmin (creates all tables, seeds the permission catalog, the four default roles, service types, a starter stage template, and sample data — **no user account is created here**).
2. Open `insert-admin.sql`, change the placeholder email to your real one, and run it in phpMyAdmin's SQL tab. This creates the one and only seed account, with `must_change_password` set.
3. Log in with that email and the password below. You'll be forced to change it immediately.
4. Go to **Settings** to add company details/logo/TIN/VRN/theme colors/SMTP, and **Users** to add staff accounts (each gets a temporary password and must set their own on first login).

**Seed admin password:** `JzHoxa6&W*Ws5*hV`

Change this immediately after your first login (enforced automatically), and don't reuse it anywhere else. If you'd rather generate your own hash instead of using this one, run:
```php
php -r "echo password_hash('your-new-strong-password', PASSWORD_BCRYPT, ['cost' => 12]);"
```
and paste the result into `insert-admin.sql` in place of the existing `password_hash` value before running it.

## Already have this app installed and got a "column/table not found" error?

Run `migrate.sql` once in phpMyAdmin's SQL tab (select your database first). It adds any columns/tables introduced since your original install — including the entire RBAC/security schema — without touching your existing data. Safe to run more than once.

## Setup (XAMPP / local)

1. Copy the `invoice-system` folder into `C:\xampp\htdocs\`
2. Start Apache and MySQL in the XAMPP control panel
3. Open phpMyAdmin (http://localhost/phpmyadmin) → Import → choose `database.sql`, then run `insert-admin.sql`
4. Open http://localhost/invoice-system/ and complete first-time setup above

## Setup (online hosting / cPanel)

1. Upload all files to `public_html/invoice-system/`
2. Create a MySQL database and user in cPanel, import `database.sql`, then run `insert-admin.sql`
3. Edit `db.php` with your hosting's DB name, username, and password
4. Serve over HTTPS — this is required in production. Session cookies only get the `secure` flag and HSTS only gets sent once HTTPS is detected.
5. Configure SMTP under **Settings → Email (SMTP)** so password reset emails actually send.

## Setup (Docker)

The whole stack (Apache + PHP + MariaDB) is defined in `Dockerfile` / `docker-compose.yml` / `docker/db-init/`:

1. `docker compose up -d --build` from this folder — first run against an empty database volume automatically creates the schema, seed data, and the least-privilege `invoice_app` MySQL user (via `docker/db-init/`)
2. Create your login: `docker compose exec -T db mariadb -uroot -p"<DB_ROOT_PASSWORD from .env>" invoice_system < insert-admin.sql` (edit the placeholder email in that file first)
3. Visit `http://localhost` or `http://localhost:8080`, depending on the port mapping currently set in `docker-compose.yml`'s `app` service (`"80:80"` vs `"8080:80"` — see the callout at the top of `DEPLOYMENT-GUIDE.md`)

**Good to know:** newer MariaDB images (11.x) dropped the old `mysql`/`mysqladmin`/`mysqldump` client names — use `mariadb`/`mariadb-admin`/`mariadb-dump` instead for any command you run against the `db` container (all commands here and in `DEPLOYMENT-GUIDE.md` already do).

Forgot a password and can't wait for the email reset? See "Recovering a lost password" in `DEPLOYMENT-GUIDE.md`'s Troubleshooting section — use `reset-admin-password.sql` the same way as `insert-admin.sql`.

See `DEPLOYMENT-GUIDE.md` (in this same folder) for the full cloud deployment walkthrough — server hardening, HTTPS via a host-level Nginx reverse proxy, fail2ban, backups, and a Troubleshooting section covering every Docker/WSL2 issue hit during testing — plus how to migrate an existing (non-Docker) database into the container instead of starting fresh. The app code is bind-mounted into the container (not baked into the image), so editing a `.php` file takes effect immediately, same as the plain install — no rebuild needed unless you change `Dockerfile` itself.

## Files

| File | Purpose |
|---|---|
| `database.sql` | Creates the database, all tables (incl. RBAC/security), seed permissions/roles, and sample data (run first) |
| `migrate.sql` | Catches up an existing database to the current schema (run instead of re-importing database.sql) |
| `insert-admin.sql` | Seeds the one and only first-login account directly (edit the email before running) |
| `reset-admin-password.sql` | Resets any account's password directly in the database (lost password recovery — see `DEPLOYMENT-GUIDE.md` Troubleshooting) |
| `db-security-setup.sql` | Creates the least-privilege `invoice_app` MySQL user the app connects as (run once, see Database Security above) |
| `Dockerfile` | Builds the app container: Apache + PHP with the mysqli/gd/mbstring extensions this app needs |
| `docker-compose.yml` | Defines the app + MariaDB containers, volumes, and healthcheck (see Setup (Docker) above) |
| `docker/db-init/` | Runs automatically on the database container's first boot: schema + seed data, then the least-privilege user (Docker-network version of `db-security-setup.sql`, using `@%` instead of `@localhost`) |
| `docker/apache-app.conf` | Apache vhost used inside the app container (`AllowOverride All`, so the app's `.htaccess` files are honored) |
| `.env` | Secrets read by `docker-compose.yml` (DB passwords, encryption key) — blocked from web access same as the `.sql`/`.md` files |
| `db.php` | DB connection (least-privilege user, env-var configurable for Docker with XAMPP-safe fallbacks), security headers, session bootstrap, idle timeout, shared helpers (money formatting, totals, theming, image compression) |
| `security.php` | CSRF, password policy, account lockout, audit logging, password reset tokens, secret encryption at rest, SMTP mailer |
| `auth.php` | Login guard, forced password-change redirect, active-account re-check, `current_user()` / `has_permission()` / `require_permission()` |
| `login.php` / `logout.php` | Sign in / sign out |
| `forgot-password.php` / `reset-password.php` | Self-service password reset request / token consumption |
| `change-password.php` | Self-service password change (also the forced-change screen) |
| `users.php` | `users.manage`: create accounts, assign roles, activate/deactivate, trigger reset emails |
| `roles.php` / `role-edit.php` | `roles.manage`: create/delete custom roles, edit any role's permissions |
| `audit-log.php` | `audit.view`: searchable security audit trail |
| `settings.php` | `settings.manage`: company details, logo, TIN/VRN, tax & retention defaults, theme colors, SMTP, service types, stage templates, dashboard widgets |
| `nav.php` | Shared nav bar, every link gated by `has_permission()` |
| `index.php` | Dashboard: configurable stat widgets |
| `projects.php` / `project.php` | Client projects/contracts list / one project's milestones + retention |
| `new-project.php` | Create a project: client, service type, contract price, milestone schedule (from a template or custom) |
| `create-milestone-invoice.php` | Turns one pending stage into a real invoice |
| `release-retention.php` | Final invoice for retention held, once handover is accepted |
| `quotations.php` / `create-quotation.php` / `quotation-view.php` | Pro-forma quotes: list, create, print |
| `update-quotation-status.php` / `convert-quotation.php` | Mark sent/accepted/declined / turn into an invoice |
| `invoices.php` | Invoice list, search, filter |
| `create.php` / `edit.php` | Create / edit invoices |
| `view.php` | Print-friendly invoice, Export menu (PDF/Word/Excel), payment history + record payment |
| `export-pdf.php` / `export-word.php` / `export-excel.php` | Downloads the invoice as `.pdf` / `.doc` / `.xlsx` |
| `pdf-writer.php` / `xlsx-writer.php` | Minimal, dependency-free PDF and XLSX (real Excel OOXML/ZIP) generators used by the exports above |
| `add-payment.php` / `delete-payment.php` | Record / remove an installment payment |
| `mark.php` | Quick "Settle full balance" / "Undo" actions from the invoice list |
| `delete.php` | Delete an invoice (`invoices.delete` permission) |
| `customers.php` / `customer.php` | Customers + invoice history |
| `style.css` | Material Design-inspired shared styling; brand colors come from CSS custom properties set per-page |
| `uploads/` | Stores the uploaded logo; `.htaccess` blocks script execution here |
