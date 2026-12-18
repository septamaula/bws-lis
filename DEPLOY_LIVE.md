# BWS LIS — Live cPanel Deployment Structure (`dr-apps.id/bws-lis`)

Reference structure from initial cPanel deployment setup:

## 1. Public URLs
- **Portal Hub**: `https://dr-apps.id/bws-lis/`
- **Unified Portal (`fe/`)**: `https://dr-apps.id/bws-lis/admin/`
  - Admin / Operational Panel: `https://dr-apps.id/bws-lis/admin/dashboard`
  - Employee Learning Portal (PWA): `https://dr-apps.id/bws-lis/admin/employee`
- **API Health Check**: `https://dr-apps.id/bws-lis/api/health`

## 2. cPanel Server Paths (`/home/drappsid`)
- **Laravel Core & Vendor (outside `public_html`)**: `/home/drappsid/bws_lis_laravel/`
  - Contains `app/`, `bootstrap/`, `config/`, `database/`, `resources/`, `routes/`, `storage/`, `vendor/`, and `.env` (no trailing space in folder name).
- **Public Web Entry**: `/home/drappsid/public_html/bws-lis/`
  - Contains `.htaccess`, `index.php`, `admin/` (single built `fe/` SPA, including the employee area at `/employee`), and symlink `storage -> ~/bws_lis_laravel/storage/app/public`.
- **Database**: `drappsid_bws_lis` (`127.0.0.1:3306`)

## 3. Build Flags for Subfolder Deployment
- **Unified Portal (`fe/`)**:
  - `VITE_BASE_PATH=/bws-lis/admin/`
  - `VITE_API_BASE_URL=/bws-lis/api`
  - The service worker (PWA) is registered only inside the employee area (`/employee`); its manifest `start_url` points there automatically from `VITE_BASE_PATH`.

## 4. Server Requirements & Permissions
- **PHP Version**: PHP **8.3** or **8.4** (Laravel 13 requires PHP >= 8.3).
- **Linux Permissions** (required on LiteSpeed/cPanel when extracting archives built on Windows):
  ```bash
  find ~/bws_lis_laravel -type d -exec chmod 755 {} \;
  find ~/bws_lis_laravel -type f -exec chmod 644 {} \;
  find ~/public_html/bws-lis -type d -exec chmod 755 {} \;
  find ~/public_html/bws-lis -type f -exec chmod 644 {} \;
  ```

## 5. Reset Transaction Data (Keep Master & Config)
- SQL script: [truncate_transactions_keep_master.sql](be/database/sql/truncate_transactions_keep_master.sql)
- Import/run via cPanel **phpMyAdmin** on `drappsid_bws_lis` after ensuring all latest migrations (`program_employee_budgets`, `competencies`, `financial_transactions` claim columns, etc.) exist on live.
