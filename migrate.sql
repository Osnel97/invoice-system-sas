-- migrate.sql - Run this ONCE (or safely again) if you get "Unknown column"
-- or "Table doesn't exist" errors after updating the app files.
--
-- How to run: phpMyAdmin -> select the invoice_system database -> SQL tab ->
-- paste this whole file -> Go.
--
-- This brings an EXISTING database up to date with the current app WITHOUT
-- touching your existing invoices/customers/data. Safe to run more than once
-- (the only exception is noted at the "Stage Templates" section below).

USE invoice_system;

-- ---------- Catch up from early versions (login + settings + payments) ----------
ALTER TABLE invoices ADD COLUMN IF NOT EXISTS created_by INT NULL;
ALTER TABLE invoices ADD COLUMN IF NOT EXISTS paid_at DATETIME NULL;
ALTER TABLE invoices MODIFY status ENUM('unpaid','partial','paid','overdue') DEFAULT 'unpaid';

CREATE TABLE IF NOT EXISTS payments (
    id INT AUTO_INCREMENT PRIMARY KEY,
    invoice_id INT NOT NULL,
    amount DECIMAL(14,2) NOT NULL,
    paid_on DATE NOT NULL,
    method VARCHAR(50) DEFAULT NULL,
    note VARCHAR(255) DEFAULT NULL,
    recorded_by INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (invoice_id) REFERENCES invoices(id) ON DELETE CASCADE
);
ALTER TABLE payments MODIFY amount DECIMAL(14,2) NOT NULL;

-- ---------- Invoices/quotations base columns (safe on any prior state) ----------
ALTER TABLE invoices ADD COLUMN IF NOT EXISTS retention_amount DECIMAL(14,2) DEFAULT 0;
ALTER TABLE invoices ADD COLUMN IF NOT EXISTS milestone_id INT NULL;
ALTER TABLE invoices MODIFY discount DECIMAL(14,2) DEFAULT 0;
ALTER TABLE invoice_items MODIFY unit_price DECIMAL(14,2) NOT NULL DEFAULT 0;

CREATE TABLE IF NOT EXISTS quotations (
    id INT AUTO_INCREMENT PRIMARY KEY,
    quote_number VARCHAR(20) NOT NULL UNIQUE,
    customer_id INT NOT NULL,
    quote_date DATE NOT NULL,
    valid_until DATE,
    tax_percent DECIMAL(5,2) DEFAULT 0,
    discount DECIMAL(14,2) DEFAULT 0,
    status ENUM('draft','sent','accepted','declined','converted') DEFAULT 'draft',
    notes TEXT,
    converted_invoice_id INT NULL,
    created_by INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE,
    FOREIGN KEY (converted_invoice_id) REFERENCES invoices(id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS quotation_items (
    id INT AUTO_INCREMENT PRIMARY KEY,
    quotation_id INT NOT NULL,
    description VARCHAR(255) NOT NULL,
    quantity DECIMAL(10,2) NOT NULL DEFAULT 1,
    unit_price DECIMAL(14,2) NOT NULL DEFAULT 0,
    FOREIGN KEY (quotation_id) REFERENCES quotations(id) ON DELETE CASCADE
);

-- ---------- Settings: branding, tax, email, theme, dashboard ----------
CREATE TABLE IF NOT EXISTS settings (
    id INT PRIMARY KEY DEFAULT 1,
    company_name VARCHAR(150) DEFAULT 'Your Business Name',
    company_address VARCHAR(255) DEFAULT '',
    company_phone VARCHAR(50) DEFAULT '',
    company_email VARCHAR(150) DEFAULT '',
    logo_path VARCHAR(255) DEFAULT NULL,
    default_tax_percent DECIMAL(5,2) DEFAULT 18,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
);
INSERT IGNORE INTO settings (id) VALUES (1);
ALTER TABLE settings ADD COLUMN IF NOT EXISTS default_retention_percent DECIMAL(5,2) DEFAULT 10;
ALTER TABLE settings ADD COLUMN IF NOT EXISTS tax_label VARCHAR(20) DEFAULT 'VAT';
ALTER TABLE settings ADD COLUMN IF NOT EXISTS tin VARCHAR(50) DEFAULT '';
ALTER TABLE settings ADD COLUMN IF NOT EXISTS vrn VARCHAR(50) DEFAULT '';
ALTER TABLE settings ADD COLUMN IF NOT EXISTS smtp_host VARCHAR(150) DEFAULT '';
ALTER TABLE settings ADD COLUMN IF NOT EXISTS smtp_port INT DEFAULT 587;
ALTER TABLE settings ADD COLUMN IF NOT EXISTS smtp_encryption ENUM('none','ssl','tls') DEFAULT 'tls';
ALTER TABLE settings ADD COLUMN IF NOT EXISTS smtp_username VARCHAR(150) DEFAULT '';
ALTER TABLE settings ADD COLUMN IF NOT EXISTS smtp_password VARCHAR(255) DEFAULT '';
ALTER TABLE settings ADD COLUMN IF NOT EXISTS smtp_from_email VARCHAR(150) DEFAULT '';
ALTER TABLE settings ADD COLUMN IF NOT EXISTS smtp_from_name VARCHAR(150) DEFAULT '';
ALTER TABLE settings ADD COLUMN IF NOT EXISTS theme_primary_color VARCHAR(7) DEFAULT '#2563eb';
ALTER TABLE settings ADD COLUMN IF NOT EXISTS theme_secondary_color VARCHAR(7) DEFAULT '#1e293b';
ALTER TABLE settings ADD COLUMN IF NOT EXISTS dashboard_widgets VARCHAR(255) DEFAULT 'outstanding,unpaid,partial,overdue,paid,active_projects,completed_projects,retention_held';
ALTER TABLE settings ADD COLUMN IF NOT EXISTS session_timeout_minutes INT DEFAULT 30;

-- If you're upgrading from the real-estate version, swap the old
-- unit-inventory widget keys for the new project ones (only touches the
-- default selection, not one you've already customized).
UPDATE settings SET dashboard_widgets = 'outstanding,unpaid,partial,overdue,paid,active_projects,completed_projects,retention_held'
    WHERE dashboard_widgets LIKE '%units_available%';

-- =========================================================================
-- ROLES & PERMISSIONS (RBAC) - the big change in this version
-- =========================================================================

CREATE TABLE IF NOT EXISTS roles (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(60) NOT NULL UNIQUE,
    description VARCHAR(255) DEFAULT '',
    is_system TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS permissions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    perm_key VARCHAR(60) NOT NULL UNIQUE,
    label VARCHAR(150) NOT NULL,
    category VARCHAR(50) NOT NULL
);

CREATE TABLE IF NOT EXISTS role_permissions (
    role_id INT NOT NULL,
    permission_id INT NOT NULL,
    PRIMARY KEY (role_id, permission_id),
    FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE CASCADE,
    FOREIGN KEY (permission_id) REFERENCES permissions(id) ON DELETE CASCADE
);

INSERT IGNORE INTO permissions (perm_key, label, category) VALUES
('dashboard.view', 'View dashboard', 'Dashboard'),
('invoices.view', 'View invoices', 'Invoices'),
('invoices.create', 'Create invoices', 'Invoices'),
('invoices.edit', 'Edit invoices', 'Invoices'),
('invoices.delete', 'Delete invoices', 'Invoices'),
('invoices.export', 'Export invoices (PDF/Word/Excel)', 'Invoices'),
('payments.record', 'Record payments', 'Payments'),
('payments.delete', 'Remove payment records', 'Payments'),
('quotations.view', 'View quotations', 'Quotations'),
('quotations.create', 'Create quotations', 'Quotations'),
('quotations.manage', 'Change status / convert quotations', 'Quotations'),
('customers.view', 'View customers', 'Customers'),
('customers.manage', 'Add/edit customers', 'Customers'),
('sales.view', 'View client projects & contracts', 'Projects'),
('sales.manage', 'Create projects, invoice stages, release retention', 'Projects'),
('users.view', 'View user accounts', 'Users & Roles'),
('users.manage', 'Create/activate/deactivate user accounts', 'Users & Roles'),
('roles.manage', 'Create/edit roles & permissions', 'Users & Roles'),
('settings.manage', 'Manage company settings', 'Settings'),
('audit.view', 'View security audit log', 'Settings');

-- If you're upgrading from the real-estate version, relabel sales.* for the
-- contractor-projects model and retire the separate projects.* permissions
-- (their grants are removed automatically via the FK cascade below).
UPDATE permissions SET label = 'View client projects & contracts', category = 'Projects' WHERE perm_key = 'sales.view';
UPDATE permissions SET label = 'Create projects, invoice stages, release retention', category = 'Projects' WHERE perm_key = 'sales.manage';
DELETE FROM permissions WHERE perm_key IN ('projects.view', 'projects.manage');

INSERT IGNORE INTO roles (id, name, description, is_system) VALUES
(1, 'Administrator', 'Full access to every feature.', 1),
(2, 'Manager', 'Runs day-to-day operations; cannot manage users, roles, or settings.', 0),
(3, 'Sales Staff', 'Handles customers, quotations, sales, and invoicing.', 0),
(4, 'Accountant', 'Handles invoices and payments.', 0);

INSERT IGNORE INTO role_permissions (role_id, permission_id) SELECT 1, id FROM permissions;
INSERT IGNORE INTO role_permissions (role_id, permission_id)
    SELECT 2, id FROM permissions WHERE perm_key IN (
        'dashboard.view','invoices.view','invoices.create','invoices.edit','invoices.export',
        'payments.record','quotations.view','quotations.create','quotations.manage',
        'customers.view','customers.manage','sales.view','sales.manage','audit.view');
INSERT IGNORE INTO role_permissions (role_id, permission_id)
    SELECT 3, id FROM permissions WHERE perm_key IN (
        'dashboard.view','invoices.view','invoices.create','invoices.edit','invoices.export',
        'payments.record','quotations.view','quotations.create','quotations.manage',
        'customers.view','customers.manage','sales.view','sales.manage');
INSERT IGNORE INTO role_permissions (role_id, permission_id)
    SELECT 4, id FROM permissions WHERE perm_key IN (
        'dashboard.view','invoices.view','invoices.create','invoices.edit','invoices.export',
        'payments.record','payments.delete','customers.view','audit.view');

-- ---------- Users: add role_id + security columns, retire the old ENUM ----------
ALTER TABLE users ADD COLUMN IF NOT EXISTS role_id INT NULL;
ALTER TABLE users ADD COLUMN IF NOT EXISTS must_change_password TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE users ADD COLUMN IF NOT EXISTS password_changed_at DATETIME NULL;
ALTER TABLE users ADD COLUMN IF NOT EXISTS failed_login_attempts INT NOT NULL DEFAULT 0;
ALTER TABLE users ADD COLUMN IF NOT EXISTS locked_until DATETIME NULL;
ALTER TABLE users ADD COLUMN IF NOT EXISTS last_login_at DATETIME NULL;
ALTER TABLE users ADD COLUMN IF NOT EXISTS last_login_ip VARCHAR(45) NULL;

-- Backfill role_id from the old 'role' ENUM column, if it's still there
SET @has_old_role := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = 'invoice_system' AND TABLE_NAME = 'users' AND COLUMN_NAME = 'role'
);
SET @sql := IF(@has_old_role > 0,
    "UPDATE users SET role_id = 1 WHERE role = 'admin' AND role_id IS NULL",
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(@has_old_role > 0,
    "UPDATE users SET role_id = 3 WHERE role = 'staff' AND role_id IS NULL",
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Anyone still without a role (e.g. no old 'role' column existed) defaults to Sales Staff
UPDATE users SET role_id = 3 WHERE role_id IS NULL;

ALTER TABLE users MODIFY role_id INT NOT NULL;

SET @fk := (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA='invoice_system' AND TABLE_NAME='users' AND CONSTRAINT_NAME='users_role_fk');
SET @sql := IF(@fk = 0, 'ALTER TABLE users ADD CONSTRAINT users_role_fk FOREIGN KEY (role_id) REFERENCES roles(id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- The old 'role' ENUM column is left in place, unused, in case you need to
-- cross-check who had which legacy role. Safe to drop later once verified:
--   ALTER TABLE users DROP COLUMN role;

CREATE TABLE IF NOT EXISTS password_reset_tokens (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    token_hash VARCHAR(64) NOT NULL,
    expires_at DATETIME NOT NULL,
    used TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS audit_log (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NULL,
    user_email VARCHAR(150) NULL,
    action VARCHAR(60) NOT NULL,
    details VARCHAR(500) DEFAULT '',
    ip_address VARCHAR(45) DEFAULT '',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
);

-- =========================================================================
-- BUSINESS MODEL CHANGE: Rafa Lifetime Group is a CONSTRUCTION/FINISHING
-- CONTRACTOR (builds/finishes for clients), not a developer selling its own
-- inventory of houses/apartments. This retires the old real-estate
-- "projects (development) -> units (inventory) -> sales (unit contract)"
-- chain in favor of one "projects" table = one client job/contract, with a
-- milestone payment schedule attached directly. Runs safely whether you're
-- upgrading from the real-estate version or starting fresh.
-- =========================================================================

CREATE TABLE IF NOT EXISTS service_types (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(50) NOT NULL UNIQUE,
    sort_order INT DEFAULT 0
);
INSERT IGNORE INTO service_types (name, sort_order) VALUES
('Building Construction', 1), ('Gypsum & Ceiling', 2), ('Tiles & Flooring', 3),
('Electrical Installations', 4), ('Painting & Finishing', 5), ('Interior Design', 6),
('Plumbing & Sanitary', 7);

-- Captured BEFORE anything below changes: does the old real-estate "sales"
-- table (unit-based contracts) exist? Everything gated on this flag only
-- ever runs once, even if you run this whole file again later.
SET @had_old_sales := (
    SELECT COUNT(*) FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = 'invoice_system' AND TABLE_NAME = 'sales'
);

-- quotations: drop the old unit_id link, add service_type_id instead
SET @fk := (SELECT CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE
    WHERE TABLE_SCHEMA='invoice_system' AND TABLE_NAME='quotations' AND COLUMN_NAME='unit_id'
    AND REFERENCED_TABLE_NAME IS NOT NULL LIMIT 1);
SET @sql := IF(@fk IS NOT NULL, CONCAT('ALTER TABLE quotations DROP FOREIGN KEY ', @fk), 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_unit_col := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='invoice_system' AND TABLE_NAME='quotations' AND COLUMN_NAME='unit_id');
SET @sql := IF(@has_unit_col > 0, 'ALTER TABLE quotations DROP COLUMN unit_id', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

ALTER TABLE quotations ADD COLUMN IF NOT EXISTS service_type_id INT NULL;
SET @fk2 := (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA='invoice_system' AND TABLE_NAME='quotations' AND CONSTRAINT_NAME='quotations_service_type_fk');
SET @sql := IF(@fk2 = 0, 'ALTER TABLE quotations ADD CONSTRAINT quotations_service_type_fk FOREIGN KEY (service_type_id) REFERENCES service_types(id) ON DELETE SET NULL', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- If the old "sales" table exists, rename it (and the old "projects") out
-- of the way so the names are free for the new shapes. This only fires
-- once: on a second run, @had_old_sales is 0 because "sales" no longer
-- exists (it's now "projects").
SET @sql := IF(@had_old_sales > 0, 'RENAME TABLE projects TO projects_old_real_estate_bak', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(@had_old_sales > 0, 'RENAME TABLE sales TO projects', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Drop the old unit_id link on the (now renamed) projects table
SET @fk3 := (SELECT CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE
    WHERE TABLE_SCHEMA='invoice_system' AND TABLE_NAME='projects' AND COLUMN_NAME='unit_id'
    AND REFERENCED_TABLE_NAME IS NOT NULL LIMIT 1);
SET @sql := IF(@fk3 IS NOT NULL, CONCAT('ALTER TABLE projects DROP FOREIGN KEY ', @fk3), 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_projunit_col := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='invoice_system' AND TABLE_NAME='projects' AND COLUMN_NAME='unit_id');
SET @sql := IF(@has_projunit_col > 0, 'ALTER TABLE projects DROP COLUMN unit_id', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Ensure "projects" exists in the new shape - covers both a freshly renamed
-- "sales" table (which is now missing several columns) and a database that
-- never had any projects table at all.
CREATE TABLE IF NOT EXISTS projects (
    id INT AUTO_INCREMENT PRIMARY KEY,
    customer_id INT NOT NULL,
    service_type_id INT NULL,
    title VARCHAR(150) NOT NULL DEFAULT '',
    location VARCHAR(255),
    description TEXT,
    contract_price DECIMAL(14,2) NOT NULL DEFAULT 0,
    retention_percent DECIMAL(5,2) DEFAULT 0,
    start_date DATE,
    status ENUM('quoted','active','completed','cancelled') DEFAULT 'active',
    created_by INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE
);
ALTER TABLE projects ADD COLUMN IF NOT EXISTS service_type_id INT NULL;
ALTER TABLE projects ADD COLUMN IF NOT EXISTS title VARCHAR(150) NOT NULL DEFAULT '';
ALTER TABLE projects ADD COLUMN IF NOT EXISTS location VARCHAR(255) NULL;
ALTER TABLE projects ADD COLUMN IF NOT EXISTS description TEXT NULL;
ALTER TABLE projects ADD COLUMN IF NOT EXISTS contract_price DECIMAL(14,2) NOT NULL DEFAULT 0;
ALTER TABLE projects ADD COLUMN IF NOT EXISTS retention_percent DECIMAL(5,2) DEFAULT 0;
ALTER TABLE projects ADD COLUMN IF NOT EXISTS created_by INT NULL;

-- sale_date -> start_date (only present if this table used to be "sales")
SET @has_sale_date := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='invoice_system' AND TABLE_NAME='projects' AND COLUMN_NAME='sale_date');
SET @sql := IF(@has_sale_date > 0, 'ALTER TABLE projects CHANGE COLUMN sale_date start_date DATE NULL', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
ALTER TABLE projects ADD COLUMN IF NOT EXISTS start_date DATE NULL;

ALTER TABLE projects MODIFY status ENUM('quoted','active','completed','cancelled') DEFAULT 'active';

SET @fk4 := (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA='invoice_system' AND TABLE_NAME='projects' AND CONSTRAINT_NAME='projects_service_type_fk');
SET @sql := IF(@fk4 = 0, 'ALTER TABLE projects ADD CONSTRAINT projects_service_type_fk FOREIGN KEY (service_type_id) REFERENCES service_types(id) ON DELETE SET NULL', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

UPDATE projects SET title = CONCAT('Project #', id) WHERE title = '';

-- milestones.sale_id -> project_id (the foreign key stays intact - MySQL
-- automatically repoints it when the table it references gets renamed;
-- only the column name itself needs changing)
SET @has_milestone_sale_id := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='invoice_system' AND TABLE_NAME='milestones' AND COLUMN_NAME='sale_id');
SET @sql := IF(@has_milestone_sale_id > 0, 'ALTER TABLE milestones CHANGE COLUMN sale_id project_id INT NOT NULL', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

CREATE TABLE IF NOT EXISTS milestones (
    id INT AUTO_INCREMENT PRIMARY KEY,
    project_id INT NOT NULL,
    title VARCHAR(100) NOT NULL,
    percent DECIMAL(5,2) NOT NULL,
    amount DECIMAL(14,2) NOT NULL,
    sort_order INT DEFAULT 0,
    status ENUM('pending','invoiced','paid') DEFAULT 'pending',
    invoice_id INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE
);

-- invoices.sale_id -> project_id
SET @has_inv_sale_id := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='invoice_system' AND TABLE_NAME='invoices' AND COLUMN_NAME='sale_id');
SET @sql := IF(@has_inv_sale_id > 0, 'ALTER TABLE invoices CHANGE COLUMN sale_id project_id INT NULL', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
ALTER TABLE invoices ADD COLUMN IF NOT EXISTS project_id INT NULL;

SET @fk5 := (SELECT CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE
    WHERE TABLE_SCHEMA='invoice_system' AND TABLE_NAME='invoices' AND COLUMN_NAME='project_id'
    AND REFERENCED_TABLE_NAME IS NOT NULL LIMIT 1);
SET @sql := IF(@fk5 IS NULL, 'ALTER TABLE invoices ADD CONSTRAINT invoices_project_fk FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE SET NULL', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Units (inventory) don't apply to a contractor - safe to drop now that
-- nothing references it any more.
DROP TABLE IF EXISTS units;
-- The old real-estate "projects" table (developments) is kept as a backup,
-- not dropped, in case you want to see that data. Safe to remove later:
--   DROP TABLE IF EXISTS projects_old_real_estate_bak;

-- Re-brand the company defaults as Rafa Lifetime Group Limited, but only if
-- Settings still has the generic placeholder (won't overwrite anything
-- you've already customized).
UPDATE settings SET
    company_name = 'Rafa Lifetime Group Limited',
    company_address = 'Goba Njia-Nne, opposite TotalEnergies, Dar es Salaam',
    company_phone = '+255 684 824 770',
    company_email = 'info@rafalifetime.com',
    theme_primary_color = '#C48F3C',
    theme_secondary_color = '#1C1F26'
WHERE id = 1 AND (company_name = 'Your Business Name' OR company_name = '' OR company_name IS NULL);

CREATE TABLE IF NOT EXISTS stage_templates (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE IF NOT EXISTS stage_template_items (
    id INT AUTO_INCREMENT PRIMARY KEY,
    template_id INT NOT NULL,
    title VARCHAR(100) NOT NULL,
    percent DECIMAL(5,2) NOT NULL,
    sort_order INT DEFAULT 0,
    FOREIGN KEY (template_id) REFERENCES stage_templates(id) ON DELETE CASCADE
);
-- NOTE: re-running this block resets the "Standard 4-Stage" template's items
-- back to the defaults below. If you've customized it, skip this block.
INSERT IGNORE INTO stage_templates (id, name) VALUES (1, 'Standard 4-Stage');
SET @tmpl_items := (SELECT COUNT(*) FROM stage_template_items WHERE template_id = 1);
SET @sql := IF(@tmpl_items = 0,
    "INSERT INTO stage_template_items (template_id, title, percent, sort_order) VALUES
        (1,'Foundation',20,1),(1,'Structure & Roofing',30,2),(1,'Finishing',30,3),(1,'Handover',20,4)",
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ---------- Soft delete: no permanent DELETE of business data anymore ----------
-- "Delete" actions now just flag a row instead of removing it, so nothing is
-- ever truly lost (accidental clicks, disputes, audits, etc. can all be
-- recovered by an admin directly in the database if ever needed). Every
-- listing/lookup query in the app now filters deleted = 0.
ALTER TABLE invoices ADD COLUMN IF NOT EXISTS deleted TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE payments ADD COLUMN IF NOT EXISTS deleted TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE roles ADD COLUMN IF NOT EXISTS deleted TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE service_types ADD COLUMN IF NOT EXISTS deleted TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE stage_templates ADD COLUMN IF NOT EXISTS deleted TINYINT(1) NOT NULL DEFAULT 0;

-- ---------- "Created by" / "Last edited by" attribution ----------
-- invoices already had created_by; this adds who last saved changes via
-- edit.php (and when), and gives customers the same created_by tracking
-- invoices/quotations/projects already had. No FK added here (unlike
-- database.sql's fresh-install version) to keep this migration safe to run
-- against any existing data without worrying about constraint ordering.
ALTER TABLE customers ADD COLUMN IF NOT EXISTS created_by INT NULL;
ALTER TABLE invoices ADD COLUMN IF NOT EXISTS updated_by INT NULL;
ALTER TABLE invoices ADD COLUMN IF NOT EXISTS updated_at DATETIME NULL;

-- customer.php now has an "Edit Details" form (previously customers had no
-- edit path at all, only create) - needs the same updated_by/updated_at
-- attribution invoices already got above.
ALTER TABLE customers ADD COLUMN IF NOT EXISTS updated_by INT NULL;
ALTER TABLE customers ADD COLUMN IF NOT EXISTS updated_at DATETIME NULL;

-- ---------- Quotation exports (PDF/Word/Excel), same as invoices ----------
INSERT IGNORE INTO permissions (perm_key, label, category) VALUES
('quotations.export', 'Export quotations (PDF/Word/Excel)', 'Quotations');

INSERT IGNORE INTO role_permissions (role_id, permission_id)
    SELECT 1, id FROM permissions WHERE perm_key = 'quotations.export';
INSERT IGNORE INTO role_permissions (role_id, permission_id)
    SELECT 2, id FROM permissions WHERE perm_key = 'quotations.export';
INSERT IGNORE INTO role_permissions (role_id, permission_id)
    SELECT 3, id FROM permissions WHERE perm_key = 'quotations.export';

SELECT 'Migration complete. Next: run insert-admin.sql if you have not already created a login.' AS result;
