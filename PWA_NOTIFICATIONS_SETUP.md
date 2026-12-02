# Installable CBT app and notifications

This project remains connected to its existing PHP/MySQL website. It now includes an installable Progressive Web App (PWA): students and staff can add it to supported desktop and mobile browsers, and it continues to use the online portal for exams and results.

## Deploy the code

Use PHP 8.0 or newer with Composer and the `curl`, `json`, `mbstring`, and `openssl` extensions for background push.

1. Upload the project files, including `manifest.webmanifest`, `service-worker.js`, `offline.html`, `assets/pwa/`, and the Composer files.
2. On the server, install the PHP dependency with `composer install --no-dev --optimize-autoloader`.
3. Keep the online site on HTTPS. Browsers require a secure origin to install the PWA and use background push (localhost is allowed for development).
4. In phpMyAdmin, select the CBT database and run `database/pwa_notifications.sql` once. The migration adds the result release timestamp and notification tables; it does not create alerts for old results.

## Enable background browser alerts

Run the following on the web server from the project directory:

```sh
PUSH_VAPID_SUBJECT=mailto:your-real-admin-email@example.com php tools/setup_pwa_push.php
```

On cPanel, if setting an environment variable for one command is inconvenient, set `PUSH_VAPID_SUBJECT` in the hosting environment first, or update the generated `config/push.local.php` subject to a real `mailto:` contact or HTTPS contact URL. Keep the private key in that ignored local file or in server environment variables. Do not commit or share it. The public key is sent to browsers and is safe to publish.

In cPanel **Cron Jobs**, add a job to run every minute, using the full paths for the server:

```sh
* * * * * /usr/bin/php /home/ACCOUNT/public_html/cbt_exam/cron/pwa_notifications.php
```

The exact PHP and project paths depend on the hosting account. The cron command runs through PHP CLI and is not exposed as a public web URL. It checks for newly published exams, approved retakes, resit decisions, examination scores, released term results, and administrator announcements, then sends web push to registered browsers.

## Students and staff

- On a supported browser, use **Install app** when it appears. Safari and some other browsers may instead require the browser menu’s **Add to Dock**, **Add to Home Screen**, or **Install** command.
- Students can choose **Enable alerts** in the **Alerts** menu and grant browser permission. Each browser/device must be enabled separately.
- The **Sound** control plays a short sound for new alerts while the student portal is open. Browser policy requires a user gesture first; sound cannot be forced when a tab is closed.
- Admins can send notices to all students, a class, or an individual student from **Send notice** in the navigation.
- Without push configuration or permission, in-site notifications continue to appear while a student is signed in and the site is open.

## Browser and OS coverage

The PWA uses standard web technologies and does not require separate Windows/macOS binaries. Install prompts and background push depend on the browser and OS version: current Chrome, Edge, and Firefox desktop releases, and supported Android browsers generally provide them; Apple platforms use Safari’s installed web app flow on supported OS releases. Older browsers, private browsing modes, and some managed devices may not offer install or push. The regular website remains available in those browsers. Background push also requires HTTPS, permission, and the server cron job.

The service worker caches only a small static shell and offline page. It never caches exam questions, student answers, account pages, or results. Exam-taking still needs an internet connection.
