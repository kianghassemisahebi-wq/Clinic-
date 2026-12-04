-- db.sql — ساختار دیتابیس (install.php این فایل را خودکار اجرا می‌کند)
-- MySQL 5.7+ / MariaDB 10.3+

CREATE TABLE IF NOT EXISTS services (
  id          VARCHAR(30) PRIMARY KEY,
  name        VARCHAR(120) NOT NULL,
  description VARCHAR(400) NOT NULL DEFAULT '',
  keywords    VARCHAR(255) NOT NULL DEFAULT '',
  price       INT NOT NULL DEFAULT 0,
  duration    INT NOT NULL DEFAULT 30,
  renew_days  INT NULL,
  sort        INT NOT NULL DEFAULT 0,
  active      TINYINT NOT NULL DEFAULT 1
) DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS doctors (
  id      VARCHAR(30) PRIMARY KEY,
  name    VARCHAR(120) NOT NULL,
  role    VARCHAR(160) NOT NULL DEFAULT '',
  bio     VARCHAR(300) NOT NULL DEFAULT '',
  keyword VARCHAR(60) NOT NULL DEFAULT '',
  photo   VARCHAR(255) NOT NULL DEFAULT '',
  sort    INT NOT NULL DEFAULT 0,
  active  TINYINT NOT NULL DEFAULT 1
) DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS clients (
  phone      VARCHAR(15) PRIMARY KEY,
  name       VARCHAR(120) NOT NULL,
  notes      TEXT NULL,
  created_at INT NOT NULL DEFAULT 0
) DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS bookings (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  code        VARCHAR(20) NOT NULL UNIQUE,
  name        VARCHAR(120) NOT NULL,
  phone       VARCHAR(15) NOT NULL,
  service_id  VARCHAR(30) NOT NULL,
  doctor_id   VARCHAR(30) NOT NULL,
  date        DATE NOT NULL,
  time        CHAR(5) NOT NULL,
  status      VARCHAR(10) NOT NULL DEFAULT 'new',     -- pending | new | ok | done | noshow | cancel
  source      VARCHAR(20) NOT NULL DEFAULT 'site',    -- site | bale | telegram | sms | admin
  pay_type    VARCHAR(10) NOT NULL DEFAULT 'clinic',  -- clinic | deposit | full | package
  paid_amount INT NOT NULL DEFAULT 0,
  authority   VARCHAR(64) NULL,
  ref_id      VARCHAR(64) NULL,
  package_id  INT NULL,
  hold_until  INT NULL,
  notes       TEXT NULL,
  reminded    TINYINT NOT NULL DEFAULT 0,
  renew_sent  TINYINT NOT NULL DEFAULT 0,
  survey_sent TINYINT NOT NULL DEFAULT 0,
  created_at  INT NOT NULL DEFAULT 0,
  INDEX idx_slot (doctor_id, date, time),
  INDEX idx_phone (phone),
  INDEX idx_date (date)
) DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS package_types (
  id         INT AUTO_INCREMENT PRIMARY KEY,
  name       VARCHAR(160) NOT NULL,
  service_id VARCHAR(30) NOT NULL,
  sessions   INT NOT NULL,
  price      INT NOT NULL,
  active     TINYINT NOT NULL DEFAULT 1
) DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS client_packages (
  id         INT AUTO_INCREMENT PRIMARY KEY,
  phone      VARCHAR(15) NOT NULL,
  type_id    INT NOT NULL,
  name       VARCHAR(160) NOT NULL,
  service_id VARCHAR(30) NOT NULL,
  total      INT NOT NULL,
  remaining  INT NOT NULL,
  price      INT NOT NULL,
  paid       TINYINT NOT NULL DEFAULT 0,
  method     VARCHAR(10) NOT NULL DEFAULT 'online',   -- online | clinic
  authority  VARCHAR(64) NULL,
  ref_id     VARCHAR(64) NULL,
  created_at INT NOT NULL DEFAULT 0,
  INDEX idx_phone (phone)
) DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS photos (
  id         INT AUTO_INCREMENT PRIMARY KEY,
  phone      VARCHAR(15) NOT NULL,
  booking_id INT NULL,
  kind       VARCHAR(10) NOT NULL DEFAULT 'other',     -- before | after | other
  file       VARCHAR(80) NOT NULL,
  created_at INT NOT NULL DEFAULT 0,
  INDEX idx_phone (phone)
) DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS reviews (
  id         INT AUTO_INCREMENT PRIMARY KEY,
  booking_id INT NOT NULL,
  phone      VARCHAR(15) NOT NULL,
  name       VARCHAR(120) NOT NULL,
  service    VARCHAR(120) NOT NULL DEFAULT '',
  token      VARCHAR(40) NOT NULL UNIQUE,
  rating     INT NULL,
  text       TEXT NULL,
  status     VARCHAR(10) NOT NULL DEFAULT 'waiting',   -- waiting | pending | approved | hidden
  created_at INT NOT NULL DEFAULT 0
) DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS otp_codes (
  phone      VARCHAR(15) PRIMARY KEY,
  code_hash  VARCHAR(64) NOT NULL,
  expires_at INT NOT NULL,
  attempts   INT NOT NULL DEFAULT 0
) DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS rate_limits (
  k            VARCHAR(80) PRIMARY KEY,
  window_start INT NOT NULL,
  hits         INT NOT NULL
) DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS bot_sessions (
  platform   VARCHAR(20) NOT NULL,
  chat_id    VARCHAR(64) NOT NULL,
  state      TEXT NOT NULL,
  PRIMARY KEY (platform, chat_id)
) DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS admins (
  id       INT AUTO_INCREMENT PRIMARY KEY,
  username VARCHAR(60) NOT NULL UNIQUE,
  pass     VARCHAR(255) NOT NULL
) DEFAULT CHARSET=utf8mb4;
