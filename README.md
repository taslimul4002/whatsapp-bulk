# Namaa WhatsApp Bulk

Laravel application foundation using Inertia, React, TypeScript, Tailwind CSS and shadcn-compatible components. Authentication uses Laravel's session guard directly; no authentication starter kit or Fortify is used.

## Setup

Install PHP 8.5, Composer and Node.js 20.19+ or 22.12+, then run:

```sh
composer install
npm install
```

Copy `.env.example` to `.env` if needed, configure `APP_KEY` and the MySQL connection, and build the frontend with `npm run build` (or use `npm run dev` during development). Generate a key with `php artisan key:generate` only for a new application; changing an existing key invalidates encrypted data and sessions.

**Database migrations are not run by the setup scripts.** Before running `php artisan migrate`, verify the configured connection and database name and make sure you have permission to change that database. Back up existing data when appropriate.

The workspace-removal migration drops workspace memberships and ownership columns, and makes contact phones, group/tag names, and custom-field names globally unique. Existing data that conflicts with these new global uniqueness rules must be resolved first. If you intend to discard all existing data, `php artisan migrate:fresh --seed` rebuilds the database destructively; verify the configured database before running it.

After migrations, create the initial administrator from an interactive terminal:

```sh
php artisan app:create-admin
```

The command prompts for account details and a confirmed password. It does not create a default account or expose the password in command history. Public registration is disabled. Administrators create other accounts from the Users page.

## Access and permissions

Global administrators can manage users and assign page permissions. Ordinary users can access only pages granted by an administrator; profile and personal settings remain available to every signed-in user. Navigation visibility and route access use the same permissions, and administrative endpoints are enforced server-side.

CRM records are shared globally among users with the required page permission. Contacts, groups, tags, pipelines, broadcasts, and billing credits are no longer separated by workspace. New protected pages and actions must define and enforce their own permissions on the server and add them to the administrator's assignment UI.

## Contacts

After migrating and seeding translations, open Contacts. Contacts use international phone numbers beginning with `+` and contain a name, optional email and company, consent status, groups and tags. Search by name, phone, email or company, filter by tag, and select contacts on the current page for bulk deletion. Contact profiles include notes and custom text fields. Deleting a field removes its values for all contacts; deleting a contact removes its notes and custom values. These actions require the existing contacts permission. New contacts default to opted out; users are responsible for recording opt-in only when appropriate. Broadcasts include opted-in contacts only and check consent again before sending.

CSV and Excel `.xlsx` files use the columns `name,phone,email,opted_in` in that order, with `opted_in` set to `0` or `1`. Format Excel phone cells as text to preserve the `+` and digits. Imports accept up to 5,000 rows and 2 MB; invalid files are rejected without changes. A matching phone updates the name and email but preserves its existing consent, company, notes, custom values, groups and tags; new rows use the specified consent. Exports include only those four columns, not company, notes, custom fields, groups or tags. CSV export prefixes spreadsheet-formula-like values with an apostrophe to reduce formula injection risk.

Excel support requires PHP's ZIP extension (as well as the extensions listed by Composer). Enable it for both the web server and command-line PHP and restart the web server if needed. Avoid opening untrusted spreadsheets outside a protected environment.

The header's light/dark switch stores the preference in the browser on the current device. Currency settings are available in the Settings page's section navigation and start with SAR; administrators can add or remove three-letter ISO 4217 codes, and each user can choose an available currency in the header. Administrators are responsible for entering valid ISO codes. Removing a currency resets users who selected it to SAR. Run `php artisan db:seed --class=TranslationSeeder` after upgrading to add new interface translations without overwriting existing edits.

The currency selection is a display preference, not an exchange rate or a conversion. The formatting helper accepts an amount already denominated in the specified currency; it must never be used to relabel an unconverted amount. Future financial records should store the original amount in integer minor units (or exact decimal), its ISO currency code, and, when conversion is introduced, the exact rate, direction, source and effective time used for each transaction. Never recompute historical transactions using a current rate.

## Sales pipelines

After migrating and seeding translations, grant `pipelines.manage` to users who manage deals. Create multiple pipelines, add ordered stages with open, won or lost outcomes, and create, edit, move or delete deals on the board. Deals store their original value and currency; analytics group current deal counts and values by outcome and currency without conversion. Moving or deleting deals is required before deleting a stage; deleting a pipeline removes its stages and deals.

Users with `contacts.view` can link deals to contacts. Removing a contact leaves its deals intact. Users who also have `inbox.manage` can follow links to shared conversations matching the contact's phone number; a match does not establish ownership. Users without contacts permission cannot view or change a deal's contact, and users without inbox permission cannot see conversation links.

Administrators can see account-wide broadcast totals and recipient status counts on the dashboard and export recipient IDs and current statuses as CSV. Counts reflect the latest recipient status, not historical status events. Users with dashboard permission who are not administrators do not see these administrator reports.

## Broadcast activity and developer API

After migrating and seeding translations, administrators can use Activity and notifications to view broadcast creation and recipient status changes. Activity is recorded from the time this version is installed; historical transitions are not reconstructed. Each administrator receives an in-app notification for each confirmed recipient failure and can mark their own notifications as read. Completion is checked by the existing `broadcasts:dispatch` scheduler: it means every recipient is sent, delivered, read or failed, not that every message was delivered. Pending, sending and review recipients delay completion. Retrying a failed recipient allows another completion notification. Already completed broadcasts at upgrade are not notified retroactively.

Administrators can create and revoke their own tokens under Settings > Developer API tokens. The secret is displayed only once; store it securely. Tokens do not expire automatically, and are revoked when their owner is demoted through the Users page. A token grants administrator-wide read-only access to `GET /api/v1/broadcasts` and `GET /api/v1/broadcasts/{id}` with `Authorization: Bearer <token>`; both report lists are paginated, with recipient details on the second endpoint. Protect tokens and report responses as sensitive data, use HTTPS, and revoke lost or unused tokens. The API checks that the owner remains an administrator and that the token has the report-reading ability on every request.

## Billing and credits

After migrating and seeding translations, administrators can manage one-time USD credit packages and purchases under Settings > Billing and credits. Package terms are copied into each purchase; changing a package does not change existing purchases. Broadcasts reserve one credit per recipient in the credit ledger. Purchase, transaction and ledger history are paginated; retain database backups for the complete audit history.

Set `PAYPAL_MODE` to `sandbox` or `live`, and configure `PAYPAL_CLIENT_ID`, `PAYPAL_CLIENT_SECRET` and `PAYPAL_WEBHOOK_ID` in the server environment. Use the corresponding PayPal merchant app, set the correct public HTTPS `APP_URL` and proxy configuration, and subscribe its webhook at `/webhooks/paypal` to `PAYMENT.CAPTURE.COMPLETED`, `PAYMENT.CAPTURE.REFUNDED` and `PAYMENT.CAPTURE.REVERSED`. The webhook ID is the ID assigned by PayPal, not the URL or a secret. Do not put credentials in source control. Configure and test the complete checkout and webhook flow in the PayPal sandbox before switching to live.

PayPal approval or the browser return alone never grants credits. After approval, an administrator confirms payment on the billing page; the server captures and checks the order, or a verified capture webhook reconciles it. A failure or timeout may leave an operation's outcome uncertain: retry the same purchase action, and inspect PayPal before taking further action. Refunds are full refunds of unused purchases, including expired purchases. A pending refund holds the credits until its outcome is reconciled. Externally initiated refunds and reversals revoke remaining credits and flag the purchase for review. Monitor failed webhook deliveries and application logs; unresolved or unrecognized matching payment events require investigation and retry.

Run Laravel's scheduler every minute (`php artisan schedule:run`) to record expiration entries. Expired credits are excluded from available balances even if the scheduler is delayed. Back up the database and restrict billing and webhook access logs appropriately. The generated invoice is an internal payment record, not a tax invoice.

## WhatsApp Cloud API

After migrating and seeding translations, an administrator can configure one shared account under Settings > WhatsApp. Enter the WhatsApp business account ID, phone number ID, supported Graph API version, access token, Meta app secret, and a verify token chosen by the administrator. The three secrets are encrypted using `APP_KEY` and are never displayed again; leave their fields blank to retain them. Preserve the application key and secure database and queue backups. The connection test checks the saved phone number ID and access token against Meta, not webhook subscription or delivery.

Configure the displayed publicly reachable HTTPS callback URL and the same verify token in the Meta app, then subscribe to the WhatsApp `messages` webhook field for the business account. Ensure the application URL and reverse proxy HTTPS configuration are correct. Meta's POST signature is verified using the app secret before a job is queued. Events for other business accounts or phone numbers are ignored. Incoming messages and individual status updates are stored idempotently as event records. Event payloads can contain personal data, so restrict database access and establish an appropriate retention policy.

## Shared inbox

After migrating and seeding translations, grant `inbox.manage` only to users authorized to see all messages, including unknown senders. Conversations are shared across the team. Run `php artisan inbox:backfill` to import previously recorded incoming events; the command is safe to repeat. A running webhook queue worker is required for new messages and delivery updates. The inbox polls every 10 seconds, allows assignment to inbox users and internal notes, and reopens closed conversations on incoming messages at or after the latest recorded customer timestamp. Incoming images, stickers, audio, video and documents are retrieved through an authenticated server endpoint from Meta when available; other types remain identified as unsupported. Media retrieval is limited to 100 MiB and the currently configured WhatsApp account, and older media may have expired at Meta. Documents and unrecognized media formats are downloaded rather than displayed inline.

Search conversations by name or phone, and filter by status, assignee or unread state. Unread state is shared: marking a conversation read affects the entire team, and only messages received since the upgrade are initially flagged. The contact panel shows up to 20 exact phone matches to users with contacts permission. Matching a phone does not establish ownership or link a conversation to a contact; use the contact profile for notes and other CRM data.

Users with `inbox.manage` receive in-app notifications when a conversation is assigned to them and when a new message arrives in an assigned conversation. The Notifications page polls every 15 seconds and offers individual and bulk mark-as-read actions; losing inbox permission also removes access to these notifications. Users with both `dashboard.view` and `inbox.manage` can see shared inbox counts on the dashboard. New-conversation and incoming-message counts use a rolling 7, 30 or 90-day period; open and unassigned counts are current snapshots.

Free-form replies are allowed only within 24 hours of the latest customer message and do not use broadcast credits. Outside that window, an approved template is required, but template sending is not available in the inbox. Replies share the broadcast sending limit. A send marked sending or needing review may have reached Meta; verify its outcome before sending again. Records from a previous WhatsApp account remain visible but cannot be replied to using a different configured account.

## Conversational flows

After migrating and seeding translations, grant `flows.manage` only to users authorized to configure replies for the shared WhatsApp number and inbox. Flows can start on an inbound message or an exact keyword; an exact keyword match takes precedence over the general inbound trigger. Build text-message steps, customer-choice branches (customers reply with an option number or its exact text), and human handoffs to the open inbox, optionally assigning an inbox user. The page shows execution counts by running, waiting, handed-off, completed, failed, review, and suppressed status.

Automated messages are plain-text service replies, sent only within 24 hours of the triggering inbound message and subject to the shared inbox send limit. Current opt-outs, including STOP messages, suppress replies and stop waiting flows. Template replies are not available in flows. This module supports inbound and keyword triggers only; scheduled/new-contact triggers and tag or external-webhook actions are not included.

## Templates

After migrating and seeding translations, administrators can manage shared templates for the configured business account on the Templates page. Create and preview local drafts, then submit them to Meta for review. The editor supports marketing and utility templates with a text or image/video/document header, body, optional footer, and quick-reply, static URL, or phone buttons. Media headers require an example upload handle obtained from Meta's resumable upload API; the application does not upload media. Numbered body variables require examples in order, and a text header supports a single `{{1}}` example. Meta applies additional template rules and may reject a submission.

Sync imports all pages of templates from the configured account and refreshes their contents and statuses. Templates submitted or imported from Meta cannot be edited or deleted here; use Meta to manage those templates. A submission timeout or ambiguous error may mean Meta created the template despite the error. Sync and check Meta before restoring the draft using the recovery action, or a duplicate may result. A stuck submission can be restored after five minutes only after that check. Switching the configured business account hides records for the previous account rather than moving them.

Subscribe the business account to the `message_template_status_update` webhook field as well as `messages`, and run the queue worker for status changes to be processed. Status events are applied by account and template ID, with older timestamps ignored; sync to reconcile missed or ambiguous events. The status shown is Meta's reported status or event and is not a guarantee of send eligibility. Templates are not used to send messages by this module.

Use a persistent queue connection and run a supervised queue worker, for example `php artisan queue:work --tries=4`, in production. The webhook responds after dispatch, not after processing. Failed jobs should be monitored and retried using Laravel's queue tooling. Queue job payloads are encrypted; changing `APP_KEY` without retaining the previous key also prevents queued jobs and stored credentials from being decrypted.

## Broadcasts

After migrating and seeding translations, grant `broadcasts.manage` only to users authorized to spend credits. Administrators can create marketing templates on the Templates page and submit them for Meta approval; broadcasts use approved templates. Select up to 10,000 opted-in contacts, matching groups, tags or a custom-field value, or upload a CSV audience. CSV files accept `phone`, optional `name`, `email`, `company`, and `opted_in` (`1` or `0`); the `tags` column is not supported for broadcast imports. New contacts are created only with explicit opt-in, existing contacts are not changed, and active opt-outs are excluded. Map numbered or named text variables and dynamic URL buttons to a contact field, custom field or fixed value. Every selected contact must have each mapped value.

Save a draft to resume it later without reserving credits; drafts are visible only to their creator and are retained after submission. An optional scheduled time uses the browser's local time. Recipients and their values are snapshotted at submission; consent and the phone number are checked again immediately before sending. Image and video headers and image/video carousel cards support uploads; PDF headers are also supported. Headers may instead use a public HTTPS URL, while carousel cards require uploads. Uploaded files are retained privately on the `local` disk and uploaded to Meta as needed. The web application and all queue workers must share that persistent disk, which must be backed up and protected as customer data.

The broadcast list refreshes every 10 seconds and shows current recipient statuses, processing state, and delivery and read rates. Both rates use all snapshotted recipients as their denominator; delivery includes recipients whose latest status is read. Uncertain sends are not counted as delivered, and processing complete does not mean every message was delivered. Scheduled timestamps in the list are shown in UTC.

Creating a broadcast atomically reserves one credit per recipient from paid, unexpired purchases or previously returned credits. Reservations remain valid if a purchase expires while the broadcast waits; a confirmed failure after expiry returns a reusable credit linked to that purchase. Used or reserved purchases cannot be refunded through the billing page. Externally initiated PayPal refunds and reversals flag the purchase for review and invalidate its available and reserved credits. If contradictory delivery events arrive after a refund, the refund is reversed; this can result in a negative balance that offsets other available credits.

Run Laravel's scheduler every minute and a supervised persistent queue worker. Media preparation may take additional scheduler cycles before sending starts. The scheduler dispatches due recipients, and all workers share a database-enforced limit of 60 attempted messages per rolling minute for the configured phone number, shared with the inbox. Sending 10,000 messages therefore takes at least about 2 hours 47 minutes; Meta may impose lower limits. Confirmed rate-limit responses are retried up to three attempts; other confirmed failures can be retried from the report with a fresh credit reservation. Meta acceptance, delivery, read and failure statuses appear in the report after webhook processing.

An interrupted worker, timeout, malformed success response or uncertain Meta response is **not** retried or refunded automatically: the recipient is marked for review. An administrator must check Meta before confirming a message ID or confirming that it was not sent; an incorrect confirmation can cause duplicates or an incorrect refund. Wait at least two minutes after the attempt before resolving. Monitor review items, queue failures, webhook delivery and application logs. Scheduled dispatch requires the scheduler and workers to remain running; a delayed scheduler delays sends and stale-send review.

## Tests

The PHPUnit configuration specifies an in-memory SQLite database, and the test base class refuses to run against any other database. Clear cached production configuration and database environment overrides before running tests:

```sh
php artisan test --compact
```
