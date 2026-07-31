-- STEP 1: Run this file first to create the database.
-- In phpMyAdmin: click "Import" and choose this file.
--
-- Already have this installed? Don't re-run this - use migrate.sql instead,
-- since CREATE TABLE IF NOT EXISTS won't add new columns to tables that
-- already exist.
--
-- After importing, run insert-admin.sql to create your first login (see
-- that file for instructions) - there is no "create first admin" screen in
-- the app anymore, on purpose: an unauthenticated account-creation form is
-- a security liability, so the first account is always seeded directly.

CREATE DATABASE IF NOT EXISTS invoice_system;
USE invoice_system;

-- ============= Roles & Permissions (RBAC) =============

-- A role is a named bundle of permissions (e.g. "Administrator", "Accountant").
-- Admins can edit the built-in roles' permissions and create entirely new
-- roles from Settings -> Roles.
CREATE TABLE IF NOT EXISTS roles (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(60) NOT NULL UNIQUE,
    description VARCHAR(255) DEFAULT '',
    is_system TINYINT(1) NOT NULL DEFAULT 0,   -- system roles can't be deleted (but their permissions CAN be edited)
    deleted TINYINT(1) NOT NULL DEFAULT 0,     -- soft delete: "delete" just hides it, never removes the row
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- The fixed catalog of things a role can be granted permission to do.
-- Every backend endpoint and every nav link/button in the app checks one of
-- these via has_permission()/require_permission() in auth.php.
CREATE TABLE IF NOT EXISTS permissions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    perm_key VARCHAR(60) NOT NULL UNIQUE,      -- e.g. 'invoices.delete'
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

-- ============= Users (login accounts) =============

CREATE TABLE IF NOT EXISTS users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    email VARCHAR(100) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    role_id INT NOT NULL,
    active TINYINT(1) NOT NULL DEFAULT 1,
    must_change_password TINYINT(1) NOT NULL DEFAULT 0,
    password_changed_at DATETIME NULL,
    failed_login_attempts INT NOT NULL DEFAULT 0,
    locked_until DATETIME NULL,               -- account temporarily locked after repeated failed logins
    last_login_at DATETIME NULL,
    last_login_ip VARCHAR(45) NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (role_id) REFERENCES roles(id)
);

-- Single-use, expiring, hashed password reset tokens (both self-service
-- "forgot password" and admin-triggered resets use this same table).
-- The raw token is only ever in the emailed link - the DB stores a SHA-256
-- hash of it, so a database leak alone can't be used to reset anyone's password.
CREATE TABLE IF NOT EXISTS password_reset_tokens (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    token_hash VARCHAR(64) NOT NULL,
    expires_at DATETIME NOT NULL,
    used TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

-- Security-relevant activity log (logins, password changes, role/permission
-- changes, deletions, user activation/deactivation). Viewable from Settings
-- by anyone with the audit.view permission.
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

-- Customers table (clients - can be linked to a project/contract)
CREATE TABLE IF NOT EXISTS customers (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    email VARCHAR(100),
    phone VARCHAR(20),
    address VARCHAR(255),
    created_by INT NULL,
    updated_by INT NULL,                          -- who last saved changes via customer.php's Edit Details form, if ever
    updated_at DATETIME NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
    FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
);

-- ============= PROJECTS: client construction/finishing jobs =============
-- Rafa Lifetime Group is a CONTRACTOR (builds/finishes for clients), not a
-- developer selling its own inventory of houses/apartments - so there's no
-- unit inventory here, just one project per client job/contract.

-- Admin-managed list of service types (Settings -> Service Types). Seeded
-- with Rafa's actual service lineup; admin can add/rename/remove.
CREATE TABLE IF NOT EXISTS service_types (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(50) NOT NULL UNIQUE,
    sort_order INT DEFAULT 0,
    deleted TINYINT(1) NOT NULL DEFAULT 0   -- soft delete: hidden from pickers, but old projects/quotations keep referencing it
);

-- One client engagement: a construction/finishing job, with a contract
-- price and a milestone payment schedule.
CREATE TABLE IF NOT EXISTS projects (
    id INT AUTO_INCREMENT PRIMARY KEY,
    customer_id INT NOT NULL,
    service_type_id INT NULL,
    title VARCHAR(150) NOT NULL,                   -- e.g. "Gypsum Ceiling - Mikocheni Residence"
    location VARCHAR(255),
    description TEXT,
    contract_price DECIMAL(14,2) NOT NULL DEFAULT 0,
    retention_percent DECIMAL(5,2) DEFAULT 0,       -- % withheld from each stage payment until handover
    start_date DATE,
    status ENUM('quoted','active','completed','cancelled') DEFAULT 'active',
    created_by INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE,
    FOREIGN KEY (service_type_id) REFERENCES service_types(id) ON DELETE SET NULL,
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
);

-- Payment stages for a project (e.g. Mobilization 20%, Structure 30%, Finishing 30%, Handover 20%)
CREATE TABLE IF NOT EXISTS milestones (
    id INT AUTO_INCREMENT PRIMARY KEY,
    project_id INT NOT NULL,
    title VARCHAR(100) NOT NULL,
    percent DECIMAL(5,2) NOT NULL,
    amount DECIMAL(14,2) NOT NULL,                 -- contract_price * percent / 100
    sort_order INT DEFAULT 0,
    status ENUM('pending','invoiced','paid') DEFAULT 'pending',
    invoice_id INT NULL,          -- set once this stage has been invoiced (no FK: invoices is created after this table)
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE
);

-- Admin-managed milestone schedule templates (Settings -> Stage Templates),
-- offered as a one-click fill when creating a new project.
CREATE TABLE IF NOT EXISTS stage_templates (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    deleted TINYINT(1) NOT NULL DEFAULT 0,  -- soft delete: hidden from the one-click-fill list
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

-- ============= Invoices =============

CREATE TABLE IF NOT EXISTS invoices (
    id INT AUTO_INCREMENT PRIMARY KEY,
    invoice_number VARCHAR(20) NOT NULL UNIQUE,   -- e.g. INV-0001
    customer_id INT NOT NULL,
    invoice_date DATE NOT NULL,
    due_date DATE,
    tax_percent DECIMAL(5,2) DEFAULT 0,           -- e.g. 18.00 = 18% VAT
    discount DECIMAL(14,2) DEFAULT 0,             -- flat discount amount
    retention_amount DECIMAL(14,2) DEFAULT 0,     -- amount withheld on this invoice (construction retention)
    status ENUM('unpaid','partial','paid','overdue') DEFAULT 'unpaid',
    paid_at DATETIME NULL,
    notes TEXT,
    project_id INT NULL,                          -- linked job/contract, if this is a milestone invoice
    milestone_id INT NULL,                        -- linked stage, if this is a milestone invoice
    created_by INT NULL,
    updated_by INT NULL,                          -- who last saved changes via edit.php, if ever
    updated_at DATETIME NULL,
    deleted TINYINT(1) NOT NULL DEFAULT 0,        -- soft delete: no invoice is ever hard-deleted, only hidden
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE,
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
    FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL,
    FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE SET NULL,
    FOREIGN KEY (milestone_id) REFERENCES milestones(id) ON DELETE SET NULL
);

-- Invoice line items (many per invoice)
CREATE TABLE IF NOT EXISTS invoice_items (
    id INT AUTO_INCREMENT PRIMARY KEY,
    invoice_id INT NOT NULL,
    description VARCHAR(255) NOT NULL,
    quantity DECIMAL(10,2) NOT NULL DEFAULT 1,
    unit_price DECIMAL(14,2) NOT NULL DEFAULT 0,
    FOREIGN KEY (invoice_id) REFERENCES invoices(id) ON DELETE CASCADE
);

-- ============= Quotations (pro-forma, convert to a real invoice later) =============

CREATE TABLE IF NOT EXISTS quotations (
    id INT AUTO_INCREMENT PRIMARY KEY,
    quote_number VARCHAR(20) NOT NULL UNIQUE,      -- e.g. QUO-0001
    customer_id INT NOT NULL,
    service_type_id INT NULL,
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
    FOREIGN KEY (service_type_id) REFERENCES service_types(id) ON DELETE SET NULL,
    FOREIGN KEY (converted_invoice_id) REFERENCES invoices(id) ON DELETE SET NULL,
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS quotation_items (
    id INT AUTO_INCREMENT PRIMARY KEY,
    quotation_id INT NOT NULL,
    description VARCHAR(255) NOT NULL,
    quantity DECIMAL(10,2) NOT NULL DEFAULT 1,
    unit_price DECIMAL(14,2) NOT NULL DEFAULT 0,
    FOREIGN KEY (quotation_id) REFERENCES quotations(id) ON DELETE CASCADE
);

-- ============= Settings (branding, tax, email, theme, dashboard) =============

CREATE TABLE IF NOT EXISTS settings (
    id INT PRIMARY KEY DEFAULT 1,
    company_name VARCHAR(150) DEFAULT 'Your Business Name',
    company_address VARCHAR(255) DEFAULT '',
    company_phone VARCHAR(50) DEFAULT '',
    company_email VARCHAR(150) DEFAULT '',
    logo_path VARCHAR(255) DEFAULT NULL,           -- e.g. uploads/logo.png
    default_tax_percent DECIMAL(5,2) DEFAULT 18,   -- Tanzania standard VAT rate
    default_retention_percent DECIMAL(5,2) DEFAULT 10,  -- typical construction retention
    tax_label VARCHAR(20) DEFAULT 'VAT',
    tin VARCHAR(50) DEFAULT '',                    -- TRA Taxpayer Identification Number
    vrn VARCHAR(50) DEFAULT '',                    -- VAT Registration Number
    -- Email (SMTP) - used for password reset emails. Sending is skipped
    -- gracefully (logged, not fatal) until smtp_host is configured.
    smtp_host VARCHAR(150) DEFAULT '',
    smtp_port INT DEFAULT 587,
    smtp_encryption ENUM('none','ssl','tls') DEFAULT 'tls',
    smtp_username VARCHAR(150) DEFAULT '',
    smtp_password VARCHAR(255) DEFAULT '',
    smtp_from_email VARCHAR(150) DEFAULT '',
    smtp_from_name VARCHAR(150) DEFAULT '',
    -- Theme - each company can pick its own brand colors
    theme_primary_color VARCHAR(7) DEFAULT '#2563eb',
    theme_secondary_color VARCHAR(7) DEFAULT '#1e293b',
    -- Dashboard: comma-separated list of which stat widgets to show
    dashboard_widgets VARCHAR(255) DEFAULT 'outstanding,unpaid,partial,overdue,paid,active_projects,completed_projects,retention_held',
    session_timeout_minutes INT DEFAULT 30,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
);
INSERT IGNORE INTO settings (id) VALUES (1);

-- Pre-fill with Rafa Lifetime Group Limited's real branding (from
-- rafalifetimegroup.co.tz) so a fresh install isn't stuck on placeholders.
UPDATE settings SET
    company_name = 'Rafa Lifetime Group Limited',
    company_address = 'Goba Njia-Nne, opposite TotalEnergies, Dar es Salaam',
    company_phone = '+255 684 824 770',
    company_email = 'info@rafalifetime.com',
    theme_primary_color = '#C48F3C',
    theme_secondary_color = '#1C1F26'
WHERE id = 1;

-- Payments table - a client can pay an invoice in multiple installments.
CREATE TABLE IF NOT EXISTS payments (
    id INT AUTO_INCREMENT PRIMARY KEY,
    invoice_id INT NOT NULL,
    amount DECIMAL(14,2) NOT NULL,
    paid_on DATE NOT NULL,
    method VARCHAR(50) DEFAULT NULL,      -- e.g. Cash, Bank Transfer, Mobile Money
    note VARCHAR(255) DEFAULT NULL,
    recorded_by INT NULL,
    deleted TINYINT(1) NOT NULL DEFAULT 0, -- soft delete: removing a payment record just flags it, never erases it
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (invoice_id) REFERENCES invoices(id) ON DELETE CASCADE,
    FOREIGN KEY (recorded_by) REFERENCES users(id) ON DELETE SET NULL
);

-- ============= Seed: permission catalog =============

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
('quotations.export', 'Export quotations (PDF/Word/Excel)', 'Quotations'),
('customers.view', 'View customers', 'Customers'),
('customers.manage', 'Add/edit customers', 'Customers'),
('sales.view', 'View client projects & contracts', 'Projects'),
('sales.manage', 'Create projects, invoice stages, release retention', 'Projects'),
('users.view', 'View user accounts', 'Users & Roles'),
('users.manage', 'Create/activate/deactivate user accounts', 'Users & Roles'),
('roles.manage', 'Create/edit roles & permissions', 'Users & Roles'),
('settings.manage', 'Manage company settings', 'Settings'),
('audit.view', 'View security audit log', 'Settings');

-- ============= Seed: default roles =============

INSERT IGNORE INTO roles (id, name, description, is_system) VALUES
(1, 'Administrator', 'Full access to every feature.', 1),
(2, 'Manager', 'Runs day-to-day operations; cannot manage users, roles, or settings.', 0),
(3, 'Sales Staff', 'Handles customers, quotations, sales, and invoicing.', 0),
(4, 'Accountant', 'Handles invoices and payments.', 0);

-- Administrator: every permission
INSERT IGNORE INTO role_permissions (role_id, permission_id)
    SELECT 1, id FROM permissions;

-- Manager
INSERT IGNORE INTO role_permissions (role_id, permission_id)
    SELECT 2, id FROM permissions WHERE perm_key IN (
        'dashboard.view','invoices.view','invoices.create','invoices.edit','invoices.export',
        'payments.record','quotations.view','quotations.create','quotations.manage','quotations.export',
        'customers.view','customers.manage','sales.view','sales.manage','audit.view');

-- Sales Staff
INSERT IGNORE INTO role_permissions (role_id, permission_id)
    SELECT 3, id FROM permissions WHERE perm_key IN (
        'dashboard.view','invoices.view','invoices.create','invoices.edit','invoices.export',
        'payments.record','quotations.view','quotations.create','quotations.manage','quotations.export',
        'customers.view','customers.manage','sales.view','sales.manage');

-- Accountant
INSERT IGNORE INTO role_permissions (role_id, permission_id)
    SELECT 4, id FROM permissions WHERE perm_key IN (
        'dashboard.view','invoices.view','invoices.create','invoices.edit','invoices.export',
        'payments.record','payments.delete','customers.view','audit.view');

-- ============= Seed: service types & a default stage template =============

INSERT IGNORE INTO service_types (name, sort_order) VALUES
('Building Construction', 1), ('Gypsum & Ceiling', 2), ('Tiles & Flooring', 3),
('Electrical Installations', 4), ('Painting & Finishing', 5), ('Interior Design', 6),
('Plumbing & Sanitary', 7);

INSERT INTO stage_templates (id, name) VALUES (1, 'Standard 4-Stage');
INSERT INTO stage_template_items (template_id, title, percent, sort_order) VALUES
(1, 'Mobilization / Deposit', 20, 1),
(1, 'Structural / Rough-in Works', 30, 2),
(1, 'Finishing', 30, 3),
(1, 'Handover', 20, 4);

-- No user account is seeded here on purpose. Run insert-admin.sql next.

-- Sample data so the pages are not empty
INSERT INTO customers (name, email, phone, address) VALUES
('John Smith', 'john@example.com', '0812345678', '12 Main Street'),
('Acme Ltd', 'accounts@acme.com', '0823456789', '45 Business Park');

INSERT INTO invoices (invoice_number, customer_id, invoice_date, due_date, tax_percent, status) VALUES
('INV-0001', 1, CURDATE(), DATE_ADD(CURDATE(), INTERVAL 14 DAY), 18, 'unpaid'),
('INV-0002', 2, DATE_SUB(CURDATE(), INTERVAL 10 DAY), DATE_SUB(CURDATE(), INTERVAL 3 DAY), 0, 'paid');

INSERT INTO invoice_items (invoice_id, description, quantity, unit_price) VALUES
(1, 'Consulting service', 2, 150.00),
(1, 'Materials', 1, 75.00),
(2, 'Monthly subscription', 1, 300.00);

-- Sample project so the Projects page isn't empty on first login
INSERT INTO projects (customer_id, service_type_id, title, location, description, contract_price, retention_percent, start_date, status) VALUES
(1, 2, 'Gypsum Ceiling Design - Mikocheni Residence', 'Mikocheni, Dar es Salaam', 'Custom 3D gypsum ceiling with integrated LED lighting.', 8500000.00, 10, CURDATE(), 'active');

INSERT INTO milestones (project_id, title, percent, amount, sort_order, status) VALUES
(1, 'Mobilization / Deposit', 20, 1700000.00, 1, 'pending'),
(1, 'Structural / Rough-in Works', 30, 2550000.00, 2, 'pending'),
(1, 'Finishing', 30, 2550000.00, 3, 'pending'),
(1, 'Handover', 20, 1700000.00, 4, 'pending');
