# Gmail SMTP password retrieval (no Composer)

1. Revoke the previously shared Google App Password and generate a fresh one.
2. In XAMPP php.ini enable extension=curl and extension=openssl; restart Apache.
3. In config/config.local.php add the mail entry from config/mail.example.php to the existing returned array. Keep existing reCAPTCHA entries. Replace the placeholder with the new app password. Alternatively set MYJUSTDIAL_SMTP_PASSWORD in the Apache environment.
4. Never commit config/config.local.php. It is already ignored by Git. Check that it is not tracked before pushing.
5. Open the existing Forgot Password page and submit an active member email. Wait at least 60 seconds between requests. Check inbox and spam, then open the reset link on the XAMPP computer and test the new password.
6. If delivery fails, check Apache error.log. cURL error 60 indicates certificate verification trouble: configure curl.cainfo with a trusted CA bundle in php.ini; do not disable TLS verification. Error 67 can indicate rejected credentials; errors 7/28 can indicate network or firewall trouble. Gmail SMTP uses port 587 with mandatory STARTTLS.
7. For a deployed site, configure MYJUSTDIAL_RESET_ORIGIN with the trusted HTTPS site origin. Localhost links work only on the host computer.

No database import or Composer installation is required. The existing generic response is retained to avoid revealing whether an account exists. Delivery failures are logged without passwords or reset tokens.
