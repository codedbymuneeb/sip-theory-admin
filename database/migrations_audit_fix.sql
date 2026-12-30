-- SIP THEORY — Audit Fix Reversible Migration
-- Safely adds user_id relation to orders and performance indexes.
-- Run AFTER schema.sql and admin_migration.sql.
-- Existing data is completely preserved.

USE sip_theory;

-- 1. Link orders to registered users (nullable so guest orders continue to work)
ALTER TABLE orders
  ADD COLUMN IF NOT EXISTS user_id INT UNSIGNED NULL DEFAULT NULL AFTER order_code;

-- 1b. Store optional uploaded ingredient cutout images (JSON array of URL paths)
ALTER TABLE flavours
  ADD COLUMN IF NOT EXISTS part_images TEXT NULL DEFAULT NULL AFTER cup_image;

-- 2. Add performance indexes (wrapped safely via duplicate-key-free names)
-- Note: MySQL/MariaDB supports CREATE INDEX IF NOT EXISTS on MariaDB (XAMPP default).
CREATE INDEX IF NOT EXISTS idx_orders_user_id ON orders (user_id);
CREATE INDEX IF NOT EXISTS idx_orders_status ON orders (status);
CREATE INDEX IF NOT EXISTS idx_orders_created_at ON orders (created_at);
CREATE INDEX IF NOT EXISTS idx_order_items_flavour_id ON order_items (flavour_id);
CREATE INDEX IF NOT EXISTS idx_feedback_status ON feedback (status);
CREATE INDEX IF NOT EXISTS idx_contact_messages_status ON contact_messages (status);
CREATE INDEX IF NOT EXISTS idx_notifications_is_read ON notifications (is_read);
CREATE INDEX IF NOT EXISTS idx_chat_messages_session_id ON chat_messages (session_id);

-- ---------------------------------------------------------------------------
-- ROLLBACK (run manually only if reverting this migration):
-- DROP INDEX IF EXISTS idx_orders_user_id ON orders;
-- DROP INDEX IF EXISTS idx_orders_status ON orders;
-- DROP INDEX IF EXISTS idx_orders_created_at ON orders;
-- DROP INDEX IF EXISTS idx_order_items_flavour_id ON order_items;
-- DROP INDEX IF EXISTS idx_feedback_status ON feedback;
-- DROP INDEX IF EXISTS idx_contact_messages_status ON contact_messages;
-- DROP INDEX IF EXISTS idx_notifications_is_read ON notifications;
-- DROP INDEX IF EXISTS idx_chat_messages_session_id ON chat_messages;
-- ALTER TABLE orders DROP COLUMN IF EXISTS user_id;
-- ---------------------------------------------------------------------------
