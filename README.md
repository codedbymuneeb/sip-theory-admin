# SIP THEORY — Admin Panel & Backend API

Separate staff portal, PHP REST API, and MySQL database schema for the **SIP THEORY** ordering platform.

## Contents
- `admin/` — Staff Dashboard, Product & Ingredient Manager (with automatic transparent PNG cutout splitter), Orders, Customers, Inventory, Reports & Settings.
- `backend/` — PHP API endpoints (`chat.php`, `flavours.php`, `orders.php`, `auth.php`, `reservations.php`, `feedback.php`, `contact.php`, `newsletter.php`, `admin.php`) and `lib/order_assistant.php`.
- `database/` — MySQL schemas and backward-compatible migrations.

## Setup
1. Import SQL files into MySQL in order:
   - `database/schema.sql`
   - `database/admin_migration.sql`
   - `database/migrations_audit_fix.sql`
   - `database/migrations_cart_customers.sql`
2. Copy `backend/.env.example` to `backend/.env` and set your database and Groq API credentials.
3. Host on a PHP 8.1+ / MySQL server (e.g., XAMPP locally, or Railway / Render / cPanel PHP hosting for production).
