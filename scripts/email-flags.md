# SES delivery flags

Alert reads the SES account suppression list in its configured region. The other apps import address hashes, reasons and timestamps only. User records, email ownership, verification and unsubscribe preferences stay unchanged. Check a user in Laravel with $user->email_delivery_flag. A null value means no active entry. This is not proof that the address exists.

- invalid_mailbox means a permanent 5.1.1 error. Block every email.
- bounce means SES suppressed delivery without a confirmed missing mailbox. Block every email.
- complaint blocks marketing. SES may also block transactional delivery according to its configuration.
- suspect_format, suspect_sample, suspect_typo, suspect_disposable and suspect_domain are marketing holds. dns_pending is a temporary marketing hold for inconclusive DNS. These flags never invalidate a login or change consent.

## Marketing screening

Deploy all four readers before enabling the new Alert exporter. The previous readers do not understand marketing holds. Keep the private scan outside the web root. Install scripts/screen-sayt-email.sh as root-owned /usr/local/sbin/screen-sayt-email with mode 0700. Sayt needs scripts/screen-emails.py and system Python with dnspython. Run the screening job before the next campaign and nightly with 17 2 * * * root /usr/local/sbin/screen-sayt-email. Use the same PATH as the sync job.

The job screens distinct nonempty Sayt customer addresses. It does not contact mailboxes. Only hashes, reasons, scan time and counts reach Alert. On the next five-minute sync, SES entries take precedence over screening. A fresh successful scan releases cleared holds. If the file is missing, existing holds stay in place. Before rollback to old readers, stop both jobs and regenerate an SES-only snapshot using the previous Alert exporter.

## Release

1. Apply database/migrations/2026_12_29_235900_create_email_delivery_flags.php in Alert, Satis, Wallet (Kimlik) and Sayt before activating the code. Deploy all four apps and reload their workers. Only Alert needs SES permissions for ListSuppressedDestinations, GetSuppressedDestination and GetMessageInsights.
2. Install scripts/sync-email-flags.sh from the reviewed revision as a root-owned /usr/local/sbin/alert-email-flags with mode 0700. Verify the four application paths and PHP versions first. Run it once and check exit status. Never log the private --export output.
3. Compare counts by reason in email_delivery_flags on all four databases. Verify the legacy hard bounces in Alert messages. A legacy record is only changed for a unique sender, subject, recipient and send time match. The script never sends an email.
4. Schedule */5 * * * * root /usr/local/sbin/alert-email-flags in /etc/cron.d/alert-email-flags. Monitor nonzero exits. Run it before a campaign if a more recent refresh is needed. The next successful run repairs missed imports.

Only a complete snapshot replaces an app's flags. Removing an address from SES clears the local flag on the next successful refresh. To roll back, stop the cron entry, restore the previous application releases and retain the tables until no current worker reads them.
