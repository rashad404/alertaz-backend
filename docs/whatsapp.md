# WhatsApp setup and operations

Alert.az uses the official Meta WhatsApp Cloud API for campaigns and personal alerts. There is no WhatsApp Web automation, Twilio dependency or production mock fallback. Without all five credential values below, WhatsApp sending is disabled, including SMS/email fallback from a WhatsApp campaign. Draft templates and campaigns can still be prepared.

## Values to provide

Supply these through the server's secret configuration, not a repository or a public message:

- `WHATSAPP_PHONE_NUMBER_ID`: the registered business phone number ID, not the displayed phone number.
- `WHATSAPP_BUSINESS_ACCOUNT_ID`: the WhatsApp Business Account (WABA) ID.
- `WHATSAPP_ACCESS_TOKEN`: a system-user access token assigned to that WABA and number, with `whatsapp_business_messaging` and `whatsapp_business_management` permissions.
- `WHATSAPP_APP_SECRET`: the Meta app secret used to verify signed webhook bodies.
- `WHATSAPP_VERIFY_TOKEN`: a long random token chosen by the owner/operator. Enter the same value in Meta's webhook configuration. Meta does not generate this value.
- `WHATSAPP_GRAPH_VERSION`: the version enabled for the app. Default: `v27.0`; confirm when configuring the Meta app.

The owner must first complete business verification, register/connect the Sayt.az number, configure its display name, payment account and required messaging permissions. Use the app's live configuration and subscribe the WABA to the app's webhook events.

## Webhook

Register **https://api.alert.az/api/webhooks/whatsapp** in Meta and subscribe to the `messages` field.

GET verifies `hub.mode`, `hub.verify_token` and returns `hub.challenge`. POST requires `X-Hub-Signature-256`, validated against the exact raw body using the app secret. Events for a different WABA or phone number ID are ignored. Never disable signature checking during setup.

Sent/delivered/read/failed updates are recorded in `messages`. Read maps to `opened_at` and the existing `opened` status. Out-of-order notifications cannot downgrade delivered/read messages. Incoming payloads are retained in `whatsapp_inbound_messages`, deduplicated by provider message ID. The customer message timestamp, bounded by receipt time, opens a 24-hour reply window. Delivery receipts do not open that window.

`App\Events\WhatsAppMessageReceived` is the integration hook for future satis.az inbox forwarding. This feature does not forward messages to satis.az yet.

## Templates

In Projects > Templates, use the WhatsApp section to save a draft, submit it to Meta and refresh approval status. Templates belong to their project. Names are unique per language within the configured WABA, lowercase letters, digits and underscores. Default language is `az`; utility and marketing categories are supported.

Write body placeholders consecutively: `{{1}}`, `{{2}}`, etc. Provide a corresponding campaign field name and a representative example for every placeholder. For a service reminder, fields can be `customer_name`, `service_name`, `expiry_date`. Examples are for Meta review; actual recipient data is rendered at sending time. Missing values fail visibly instead of sending unresolved placeholders.

An optional URL button has a label and destination, which may contain named campaign fields. Meta approves the stable URL prefix `https://alert.az/r/{{1}}`; the final code is generated per message. The redirect destination is saved privately and never accepted from a public URL parameter. Use the URL button or a body variable for tracked links: literal URLs embedded in approved template text cannot be altered at send time.

Only approved templates are sent. The status refresh reads all pages of Meta's template list, updating only templates already owned by that project. It does not import another project's templates. A template rejected or paused by Meta at send time can trigger configured fallback. To revise an approved template, create and submit a new named version.

Personal alerts use the same `WhatsAppService`. An approved template ID and variables can be passed by the alert integration; without a template, free-form sending is permitted only during an actual open customer window. There is no automatic free-form business-initiated message.

## Campaign delivery

Choose WhatsApp, a template and the fallback order. SMS/email content is required for selected fallback channels. Every campaign event has a persisted delivery claim; only the first successful channel is used. The legacy `both` setting now means SMS followed by email if the first channel is explicitly known not to have sent. It no longer sends both for one event.

A Meta rejection with code `131026` (undeliverable), `132001` (template unavailable), `132015` (paused) or `132016` (disabled), or a locally unapproved template, can continue to the next channel. Authentication errors do not trigger fallback. An accepted WhatsApp message waits for its signed delivery result. Unknown network/provider outcomes stay pending for operator reconciliation; they are never automatically resent on a second channel.

`campaign_deliveries` stores the event key, target, rendered-data snapshot, channel order and next attempt. Customer-level locking plus a unique event key prevents simultaneous workers from sending the same event twice. Existing cooldowns apply before a new claim. Each service reminder is its own event for that customer's service; different services are not merged. All attempts and deferred fallbacks respect the campaign's `run_start_hour`/`run_end_hour` in the application's timezone. Paused/cancelled/ended campaigns do not resume fallbacks.

The scheduler runs `campaigns:resume-fallbacks` every minute. Do not manually reset a `processing`, `accepted` or `unknown` delivery: reconcile its provider ID and delivery status first. A worker crash after a network call intentionally does not trigger automatic resend.

## Tracking and estimated costs

Campaign SMS, email and WhatsApp links redirect through `https://alert.az/r/{code}`. The frontend proxies the lookup to the API, which records the first GET in `clicked_at` and redirects with no-store caching. HEAD requests do not count. Automated link scanners that issue GET requests can still count as clicks; these are link requests, not verified human conversions.

Email HTML rewrites link destinations while preserving image sources and other resources. Plain-text URLs are rewritten. SMS is transliterated to ASCII and checked after URL replacement. A message must fit 160 GSM-7 septets; extended characters count twice. Too-long SMS is not sent or truncated and can continue to the configured email fallback.

Estimated prices are configurable:

- `WHATSAPP_UTILITY_USD=0.0212`
- `WHATSAPP_MARKETING_USD=0.086`
- `WHATSAPP_USD_AZN=1.70`
- `MESSAGE_TRACKING_URL=https://alert.az/r`

The estimate is stored in AZN in `messages.cost` (four decimals). Read/delivery callbacks do not add the cost again. Explicit failed WhatsApp delivery resets its estimate to zero. In-window free-form replies are recorded at zero. These are configured estimates, not an imported Meta invoice; verify current Meta pricing when connecting the account.

Campaign detail shows sent, delivered, read/opened, clicked, failed and estimated cost per channel, excluding test messages. Email/SMS read and delivery figures depend on their existing provider tracking capabilities; no delivery/read confirmation is invented from a successful send.

## Verification and deployment

Backend: `php artisan test` uses an isolated in-memory SQLite schema, `Http::fake` and mocked SMS/email sends. No real messages are sent by this suite. Apply only migration `2026_12_06_000001_add_whatsapp_channel.php` to the existing production database; no seeds or historical schema rebuilds.

Frontend: from the project root run `./restart.sh --build`. This new build-only mode does not stop any preview or another project's workers. The ordinary restart mode is unchanged. The production frontend uses `build-production.sh` after GitHub push/pull.

After adding credentials, refresh Laravel config cache and restart the Alert.az queue workers. Verify the GET handshake, template status sync and a single explicitly approved recipient test before activating any WhatsApp campaign. Supplying credentials alone does not activate a draft.

Production email campaigns 3, 4 and 5 are preserved. Campaigns 4/5 must stay on `service_type_id=1`; 3 stays on type 2. SMS drafts 6/7/8 are not activated or rewritten. `campaigns:audit-service-targets` is a read-only audit, scheduled daily at 11:20 application time, after the current 4/5 runs. Its result is saved to `storage/logs/service-campaign-audit.json`, including whether each run actually occurred that day and whether any message referenced the wrong service type. A pre-run audit reports `runs_pending=true`, not a completed run.

Official references: [Meta Cloud API](https://developers.facebook.com/documentation/business-messaging/whatsapp/overview), [template API](https://developers.facebook.com/docs/graph-api/reference/whats-app-business-account/message_templates/), [webhook verification](https://developers.facebook.com/docs/graph-api/webhooks/getting-started).
