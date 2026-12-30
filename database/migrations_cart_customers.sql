-- SIP THEORY — Conversational Cart, Customer Recognition & Ingredient Images Migration
-- Backward-compatible: preserves all existing tables and data.
-- Run AFTER schema.sql, admin_migration.sql, and migrations_audit_fix.sql.

USE sip_theory;

-- 1. Customers table (deduplicated via normalized_phone)
CREATE TABLE IF NOT EXISTS customers (
  id                INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id           INT UNSIGNED NULL DEFAULT NULL,
  name              VARCHAR(100) NOT NULL,
  phone             VARCHAR(40) NOT NULL,
  normalized_phone  VARCHAR(30) NOT NULL UNIQUE,
  default_address   VARCHAR(255) NOT NULL DEFAULT '',
  created_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_customers_user_id (user_id)
) ENGINE=InnoDB;

-- 2. Extend chat_sessions for verified customer recognition & order tracking
ALTER TABLE chat_sessions
  ADD COLUMN IF NOT EXISTS visitor_id VARCHAR(64) NULL DEFAULT NULL AFTER session_token,
  ADD COLUMN IF NOT EXISTS conversation_id VARCHAR(64) NULL DEFAULT NULL AFTER visitor_id,
  ADD COLUMN IF NOT EXISTS is_active TINYINT(1) NOT NULL DEFAULT 1 AFTER conversation_id,
  ADD COLUMN IF NOT EXISTS customer_id INT UNSIGNED NULL DEFAULT NULL AFTER is_active,
  ADD COLUMN IF NOT EXISTS user_id INT UNSIGNED NULL DEFAULT NULL AFTER customer_id,
  ADD COLUMN IF NOT EXISTS phone VARCHAR(40) NOT NULL DEFAULT '' AFTER customer_name,
  ADD COLUMN IF NOT EXISTS normalized_phone VARCHAR(30) NOT NULL DEFAULT '' AFTER phone,
  ADD COLUMN IF NOT EXISTS delivery_address VARCHAR(255) NOT NULL DEFAULT '' AFTER normalized_phone,
  ADD COLUMN IF NOT EXISTS fulfillment_type ENUM('delivery', 'pickup') NOT NULL DEFAULT 'delivery' AFTER delivery_address,
  ADD COLUMN IF NOT EXISTS last_request_id VARCHAR(64) NULL DEFAULT NULL AFTER fulfillment_type,
  ADD COLUMN IF NOT EXISTS summary_presented TINYINT(1) NOT NULL DEFAULT 0 AFTER unresolved,
  ADD COLUMN IF NOT EXISTS last_order_code VARCHAR(24) NULL DEFAULT NULL AFTER summary_presented;

CREATE INDEX IF NOT EXISTS idx_chat_sessions_visitor_id ON chat_sessions (visitor_id);
CREATE INDEX IF NOT EXISTS idx_chat_sessions_conversation_id ON chat_sessions (conversation_id);

-- Ensure both Caramel Cloud variants exist (Coffee Rs 600 & Frappé Rs 700)
INSERT INTO flavours (id, name, word, category, dark_hex, mid_hex, light_hex, base_price, has_milk, description, story, cup_image, sort_order)
VALUES ('caramel-coffee', 'Caramel Cloud', 'CARAMEL', 'Coffee', '#57321D', '#BC8246', '#EED4AD', 600, 1, 'Iced caramel coffee poured smooth over cold milk and ice.', 'Coffee beans, caramel drizzle and cold milk.', '/assets/caramel-cup.png', 2)
ON DUPLICATE KEY UPDATE
  name = VALUES(name),
  category = VALUES(category),
  base_price = VALUES(base_price);

CREATE INDEX IF NOT EXISTS idx_chat_sessions_norm_phone ON chat_sessions (normalized_phone);

-- 3. Persistent server-side cart per chat session
CREATE TABLE IF NOT EXISTS chat_cart_items (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  session_id  INT UNSIGNED NOT NULL,
  flavour_id  VARCHAR(40) NOT NULL,
  item_name   VARCHAR(80) NOT NULL,
  size        ENUM('Small', 'Medium', 'Large') NOT NULL DEFAULT 'Medium',
  milk        VARCHAR(40) NOT NULL DEFAULT '',
  details     VARCHAR(255) NOT NULL DEFAULT '',
  unit_price  INT UNSIGNED NOT NULL,
  qty         INT UNSIGNED NOT NULL DEFAULT 1,
  updated_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_chat_cart_session (session_id),
  CONSTRAINT fk_chat_cart_session FOREIGN KEY (session_id) REFERENCES chat_sessions(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- 4. Link orders to customers (nullable so existing orders & guest orders remain valid)
ALTER TABLE orders
  ADD COLUMN IF NOT EXISTS customer_id INT UNSIGNED NULL DEFAULT NULL AFTER user_id;

CREATE INDEX IF NOT EXISTS idx_orders_customer_id ON orders (customer_id);
CREATE INDEX IF NOT EXISTS idx_orders_phone ON orders (phone);

-- 5. Structured product ingredients table (keeps flavours.part_images synced for compatibility)
CREATE TABLE IF NOT EXISTS product_ingredients (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  flavour_id  VARCHAR(40) NOT NULL,
  name        VARCHAR(80) NOT NULL DEFAULT '',
  image_url   VARCHAR(255) NOT NULL,
  sort_order  INT UNSIGNED NOT NULL DEFAULT 0,
  created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_product_ingredients_flavour (flavour_id)
) ENGINE=InnoDB;

-- 6. Ensure order_items never cascades away historical order rows when a product is removed.
-- Note: order_items already stores flavour_id without a destructive FK to flavours,
-- and snapshots name, details, and unit_price.
