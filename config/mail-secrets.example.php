<?php
/**
 * Email settings (example)
 * ========================
 * 1. Copy this file to config/mail-secrets.php (same folder).
 * 2. Fill in your own values below.
 * 3. Never commit config/mail-secrets.php: it is listed in .gitignore because it holds a password.
 *
 * Environment variables with the same names win over this file (use those when your host has them).
 * InfinityFree has no environment variables, so there you upload config/mail-secrets.php
 * with the File Manager (or FTP) instead.
 *
 * Gmail:
 *  - Turn on 2-Step Verification for the Google account (Google Account -> Security).
 *  - Create an App Password (Google Account -> Security -> App passwords), name it "ProStock".
 *    Google shows 16 letters such as "abcd efgh ijkl mnop"; paste them as SMTP_PASSWORD.
 *  - Use your normal Gmail password NOWHERE here: it will not work and must not be stored.
 *  - Gmail has a daily sending limit for normal accounts. That is fine for a small shop.
 *
 * Check the settings on the admin page "Emails" (admin-emails.php): it shows the driver,
 * whether a password is set (never the password itself) and has a "Send test email" button.
 */
return [
    // smtp = really send emails; log = only save them in the email_log table (nothing leaves the server)
    'MAIL_DRIVER'     => 'smtp',

    'SMTP_HOST'       => 'smtp.gmail.com',
    'SMTP_PORT'       => 587,       // 587 with tls, or 465 with ssl
    'SMTP_ENCRYPTION' => 'tls',     // tls = STARTTLS (port 587), ssl = TLS from the start (port 465)

    'SMTP_USERNAME'   => 'your.shop.address@gmail.com',
    'SMTP_PASSWORD'   => 'PUT-YOUR-16-LETTER-APP-PASSWORD-HERE',

    'MAIL_FROM'       => 'your.shop.address@gmail.com', // with Gmail this must be the same address as SMTP_USERNAME
    'MAIL_FROM_NAME'  => 'ProStock',

    // Address of the shop, used for the links and product photos in emails (no slash at the end).
    // Leave empty to use the address the page was opened with.
    'APP_URL'         => 'https://your-site.example.com',
];
