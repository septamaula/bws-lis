# BWS LIS — Live cPanel Deployment Structure (`dr-apps.id/bws-lis`)

Reference structure from initial cPanel deployment setup:

## 1. Public URLs
- **Portal Hub**: `https://dr-apps.id/bws-lis/`
- **Admin / Operational Portal (`fe/`)**: `https://dr-apps.id/bws-lis/admin/`
- **Mobile PWA Portal (`pwa-portal/`)**: `https://dr-apps.id/bws-lis/mobile/`
- **API Health Check**: `https://dr-apps.id/bws-lis/api/health`

## 2. cPanel Server Paths (`/home/drappsid`)
- **Laravel Core & Vendor (outside `public_html`)**: `/home/drappsid/bws_lis_laravel/`
  - Contains `app/`, `bootstrap/`, `config/`, `database/`, `resources/`, `routes/`, `storage/`, `vendor/`, and `.env` (no trailing space in folder name).
- **Public Web Entry**: `/home/drappsid/public_html/bws-lis/`
  - Contains `.htaccess`, `index.php`, `admin/` (built `fe/`), `mobile/` (built `pwa-portal/`), and symlink `storage -> ~/bws_lis_laravel/storage/app/public`.
- **Database**: `drappsid_bws_lis` (`127.0.0.1:3306`)

## 3. Build Flags for Subfolder Deployment
- **Operational Portal (`fe/`)**:
  - `VITE_BASE_PATH=/bws-lis/admin/`
  - `VITE_API_BASE_URL=/bws-lis/api`
- **Mobile PWA (`pwa-portal/`)**:
  - `VITE_BASE_PATH=/bws-lis/mobile/`
  - `VITE_API_BASE_URL=/bws-lis/api`
  - `VITE_OPS_URL=/bws-lis/admin`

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
