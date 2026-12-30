-- SIP THEORY — Admin Dashboard Safe Migration
-- Extends existing tables in `sip_theory` without duplicating them.

USE sip_theory;

-- Extend users with role, phone, and status
ALTER TABLE users
  ADD COLUMN IF NOT EXISTS role ENUM('customer', 'admin') NOT NULL DEFAULT 'customer',
  ADD COLUMN IF NOT EXISTS phone VARCHAR(40) NOT NULL DEFAULT '',
  ADD COLUMN IF NOT EXISTS status ENUM('active', 'blocked') NOT NULL DEFAULT 'active';

-- Extend flavours with stock & availability controls
ALTER TABLE flavours
  ADD COLUMN IF NOT EXISTS stock_qty INT UNSIGNED NOT NULL DEFAULT 25,
  ADD COLUMN IF NOT EXISTS low_stock_threshold INT UNSIGNED NOT NULL DEFAULT 5,
  ADD COLUMN IF NOT EXISTS is_active TINYINT(1) NOT NULL DEFAULT 1,
  ADD COLUMN IF NOT EXISTS is_available TINYINT(1) NOT NULL DEFAULT 1;

-- Expand orders status enum cleanly
ALTER TABLE orders
  MODIFY COLUMN status ENUM('Pending', 'Placed', 'Confirmed', 'Preparing', 'Out for Delivery', 'Delivered', 'Cancelled') NOT NULL DEFAULT 'Pending';

-- Extend contact_messages and feedback with moderation status
ALTER TABLE contact_messages
  ADD COLUMN IF NOT EXISTS status ENUM('pending', 'resolved') NOT NULL DEFAULT 'pending';

ALTER TABLE feedback
  ADD COLUMN IF NOT EXISTS status ENUM('visible', 'hidden') NOT NULL DEFAULT 'visible';

-- Categories table
CREATE TABLE IF NOT EXISTS categories (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name        VARCHAR(60) NOT NULL UNIQUE,
  description VARCHAR(200) DEFAULT '',
  sort_order  INT UNSIGNED NOT NULL DEFAULT 0,
  is_active   TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB;

INSERT INTO categories (name, description, sort_order) VALUES
  ('Matcha',           'Ceremonial iced matcha creations', 1),
  ('Coffee',           'Cold espresso & dark mocha drinks', 2),
  ('Frappés',          'Blended creamy signature frappés', 3),
  ('Fruit Refreshers', 'Chilled fruit coolers & mint sodas', 4),
  ('Ice Cream',        'Small-batch artisan ice cream cups', 5)
ON DUPLICATE KEY UPDATE
  description = VALUES(description),
  sort_order = VALUES(sort_order);

-- Discount coupons table
CREATE TABLE IF NOT EXISTS coupons (
  id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code             VARCHAR(40) NOT NULL UNIQUE,
  discount_percent TINYINT UNSIGNED NOT NULL,
  min_order        INT UNSIGNED NOT NULL DEFAULT 0,
  expiry_date      DATE NOT NULL,
  is_active        TINYINT(1) NOT NULL DEFAULT 1,
  created_at       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- Combo offers / promotional banners table
CREATE TABLE IF NOT EXISTS promotions (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  badge       VARCHAR(40) NOT NULL DEFAULT 'OFFER',
  title       VARCHAR(120) NOT NULL,
  description VARCHAR(255) NOT NULL,
  is_active   TINYINT(1) NOT NULL DEFAULT 1,
  created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- AI FAQs table
CREATE TABLE IF NOT EXISTS faqs (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  question    VARCHAR(255) NOT NULL,
  answer      TEXT NOT NULL,
  is_active   TINYINT(1) NOT NULL DEFAULT 1,
  updated_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- AI usage & error logs table
CREATE TABLE IF NOT EXISTS ai_logs (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  session_token VARCHAR(64) DEFAULT '',
  event_type    ENUM('request', 'error', 'rate_limit') NOT NULL DEFAULT 'request',
  message       VARCHAR(255) NOT NULL,
  created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- Additional store settings keys
INSERT INTO store_settings (setting_key, setting_value) VALUES
  ('delivery_charges', '150'),
  ('min_order_amount', '500'),
  ('social_instagram', ''),
  ('social_facebook', ''),
  ('social_whatsapp', '')
ON DUPLICATE KEY UPDATE
  setting_value = setting_value;
