CREATE DATABASE IF NOT EXISTS plc_system;
USE plc_system;

SET FOREIGN_KEY_CHECKS = 0;
DROP TABLE IF EXISTS erp_payments;
DROP TABLE IF EXISTS erp_bills;
DROP TABLE IF EXISTS erp_room_assignments;
DROP TABLE IF EXISTS erp_customers;
DROP TABLE IF EXISTS PLCdeployment;
DROP TABLE IF EXISTS roomdeployment;
DROP TABLE IF EXISTS PLCdevices;
SET FOREIGN_KEY_CHECKS = 1;

CREATE TABLE IF NOT EXISTS PLCdevices (
  device_id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(50) NOT NULL,
  IP_address VARCHAR(15) NOT NULL UNIQUE,
  fw VARCHAR(20) NOT NULL,
  switch_count INT NOT NULL,
  power FLOAT NOT NULL DEFAULT 0,
  status VARCHAR(2) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS roomdeployment (
  room_id INT AUTO_INCREMENT PRIMARY KEY,
  roomnoname VARCHAR(20) NOT NULL,
  bldgno VARCHAR(20) NOT NULL,
  appliances INT NOT NULL DEFAULT 0,
  ipaddress VARCHAR(15) NOT NULL,
  CONSTRAINT fk_room_plc_ip
    FOREIGN KEY (ipaddress) REFERENCES PLCdevices(IP_address)
    ON UPDATE CASCADE
    ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS PLCdeployment (
  deployment_id INT AUTO_INCREMENT PRIMARY KEY,
  room_id INT NOT NULL,
  appliance_name VARCHAR(50) NOT NULL,
  appliance_id INT NOT NULL,
  brand VARCHAR(50) NOT NULL DEFAULT '-',
  ipaddress VARCHAR(15) NULL,
  power FLOAT NOT NULL DEFAULT 0,
  hp FLOAT NOT NULL DEFAULT 0,
  current FLOAT NOT NULL DEFAULT 0,
  status VARCHAR(2) NOT NULL,
  CONSTRAINT fk_deployment_room
    FOREIGN KEY (room_id) REFERENCES roomdeployment(room_id)
    ON UPDATE CASCADE
    ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE INDEX idx_room_ip ON roomdeployment(ipaddress);
CREATE INDEX idx_deploy_room ON PLCdeployment(room_id);

CREATE TABLE IF NOT EXISTS erp_customers (
  customer_id INT AUTO_INCREMENT PRIMARY KEY,
  full_name VARCHAR(120) NOT NULL,
  customer_type VARCHAR(20) NOT NULL DEFAULT 'HOMEOWNER',
  contact_no VARCHAR(30) NOT NULL DEFAULT '',
  email VARCHAR(120) NOT NULL DEFAULT '',
  address VARCHAR(255) NOT NULL DEFAULT '',
  registration_status VARCHAR(20) NOT NULL DEFAULT 'PENDING',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  approved_at DATETIME NULL,
  notes TEXT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS erp_room_assignments (
  assignment_id INT AUTO_INCREMENT PRIMARY KEY,
  customer_id INT NOT NULL,
  room_id INT NOT NULL,
  assigned_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  ended_at DATETIME NULL,
  active TINYINT(1) NOT NULL DEFAULT 1,
  notes VARCHAR(255) NOT NULL DEFAULT '',
  CONSTRAINT fk_erp_assignment_customer
    FOREIGN KEY (customer_id) REFERENCES erp_customers(customer_id)
    ON UPDATE CASCADE ON DELETE CASCADE,
  CONSTRAINT fk_erp_assignment_room
    FOREIGN KEY (room_id) REFERENCES roomdeployment(room_id)
    ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS erp_bills (
  bill_id INT AUTO_INCREMENT PRIMARY KEY,
  customer_id INT NOT NULL,
  room_id INT NOT NULL,
  billing_period VARCHAR(7) NOT NULL,
  previous_reading DECIMAL(12,2) NOT NULL DEFAULT 0,
  current_reading DECIMAL(12,2) NOT NULL DEFAULT 0,
  consumption_kwh DECIMAL(12,2) NOT NULL DEFAULT 0,
  rate_per_kwh DECIMAL(12,2) NOT NULL DEFAULT 0,
  amount_due DECIMAL(12,2) NOT NULL DEFAULT 0,
  amount_paid DECIMAL(12,2) NOT NULL DEFAULT 0,
  due_date DATE NOT NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'UNPAID',
  notification_level VARCHAR(20) NOT NULL DEFAULT 'GREEN',
  cashier_name VARCHAR(120) NOT NULL DEFAULT '',
  paid_at DATETIME NULL,
  notes VARCHAR(255) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_erp_bill_period (customer_id, room_id, billing_period),
  CONSTRAINT fk_erp_bill_customer
    FOREIGN KEY (customer_id) REFERENCES erp_customers(customer_id)
    ON UPDATE CASCADE ON DELETE CASCADE,
  CONSTRAINT fk_erp_bill_room
    FOREIGN KEY (room_id) REFERENCES roomdeployment(room_id)
    ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS erp_payments (
  payment_id INT AUTO_INCREMENT PRIMARY KEY,
  bill_id INT NOT NULL,
  amount_paid DECIMAL(12,2) NOT NULL DEFAULT 0,
  cashier_name VARCHAR(120) NOT NULL DEFAULT '',
  receipt_no VARCHAR(60) NOT NULL DEFAULT '',
  remarks VARCHAR(255) NOT NULL DEFAULT '',
  paid_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_erp_payment_bill
    FOREIGN KEY (bill_id) REFERENCES erp_bills(bill_id)
    ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
