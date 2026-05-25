# DragAndDrop

This repository contains a simple PHP drag-and-drop demo application.

Files in this repo:

- `add_appliance.php`
- `add_device.php`
- `add_room.php`
- `db.php`
- `erp.php`
- `index.php`
- `plc_system.sql`
- `save_dragdrop.php`
- `switchappx.php`

Setup

1. Ensure PHP and a webserver (e.g., XAMPP) are installed.
2. Place the project in your webroot (e.g., htdocs).
3. Create the database and import `plc_system.sql` if needed.

If you want, I can create a GitHub remote and push this repo.
# Building Power Systems Management

This workspace contains two connected parts:

- `index.php` - the existing drag-and-drop PLC, room, and appliance dashboard
- `erp.php` - the new ERP layer for customer registration, room assignment, billing, cashier payments, and overdue reports

## Setup

1. Import `plc_system.sql` into MySQL.
2. Make sure the database settings in `db.php` match your local XAMPP setup.
3. Open `index.php` for the drag-and-drop controller screen.
4. Open `erp.php` for ERP operations.

## ERP flow

- Register a customer as `PENDING`
- Approve or reject the customer
- Assign one or more rooms to an approved customer
- Generate bills for active room assignments
- Post cashier payments to update account status
- Review yellow `1 month due` and red `disconnection` reports

## Billing assumption

Bills are estimated from the total ON appliance load in a room, multiplied by the configured usage hours and rate per kWh. You can adjust the rate and usage hours in the billing form.

## Notes

- The ERP tables are created in `plc_system.sql` and also ensured at runtime by `erp.php`.
- The existing controller UI remains available and now has an `ERP` link in the top bar.
