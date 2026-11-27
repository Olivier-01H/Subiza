# SUBIZA

SUBIZA is a PHP and MySQL lost-and-found reporting and recovery system for a school or local community. It includes public report browsing, member accounts, possible-match suggestions, private ownership claims, administrator review, and recorded handovers.

## Requirements

- PHP 8.1 or later with PDO MySQL, Fileinfo, and mbstring extensions
- MySQL 8.0+ or MariaDB 10.5+
- Apache (XAMPP is suitable)

## Run with XAMPP

1. Copy the project folder into `C:\xampp\htdocs\Subiza`.
2. Start Apache and MySQL from the XAMPP Control Panel.
3. Open phpMyAdmin, select **Import**, and import `database/schema.sql`.
4. If your MySQL credentials are not the XAMPP defaults (`root` with an empty password), set the environment variables `SUBIZA_DB_USER` and `SUBIZA_DB_PASSWORD`. For a custom database host/name, set `SUBIZA_DSN` too.
5. Open `http://localhost/Subiza/` and choose **First time? Set up the administrator account**. Create a strong administrator password. Setup becomes unavailable after the first administrator is created.
6. Register a member account, then report a lost or found item.

The default connection is `127.0.0.1`, database `subiza_db`, user `root`, and an empty password, matching a common local XAMPP installation. For another setup, configure `SUBIZA_DSN`, `SUBIZA_DB_USER`, and `SUBIZA_DB_PASSWORD` in the Apache/PHP environment before starting the server.

## Run with PHP's development server

After importing the database, open a terminal in the project directory and run:

```powershell
php -S 127.0.0.1:8000
```

Then visit `http://127.0.0.1:8000`.

## Main workflows

- Visitors can browse active reports without seeing reporter contact details.
- Members can register, sign in, report lost/found items, browse possible matches, submit ownership claims, and follow their activity.
- Report creators can edit or permanently delete their reports. Administrators can edit or delete any report.
- Matching is rule-based and compares the item name, description, category, location, and date. Suggestions do not prove ownership or automatically return an item.
- Claim proof is visible only to an administrator. The administrator approves or rejects the claim and records a handover after the item is safely returned.
- The signed-in header shows personal notifications for possible matches, claim decisions, and handovers. Notifications can be opened or marked read and are scoped to their recipient.
- Administrators can review reports and possible matches and add categories or locations.
- Administrators can suspend or restore member accounts and export a privacy-conscious report CSV.

## Security notes

- Passwords use PHP's `password_hash` / `password_verify`.
- State-changing forms use session-backed CSRF tokens.
- Database access uses prepared PDO statements.
- Uploaded images are size- and MIME-checked, stored under random names, and served through the application rather than a user-supplied path.
- Public report pages do not expose emails, phone numbers, or private claim proof.
- Use HTTPS and a dedicated least-privilege database user for deployment. Set `SUBIZA_DB_PASSWORD` rather than editing credentials into source code.

The SQL schema inserts a small starter set of categories and locations. Use **Admin → Categories & locations** to extend them for your institution.

### Existing database upgrade

If you already imported an earlier SUBIZA schema, apply `database/migrations/001_add_user_status.sql` once if it has not already been applied, then apply `database/migrations/002_add_notifications.sql` to enable the notification center.
