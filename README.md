# DevConnect

A PHP peer-learning community that helps students discover TF-student skills, connect through private messaging, and get support.

## Features

- Student registration and login; new TF-student accounts require administrator approval
- TF-student talent posts that students can browse
- Community members can react to talent posts with Like, Love, Haha, Wow, Sad, Angry, or Care; see who reacted; and comment/reply in nested threads with visible totals
- Approved TF-students must accept the community posting rules and have a one-time ₱20 GCash payment proof verified by an administrator before publishing talent posts
- Administrators can configure the GCash number/QR, review private payment-proof uploads, and approve or reject them
- TF-students can open administrator payment and moderation conversations in the Help Center from Talent posts; admins review and verify payment screenshots in Messages
- Private student-to-TF-student messaging
- Student and TF-student friend requests, profile bios, and mutual friend/follower totals
- Separate unread badges for student Messages and administrator support in the Help Center
- Administrator analytics for student accounts, TF-students, talent posts, monthly users, requests, and messages
- Administrator-managed support messaging and request tracking
- Admin-only private file manager for shared uploads, folders, downloads, and deletion
- SQLite storage for local development, with a MySQL schema reference
- Private attachment storage with authenticated downloads
- Payment recipient details and QR are configured by an administrator and are not included in the public source

## Quick start

1. Open a terminal in the project directory.
2. Create an administrator from PowerShell before starting the web server. Use a unique password of at least 16 characters:
   ```powershell
   $env:ADMIN_EMAIL = Read-Host "Administrator email"
   $securePassword = Read-Host "Administrator password" -AsSecureString
   $env:ADMIN_PASSWORD = [Net.NetworkCredential]::new("", $securePassword).Password
   php .\setup-admin.php
   Remove-Item Env:ADMIN_EMAIL
   Remove-Item Env:ADMIN_PASSWORD
   ```
   This also migrates existing local data before it can be served by PHP's built-in server.
3. Start PHP's local server:
   ```powershell
   php -S localhost:8000 -t .
   ```
4. Visit `http://localhost:8000/index.php?page=register` and choose Student or TF-student and a college/department. Registration accepts an optional JPG, PNG, or WebP profile photo (up to 5 MB); signed-in users can add or change it from Profile, and it appears in the sidebar and Messages. Approved TF-student photos appear on talent posts and their signed-in profile pages. Students can click a TF-student's name or photo to browse that account's post history. Student and TF-student accounts can use **Friends** to find students, send or confirm requests, and view profiles; accepted friendships count mutually as followers and following. Deleting a pending request rejects/cancels it, while deleting an accepted friend only hides that person from the current user's list. Users can add a bio from Profile. Private conversations with administrators are available from the separate **Help Center** page; **Messages** is reserved for student/TF-student conversations. The Help Center is also linked from Profile. TF-students can read and accept the posting rules while their account is awaiting approval. After account approval, they pay ₱20 once through the configured GCash number/QR and submit proof using the payment form or the Help Center. An administrator verifies the proof before posting is enabled.

The application stores its SQLite database, sessions, chat attachments, and admin file-manager data in a private directory outside the public project folder. Admin file-manager uploads are separate from chat attachments, limited to 10 MB, and downloadable only by administrators. Set `APP_PRIVATE_ROOT` to a protected absolute path to override the default. If the private directory must be inside the web root, protect it with a server-level deny rule; the application checks for the included `.private/.htaccess` when using that fallback.

Authorized profile-photo responses are cached privately in the browser for up to five minutes; payment proofs and other private media remain `no-store`.

For a new MySQL/MariaDB installation, create a blank database and import `database/schema.sql`. Existing installations may need the upgrade scripts for the features they use: `database/upgrade_student_community.sql`, `database/upgrade_talent_post_interactions.sql`, `database/upgrade_tf_student_approval.sql`, `database/upgrade_tf_student_posting.sql`, `database/upgrade_tf_student_profiles.sql`, `database/upgrade_tf_student_moderation.sql`, `database/upgrade_student_departments.sql`, `database/upgrade_student_friends.sql`, and `database/upgrade_student_profile_cover.sql`. SQLite applies schema changes automatically during initialization. The SQL files deliberately do not create or switch databases. Configure these environment variables in your hosting control panel:

Student profile pages use a responsive cover/profile-photo header with About, Friends, Photos, and Community post sections. Students can upload or remove a private cover photo from Profile settings. MySQL/MariaDB installations must also run `database/upgrade_student_profile_cover.sql`; SQLite adds the columns automatically. The profile only displays personal data already stored by the app.

Messages and Help Center check for new activity while the app tab is visible. The open conversation refreshes every 15 seconds, and unread badges on other pages refresh every 30 seconds; polling pauses while the tab is hidden. Student/TF-student peer chats remain in Messages; administrator support conversations are listed on the separate Help Center page. Each page shows its own unread badge and incoming-message link without requiring a manual refresh. This in-app polling does not deliver push notifications when the browser is closed or the app is not open.

The student **Community** feed supports public or only-me posts, anonymous posting with a custom name/avatar, private image and MP4/WebM video attachments, threaded comments/replies, multiple reactions (tap or long-press on mobile), search, pagination, sharing, and mute/block controls. Anonymous names are saved as snapshots so changing a name affects future activity only. Muted or blocked users can be managed in Anonymous settings. Moderators manage reports from **Community reports**; viewing an anonymous account identity requires a reasoned authorization that is recorded in the audit log. Suspending a reported account blocks sign-in until an administrator restores it.

For MySQL/MariaDB, run `database/upgrade_student_community_feed.sql` after importing `database/schema.sql` for a new installation, or against an existing installation before deploying the Community feature. SQLite applies these tables automatically. Community images and avatars are restricted to JPG, PNG, or WebP up to 5 MB; videos are MP4 or WebM up to 25 MB. Attachments are stored in private application storage and served only after authorization.

```text
DB_HOST=your-database-host
DB_NAME=your-database-name
DB_USER=your-database-user
DB_PASS=your-database-password
DEVCONNECT_BASE_URL=https://your-domain.example
```

The app does not force MySQL when no database configuration is present; if neither a private `database.php` file nor matching `DB_*`/`DEVCONNECT_DB_*` variables are set, it falls back to SQLite storage in the private folder. If your hosting panel does not support environment variables, create `database.php` inside the private application data directory and put the database settings there:

```php
<?php
return [
    'host' => 'your-database-host',
    'name' => 'your-database-name',
    'user' => 'your-database-user',
    'pass' => 'your-database-password',
];
```

Keep this file outside the public repository and restrict access to it. The app checks this private file first; environment settings are fallback options. Never place real database credentials in source code or commit them. You may use a `dsn` entry instead of `host` and `name`, for example: `mysql:host=your-database-host;dbname=your-database-name;charset=utf8mb4`. MySQL mode uses the imported schema; automatic schema creation is only enabled for SQLite. App links and assets adjust to the domain root or local project folder.

## Vercel deployment

The repository includes a root `Dockerfile` for Vercel's Container Runtime (currently in Beta). In this deployment mode, the MySQL database stores application data, private files, sessions, and rate limits; do not use SQLite or container-local files for production data.

1. In TiDB Cloud, create a MySQL-compatible database and run `database/schema.sql`, followed by `database/upgrade_student_community_feed.sql`. These scripts create the application and persistent-storage tables without importing local accounts or uploads.
2. Import the GitHub repository into Vercel and set the project framework to **Container** if it is not detected automatically.
3. Add these environment variables to Vercel (Production and Preview only if needed):
   ```text
   APP_PRIVATE_STORAGE=mysql
   DEVCONNECT_DB_HOST=your-tidb-host
   DEVCONNECT_DB_PORT=4000
   DEVCONNECT_DB_NAME=test
   DEVCONNECT_DB_USER=your-tidb-user
   DEVCONNECT_DB_PASS=your-tidb-password
   DEVCONNECT_DB_SSL_CA=/etc/ssl/certs/ca-certificates.crt
   ```
   Use the host, database, and account shown in TiDB's **Connect** panel; keep the password only in Vercel's encrypted environment-variable settings. The container enables PDO MySQL and validates the TLS certificate.
4. Create the first administrator using the CLI-only `setup-admin.php` script with `ADMIN_EMAIL`, `ADMIN_PASSWORD`, and the TiDB variables set in that process. Use a unique password of at least 16 characters; do not set it in the Vercel runtime environment.

The private-file store uses TiDB rows, so uploaded images, videos, and admin files consume database storage. The TiDB instance is configured with a `$0` monthly spending limit; it may throttle when its included free quota is exhausted. Vercel Hobby includes monthly Container Runtime allowances and pauses deployments if those limits are exceeded rather than charging overages. Check both providers' current usage pages before inviting users.

The GCash recipient number and QR are deliberately not seeded in the public source. After setting up a new installation, an administrator must configure the payment details in the admin settings before TF-students can submit payment proofs.

Run `php .\check-db.php` from the project directory to verify that the configured database is reachable and all required tables exist. This diagnostic is CLI-only and does not print credentials. Run `setup-admin.php` from CLI only after the MySQL schema has been imported and the database credentials are available through the private `database.php` file or the process environment.

When upgrading an existing installation, the SQLite database is copied into the private directory and the public copy is moved to a private backup. Existing public uploads are moved into private legacy storage and remain available only through authenticated attachment downloads. Apache access to the legacy `storage` and `uploads` directories is also denied by their `.htaccess` files.

## Security

- All database values originating from users are passed through PDO prepared statements.
- New passwords are hashed with Argon2id when available and must be at least 12 characters.
- Authentication uses strict, HttpOnly, SameSite cookies, session ID rotation, and idle session expiry.
- State-changing forms require CSRF tokens; logout is POST-only.
- Attachments and payment/GCash images have MIME and size validation, use random storage names, and are stored outside the document root; payment proofs are admin-only.
- Attachment downloads require authentication and conversation ownership.
- Security response headers are set by the application; HSTS is enabled when served over HTTPS.
- The admin dashboard shows recent heuristic security alerts for suspicious SQLi/script/path-scan patterns, repeated failed logins, and rejected CSRF requests. Repeated matching alerts from one source are deduplicated for 10 minutes; raw submitted content and passwords are not stored in these alerts.
- TF-student talent posts are checked server-side for a limited set of sexual/explicit terms, illegal-sale solicitations, and bomb/explosive threats describing placement or use. Matching submissions are blocked and logged as a warning; at 3 warnings, further posting is blocked. TF-students can still message the admin to request a manual review. Admins can open Posting warnings in the sidebar and restore posting after review; restoring clears the active warning count, while audit logs retain warning and review history. Detected existing posts are hidden from student feeds, shown with a warning to their author, and listed in Admin > Content moderation warnings with an administrator delete action. This keyword filter is not comprehensive and may flag harmless uses, so administrators should review before restoring access or deleting content.

These alerts are indicators, not proof of compromise, and do not detect every attack. They do not automatically block IP addresses. Review the hosting provider's access/error logs and use a maintained WAF for broader protection; confirm `REMOTE_ADDR` reflects the real client IP when the site is behind a proxy.

For production, serve the application only over HTTPS, keep database credentials in encrypted environment variables, and retain the configured PHP upload limits: `upload_max_filesize=25M` and `post_max_size=30M`.
