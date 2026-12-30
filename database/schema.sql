-- SIP THEORY — Complete MySQL Schema (XAMPP / phpMyAdmin)
-- Import this file in phpMyAdmin or run via MySQL CLI:
--   mysql -u root < database/schema.sql

CREATE DATABASE IF NOT EXISTS sip_theory
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE sip_theory;

CREATE TABLE IF NOT EXISTS flavours (
  id          VARCHAR(40) PRIMARY KEY,
  name        VARCHAR(80) NOT NULL,
  word        VARCHAR(40) NOT NULL,
  category    ENUM('Matcha', 'Coffee', 'Frappés', 'Fruit Refreshers', 'Ice Cream') NOT NULL,
  dark_hex    CHAR(7) NOT NULL,
  mid_hex     CHAR(7) NOT NULL,
  light_hex   CHAR(7) NOT NULL,
  base_price  INT UNSIGNED NOT NULL,
  has_milk    TINYINT(1) NOT NULL DEFAULT 1,
  description VARCHAR(255) NOT NULL,
  story       VARCHAR(255) NOT NULL,
  cup_image   VARCHAR(255) DEFAULT NULL,
  sort_order  INT UNSIGNED NOT NULL DEFAULT 0
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS users (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name          VARCHAR(100) NOT NULL,
  email         VARCHAR(180) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS orders (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_code     VARCHAR(24) NOT NULL UNIQUE,
  customer_name  VARCHAR(100) DEFAULT 'Guest',
  phone          VARCHAR(40) DEFAULT '',
  address        VARCHAR(255) DEFAULT '',
  payment_method VARCHAR(50) DEFAULT 'Cash on Delivery (Demo)',
  subtotal       INT UNSIGNED NOT NULL,
  status         ENUM('Placed', 'Preparing', 'Out for Delivery', 'Delivered') NOT NULL DEFAULT 'Preparing',
  created_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS order_items (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id    INT UNSIGNED NOT NULL,
  flavour_id  VARCHAR(40) NOT NULL,
  name        VARCHAR(80) NOT NULL,
  details     VARCHAR(255) NOT NULL,
  unit_price  INT UNSIGNED NOT NULL,
  qty         INT UNSIGNED NOT NULL,
  CONSTRAINT fk_order_items_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS newsletter_subscribers (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  email       VARCHAR(180) NOT NULL UNIQUE,
  created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS reservations (
  id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  reservation_code VARCHAR(24) NOT NULL UNIQUE,
  guest_name       VARCHAR(100) NOT NULL,
  phone            VARCHAR(40) NOT NULL,
  reserve_date     DATE NOT NULL,
  reserve_time     VARCHAR(20) NOT NULL,
  guests           INT UNSIGNED NOT NULL DEFAULT 2,
  notes            VARCHAR(255) DEFAULT NULL,
  created_at       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS feedback (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  author      VARCHAR(80) NOT NULL,
  flavour     VARCHAR(80) DEFAULT 'General',
  rating      TINYINT UNSIGNED NOT NULL,
  comment     TEXT NOT NULL,
  created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS contact_messages (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name        VARCHAR(100) NOT NULL,
  email       VARCHAR(180) NOT NULL,
  subject     VARCHAR(140) NOT NULL,
  message     TEXT NOT NULL,
  created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS chat_sessions (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  session_token   VARCHAR(64) NOT NULL UNIQUE,
  customer_name   VARCHAR(100) DEFAULT 'Guest',
  unresolved      TINYINT(1) NOT NULL DEFAULT 0,
  created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS chat_messages (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  session_id  INT UNSIGNED NOT NULL,
  role        ENUM('user', 'assistant') NOT NULL,
  message     TEXT NOT NULL,
  intent      VARCHAR(40) DEFAULT 'general',
  created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_chat_messages_session FOREIGN KEY (session_id) REFERENCES chat_sessions(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS notifications (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  type        ENUM('inquiry', 'feedback', 'cancellation', 'unresolved') NOT NULL,
  title       VARCHAR(140) NOT NULL,
  body        VARCHAR(255) NOT NULL,
  is_read     TINYINT(1) NOT NULL DEFAULT 0,
  created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS order_cancellations (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_code  VARCHAR(24) NOT NULL,
  reason      VARCHAR(255) NOT NULL,
  status      ENUM('Requested', 'Approved', 'Rejected') NOT NULL DEFAULT 'Requested',
  created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS store_settings (
  setting_key   VARCHAR(60) PRIMARY KEY,
  setting_value TEXT NOT NULL,
  updated_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

INSERT INTO store_settings (setting_key, setting_value) VALUES
  ('store_name', 'SIP THEORY'),
  ('store_location', 'Concept Lounge, Gulberg III, Lahore (Demo Store)'),
  ('opening_hours', 'Every day 12:00 PM – 12:00 AM'),
  ('delivery_info', 'Demo delivery across city in 30–45 mins. Free delivery above Rs 1,200 (Rs 150 standard).'),
  ('payment_methods', 'Cash on Delivery (Demo), Card Payment (Demo), JazzCash / EasyPaisa (Demo)'),
  ('contact_info', 'hello@siptheory.demo | +92 300 0000000')
ON DUPLICATE KEY UPDATE
  setting_value = VALUES(setting_value);

INSERT INTO flavours (id, name, word, category, dark_hex, mid_hex, light_hex, base_price, has_milk, description, story, cup_image, sort_order) VALUES
  ('matcha',          'Matcha Ritual',    'MATCHA',     'Matcha',           '#294D32', '#8EA85D', '#E3EBCB', 650, 1, 'Whisked green tea poured over cold milk and ice.',  'Green tea leaves and matcha powder, whisked smooth.', NULL, 1),
  ('caramel',         'Caramel Cloud',    'CARAMEL',    'Frappés',          '#57321D', '#BC8246', '#EED4AD', 700, 1, 'Coffee and cream with ribbons of caramel.',         'Coffee beans, caramel cubes and soft cream.',         NULL, 2),
  ('strawberry',      'Strawberry Crush', 'STRAWBERRY', 'Frappés',          '#B72C50', '#F19CB3', '#FFE3E9', 680, 1, 'Crushed strawberries blended with pink cream.',     'Strawberries, fresh leaves and pink cream splashes.', NULL, 3),
  ('mango',           'Tropical Escape',  'MANGO',      'Fruit Refreshers', '#E98B13', '#FFC443', '#FFF0AF', 620, 0, 'Mango and passion fruit over ice.',                 'Mango, passion fruit and tropical leaves.',           NULL, 4),
  ('berry',           'Berry Dream',      'BERRY',      'Fruit Refreshers', '#514079', '#A28ACB', '#E5D9FA', 640, 0, 'Blueberry cooler with a hint of lavender.',         'Blueberries, lavender and petals.',                   NULL, 5),
  ('mocha',           'Midnight Mocha',   'MOCHA',      'Coffee',           '#251710', '#62402D', '#B08B70', 720, 1, 'Dark cocoa and espresso, served cold.',             'Chocolate chunks, cocoa and coffee beans.',           NULL, 6),
  ('mint-margarita',  'Mint Margarita',   'MINT',       'Fruit Refreshers', '#123D2A', '#4C8A5E', '#DDF0DF', 520, 0, 'Crushed fresh mint, lemon juice, kala namak and chilled soda.', '12-15 pudina pattay, lemon juice, cheeni, kala namak, barf and soda.', NULL, 7),
  ('pista-kulfi',     'Pista Kulfi',      'PISTA',      'Ice Cream',        '#4F5B2A', '#9AA66A', '#E8EDCF', 580, 1, 'Creamy pistachio kulfi ice cream with aromatic cardamom.', 'Whipping cream, condensed milk, vanilla, pisa pista and ilaichi powder.', NULL, 8),
  ('cookies-cream',   'Cookies & Cream',  'COOKIES',    'Ice Cream',        '#101A30', '#3B4A6B', '#DDE2EE', 560, 1, 'Classic cream swirled with crunchy chocolate cream biscuits.', 'Whipping cream, condensed milk, vanilla and chocolate cream biscuits.', NULL, 9),
  ('caramel-biscuit', 'Caramel Biscuit',  'BISCUIT',    'Ice Cream',        '#5A2F12', '#B5713C', '#F1D6B3', 620, 1, 'Velvety cream loaded with caramelised biscuit spread and crunch.', 'Whipping cream, condensed milk, vanilla, biscuit spread and caramel biscuits.', NULL, 10),
  ('coconut',         'Coconut',          'COCONUT',    'Ice Cream',        '#12696E', '#4FB3B8', '#E0F6F5', 590, 1, 'Smooth coconut cream ice cream dusted with toasted khopra.', 'Whipping cream, condensed milk, vanilla, coconut cream and bhuna khopra.', NULL, 11),
  ('kesar-rose',      'Kesar Rose',       'KESAR',      'Ice Cream',        '#A8455F', '#E8A4B0', '#FDEBEE', 640, 1, 'Fragrant saffron and rose ice cream finished with roasted almonds.', 'Whipping cream, condensed milk, vanilla, kesar, rose syrup and badam.', NULL, 12)
ON DUPLICATE KEY UPDATE
  name = VALUES(name),
  word = VALUES(word),
  category = VALUES(category),
  dark_hex = VALUES(dark_hex),
  mid_hex = VALUES(mid_hex),
  light_hex = VALUES(light_hex),
  base_price = VALUES(base_price),
  has_milk = VALUES(has_milk),
  description = VALUES(description),
  story = VALUES(story),
  sort_order = VALUES(sort_order);
