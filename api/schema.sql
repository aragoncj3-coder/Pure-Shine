-- Pure Shine database. Safe to run more than once (tables are only created if missing).
-- config.php runs this automatically the first time the site is opened, so importing is optional.

CREATE TABLE IF NOT EXISTS users (
    id             INT AUTO_INCREMENT PRIMARY KEY,
    name           VARCHAR(100) NOT NULL,
    email          VARCHAR(150) NULL UNIQUE,
    phone          VARCHAR(20)  NULL UNIQUE,
    password_hash  VARCHAR(255) NULL,
    google_id      VARCHAR(64)  NULL UNIQUE,
    phone_verified TINYINT(1)   NOT NULL DEFAULT 0,
    is_admin       TINYINT(1)   NOT NULL DEFAULT 0,
    created_at     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS login_attempts (
    id           INT AUTO_INCREMENT PRIMARY KEY,
    identifier   VARCHAR(255) NOT NULL,
    attempted_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_attempt (identifier, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS otp_codes (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    target     VARCHAR(150) NOT NULL,
    purpose    VARCHAR(20)  NOT NULL,
    code_hash  CHAR(64)     NOT NULL,
    attempts   TINYINT      NOT NULL DEFAULT 0,
    used       TINYINT(1)   NOT NULL DEFAULT 0,
    created_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at DATETIME     NOT NULL,
    INDEX idx_otp (target, purpose)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS user_addresses (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    user_id    INT NOT NULL,
    label      VARCHAR(10)  NOT NULL DEFAULT 'Home',
    recipient  VARCHAR(100) NOT NULL,
    phone      VARCHAR(20)  NOT NULL,
    line1      VARCHAR(150) NOT NULL,
    barangay   VARCHAR(100) NOT NULL,
    city       VARCHAR(100) NOT NULL,
    province   VARCHAR(100) NOT NULL,
    postal     VARCHAR(10)  NULL,
    notes      VARCHAR(200) NULL,
    lat        DECIMAL(9,6) NULL,
    lng        DECIMAL(9,6) NULL,
    is_default TINYINT(1)   NOT NULL DEFAULT 0,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS products (
    id       INT AUTO_INCREMENT PRIMARY KEY,
    name     VARCHAR(150) NOT NULL,
    category VARCHAR(100) NOT NULL,
    price    DECIMAL(10,2) NOT NULL,
    stock    INT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS orders (
    id             INT AUTO_INCREMENT PRIMARY KEY,
    order_code     VARCHAR(20)  NOT NULL UNIQUE,
    customer_name  VARCHAR(100) NOT NULL,
    phone          VARCHAR(20)  NOT NULL,
    address        VARCHAR(500) NOT NULL,
    payment_method VARCHAR(30)  NOT NULL,
    gcash_ref      VARCHAR(100) NULL,
    status         VARCHAR(40)  NOT NULL,
    total          DECIMAL(10,2) NOT NULL,
    user_id        INT NULL,
    created_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS order_items (
    id           INT AUTO_INCREMENT PRIMARY KEY,
    order_id     INT NOT NULL,
    product_id   INT NOT NULL,
    product_name VARCHAR(150) NOT NULL,
    price        DECIMAL(10,2) NOT NULL,
    qty          INT NOT NULL,
    FOREIGN KEY (order_id)   REFERENCES orders(id)   ON DELETE CASCADE,
    FOREIGN KEY (product_id) REFERENCES products(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS messages (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    name       VARCHAR(100) NOT NULL,
    email      VARCHAR(150) NOT NULL,
    message    TEXT NOT NULL,
    is_read    TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- The products below are only added when the products table is empty. Edit them in the Admin page.
-- @@SEED@@
INSERT INTO products (name, category, price, stock) VALUES
('Dishwashing Liquid 500ml', 'Kitchen', 65.00, 40),
('Kitchen Degreaser Spray 500ml', 'Kitchen', 95.00, 25),
('Scrub Sponge (3 pack)', 'Kitchen', 45.00, 60),
('Floor Cleaner 1L', 'Floors', 120.00, 30),
('Floor Mop Cloth', 'Floors', 150.00, 20),
('Toilet Bowl Cleaner 500ml', 'Bathroom', 85.00, 35),
('Bathroom Tile Cleaner 500ml', 'Bathroom', 99.00, 25),
('Laundry Detergent Powder 1kg', 'Laundry', 130.00, 50),
('Fabric Softener 1L', 'Laundry', 110.00, 30),
('Glass and Window Cleaner 500ml', 'Kitchen', 89.00, 3);
