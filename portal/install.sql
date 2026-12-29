-- Licenčný portál WMS – databáza (samostatná, nie databáza WMS).
-- Spustenie:  mysql -u … -p NAZOV_DATABAZY < install.sql   (opakovateľné)
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS admins (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  username      VARCHAR(60)  NOT NULL,
  full_name     VARCHAR(120) NOT NULL DEFAULT '',
  password_hash VARCHAR(255) NOT NULL,
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_login_at DATETIME         NULL,
  PRIMARY KEY (id), UNIQUE KEY uq_admin (username)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS settings (
  skey   VARCHAR(80) NOT NULL,
  svalue TEXT        NOT NULL,
  PRIMARY KEY (skey)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS customers (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name       VARCHAR(200) NOT NULL,
  ico        VARCHAR(20)  NOT NULL DEFAULT '',
  dic        VARCHAR(20)  NOT NULL DEFAULT '',
  ic_dph     VARCHAR(20)  NOT NULL DEFAULT '',
  street     VARCHAR(200) NOT NULL DEFAULT '',
  city       VARCHAR(120) NOT NULL DEFAULT '',
  zip        VARCHAR(12)  NOT NULL DEFAULT '',
  country    VARCHAR(60)  NOT NULL DEFAULT 'Slovensko',
  contact    VARCHAR(120) NOT NULL DEFAULT '',
  email      VARCHAR(160) NOT NULL DEFAULT '',
  phone      VARCHAR(40)  NOT NULL DEFAULT '',
  note       TEXT             NULL,
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id), KEY idx_c_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS licenses (
  id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  number         VARCHAR(20)  NOT NULL,
  customer_id    INT UNSIGNED NOT NULL,
  modules        TEXT         NOT NULL,
  max_users      INT          NOT NULL DEFAULT 0,
  max_scanners   INT          NOT NULL DEFAULT 0,
  max_warehouses INT          NOT NULL DEFAULT 0,
  max_companies  INT          NOT NULL DEFAULT 1,
  max_installs   INT          NOT NULL DEFAULT 1,   -- povolený počet inštalácií, 0 = bez obmedzenia
  valid_until    DATE             NULL,
  domain         VARCHAR(120) NOT NULL DEFAULT '',
  sold_at        DATE         NOT NULL,
  price          DECIMAL(12,2) NOT NULL DEFAULT 0,
  currency       VARCHAR(3)   NOT NULL DEFAULT 'EUR',
  note           TEXT             NULL,
  status         ENUM('active','revoked') NOT NULL DEFAULT 'active',
  revoke_reason  VARCHAR(255) NOT NULL DEFAULT '',
  revision       INT          NOT NULL DEFAULT 1,
  code           TEXT         NOT NULL,
  created_by     INT UNSIGNED     NULL,
  created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id), UNIQUE KEY uq_lic_number (number), KEY idx_lic_cust (customer_id),
  CONSTRAINT fk_lic_cust FOREIGN KEY (customer_id) REFERENCES customers(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Inštalácie, ktoré sa nahlásili; koľko ich licencia dovolí, určuje licenses.max_installs
CREATE TABLE IF NOT EXISTS installs (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  license_id  INT UNSIGNED     NULL,
  slot        VARCHAR(8)   NOT NULL DEFAULT '',    -- ok / over / off / gone (lib/app.php)
  lic_number  VARCHAR(20)  NOT NULL DEFAULT '',
  install_id  VARCHAR(40)  NOT NULL,
  host        VARCHAR(190) NOT NULL DEFAULT '',
  push_url    VARCHAR(255) NOT NULL DEFAULT '',
  push_result VARCHAR(255) NOT NULL DEFAULT '',
  lic_code    TEXT             NULL,               -- platný kód licencie, ktorú portál nepozná (po resete) – dá sa obnoviť
  brand       VARCHAR(80)  NOT NULL DEFAULT '',
  version     VARCHAR(20)  NOT NULL DEFAULT '',
  mode        VARCHAR(20)  NOT NULL DEFAULT '',
  modules     TEXT             NULL,
  usage_json  TEXT             NULL,
  php         VARCHAR(20)  NOT NULL DEFAULT '',
  ip          VARCHAR(45)  NOT NULL DEFAULT '',
  checkins    INT          NOT NULL DEFAULT 0,
  first_seen  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_seen   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id), UNIQUE KEY uq_inst (install_id, lic_number), KEY idx_inst_lic (license_id), KEY idx_inst_seen (last_seen)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS log (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  admin_id   INT UNSIGNED     NULL,
  action     VARCHAR(40)  NOT NULL,
  detail     VARCHAR(500) NOT NULL DEFAULT '',
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id), KEY idx_log_time (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- pokusy o prihlásenie (obmedzenie hádania hesla – podľa IP aj mena)
CREATE TABLE IF NOT EXISTS login_attempts (
  id       INT UNSIGNED NOT NULL AUTO_INCREMENT,
  ip       VARCHAR(45)  NOT NULL DEFAULT '',
  username VARCHAR(60)  NOT NULL DEFAULT '',
  ok       TINYINT      NOT NULL DEFAULT 0,
  at       DATETIME     NOT NULL,
  PRIMARY KEY (id), KEY idx_la_ip (ip, at), KEY idx_la_user (username, at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Štatistika používania inštalácií po dňoch – len počty, nič citlivé
-- (WMS ich posiela pri hlásení každých 5 minút)
CREATE TABLE IF NOT EXISTS install_stats (
  install_id   CHAR(32)     NOT NULL,
  day          DATE         NOT NULL,
  checkins     INT UNSIGNED NOT NULL DEFAULT 0,
  web_views    INT UNSIGNED NOT NULL DEFAULT 0,
  scan_req_app INT UNSIGNED NOT NULL DEFAULT 0,
  scan_req_web INT UNSIGNED NOT NULL DEFAULT 0,
  scans        INT UNSIGNED NOT NULL DEFAULT 0,
  login_pc     INT UNSIGNED NOT NULL DEFAULT 0,
  login_scan   INT UNSIGNED NOT NULL DEFAULT 0,
  docs         INT UNSIGNED NOT NULL DEFAULT 0,
  peak_users   INT UNSIGNED NOT NULL DEFAULT 0,
  peak_scanners INT UNSIGNED NOT NULL DEFAULT 0,
  peak_app     INT UNSIGNED NOT NULL DEFAULT 0,
  peak_web     INT UNSIGNED NOT NULL DEFAULT 0,
  active_min   INT UNSIGNED NOT NULL DEFAULT 0,
  active_sec   INT UNSIGNED NOT NULL DEFAULT 0,
  products     INT UNSIGNED NOT NULL DEFAULT 0,
  last_at      DATETIME         NULL,
  PRIMARY KEY (install_id, day),
  KEY idx_stats_day (day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
