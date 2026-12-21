# External Integrations

Detail behind the summary in [CLAUDE.md](../../CLAUDE.md).

## Google Drive (file storage)

Custom Flysystem disk, not a stock Laravel driver.

- Adapter: `masbug/flysystem-google-drive-ext`
- Registered by [GoogleDriveServiceProvider](../../app/Providers/GoogleDriveServiceProvider.php) via
  `Storage::extend('google', ...)`
- Disk config: the `google` block in [config/filesystems.php](../../config/filesystems.php)
- Wrapper: [app/Services/GoogleDriveService.php](../../app/Services/GoogleDriveService.php)
- Env: `GOOGLE_DRIVE_CLIENT_ID`, `GOOGLE_DRIVE_CLIENT_SECRET`, `GOOGLE_DRIVE_REFRESH_TOKEN`,
  `GOOGLE_DRIVE_FOLDER_ID`, `GOOGLE_DRIVE_TEAM_DRIVE_ID`
- The provider contains an explicit **CA-bundle fix** — it resolves `curl.cainfo` /
  `openssl.cafile`, falling back to `public/cacert.pem`, because Guzzle's TLS verification fails on
  the Windows dev box and the Azure container otherwise. Don't remove it when refactoring.
- It also logs the resolved folder / team-drive ID at boot, so `storage/logs` shows whether config
  actually reached the adapter.
- Helper scripts at the repo root (`get_google_refresh_token.php`, `artisan_google_auth.php`) and
  [GOOGLE_DRIVE_SETUP.md](../../GOOGLE_DRIVE_SETUP.md) cover obtaining a refresh token.
  `FILESYSTEM_DISK` defaults to `local`; Drive is opt-in per call.

## Excel import / export

`maatwebsite/excel` — 22 readers in `app/Imports/`, 54 writers in `app/Exports/`.
Imports never run synchronously; see the queue flow in [Data-Flows.md](Data-Flows.md).

## PDF

`barryvdh/laravel-dompdf`, used by `PDFReportController`, `InventoryMovementReportController`,
and `OrderingCalendarController`.

## Redis

`predis/predis` is installed and `REDIS_HOST` is set, but **cache, session and queue all run on the
database driver** — do not assume Redis is the cache backend.

## API tokens

`laravel/sanctum`. Only one API surface exists: the `auth:sanctum` group in
[routes/api.php](../../routes/api.php). The main app is session-authenticated.

## ghelpdesk ticket tally (outbound)

The Dashboard **Success Rate** tab pulls weekly Incoming/Closed ticket counts from ghelpdesk
(`GET {HELPDESK_API_URL}/api/integrations/david/ticket-tally`, header `X-Integration-Key` =
`HELPDESK_API_KEY`) via `app/Http/Services/HelpdeskTicketTallyClient.php` (cached 5 min; the tab's
"Refresh from Helpdesk" bypasses it). Matched by the active entity's `code`. Live counts are
read-only in the week modal and snapshotted into `success_rate_weekly_tickets`; if ghelpdesk is
unset/unreachable the tab falls back to the saved (or hand-encoded) counts. Which helpdesk items
count is controlled in ghelpdesk by `items.report_key`.

## Ziggy

`tightenco/ziggy` exposes named Laravel routes to JS. Registered in
[resources/js/app.js](../../resources/js/app.js) via `ZiggyVue`, so Vue can call `route('name')`.

## Mail

Local `.env` uses `MAIL_MAILER=log`, so nothing is delivered in development. Before any run that
can trigger notification mailables against real data, confirm the effective driver — a production
SMTP setting would email real recipients.

**Notification emails do not use `.env`** (2026-11-06). Administration > Email Notifications
(`EmailNotificationsController`, permission `manage email notifications`) saves a no-reply SMTP account in
the `settings` table (`notification_mail.*`, password encrypted with the APP_KEY: a new key means typing it
again), and `NotificationMailService::mailer()` builds an on-demand mailer from it (`Mail::build`). Driver
"log" writes the email to the log instead. Each notification has its own switch on the page.

The **commit variance email**: CS Mass Commits' `confirmAll()` collects the lines it committed where `quantity_commited` differs from
`quantity_ordered` (4 dp) and that quantity is not yet in `store_order_items.commit_variance_notified_qty`,
then `SendCommitVarianceEmails::dispatchAfterResponse()` mails each order's store (`CommitVarianceMail`,
view `emails.commit-variance`) at its Store Branches `head_chef`, `director_operations`, `vp_operations`
and `aom` (valid addresses only, comma / semicolon separated) and stamps the quantity. After the response,
so no queue worker is needed and a mail failure is only logged. `Mail::fake()` cannot fake `Mail::build`:
tests swap `mailer()` for the `array` mailer (`EmailNotificationsTest`).

The **wastage approved email** (2026-11-23, asked for TC: Kim is told when Cali approves): switch
`notification_mail.wastage_approval_enabled`. `WastageService::finalizeWastageApproval()`, the one path every
final approval takes (Level 1 in one-level mode, Level 2 otherwise, and the store's own save where the
entity runs wastage with no approval: the email then says the record was posted when saved), dispatches `SendWastageApprovedEmail`
after the response; the job re-reads the lines still `approved_lvl2` (an approval rolled back sends nothing)
inside `EntityContext::runAs()` of the store's entity, and `WastageApprovedMail` (view `emails.wastage-approved`)
goes to the store's `store_branches.wastage_approval_email` **only** (several addresses, comma / semicolon;
Store Branches validates each), never to the four store emails above. Recipients are per store on purpose,
not a permission: every admin gets each new permission on deploy. A Mailable's public property is view data
and overrides a `with` key of the same name.

The **approval reminder email** (2026-12-21): switch `notification_mail.approval_reminder_enabled`, off by default, with
days before the delivery (0-14, default 2) and one or two times a day (9:00 AM, 4:00 PM). `orders:remind-approvers`
(`OrderApprovalReminderService`) mails each approver the `pending` mass orders they can decide **now**
(`MassOrderApprovalLevelService::decisionLevel()`, their assigned stores, delivery from today to the set days ahead), one
email per entity, at their login email. The admin role does not count as an approver, as on Ordering Template Approval; an
order nobody can be reminded of is a warning in the log. Each time of day is taken once by an atomic update of
`notification_mail.approval_reminder_last_slot`, and saving the switch or the times takes the slot already passed, so
turning it on at 10:00 AM does not send the 9:00 AM email. Tests: `AutoCommitTest`.

## Deployment platform

Azure App Service (Linux, nginx + php-fpm). [startup.sh](../../startup.sh) maps nginx to `public/`,
tunes php-fpm worker limits, ensures the `storage:link` symlink, runs migrations and the permission
seeder, and starts the imports worker and reconciler. [default.conf](../../default.conf) and
[web.config](../../web.config) hold the server configs.

Nothing runs Laravel's scheduler in production: every repeating task is a background loop in `startup.sh` guarded by
`flock` (imports reconcile, POS sales sync, and since 2026-12-21 orders-watch: `orders:auto-commit` and
`orders:remind-approvers` every 2 minutes, log `storage/logs/orders-watch.log`). A `Schedule::` line alone never runs there.

**Nothing slow may run in the foreground of `startup.sh`.** Azure starts php-fpm only when the script ends, but
nginx answers from the first second and Azure sends visitors to the new container at once, so the whole
foreground is a bare nginx `502 Bad Gateway` (log: `connect() failed (111: Connection refused)`), static files
still 200. On 2026-12-21 that took about 4 minutes: composer, five artisan calls and a recursive chmod on the `/home`
network share. They now run in the background block, migrations first; the foreground only deletes the cached
config and views. Guard: `tests/Unit/StartupScriptTest.php`. The restart comes some minutes **after** the new
files are served, so a deploy is finished only once `/login` has gone through the restart and answers 200 again.

**Upload limits are set by the repo in three places that must agree** (`App\Support\UploadLimits`, kept in
step by `tests/Unit/Support/UploadLimitsTest.php`):

| Limit | Where | Value | The image's own |
|---|---|---|---|
| Request size, web server | `client_max_body_size` in [default.conf](../../default.conf) | 100 MB | 1 MB |
| Request size, PHP | `post_max_size`, written by [startup.sh](../../startup.sh) | 100 MB | 8 MB |
| One file | `upload_max_filesize`, same | 20 MB | 2 MB |
| Files in one request | `max_file_uploads`, same | 300 | 20 |

`startup.sh` writes the PHP values to `zz-david-uploads.ini` in every directory PHP scans for ini files,
before php-fpm starts, and prints the values in effect. Until 2026-12-21 none was set, so a request over
1 MB was answered by nginx's bare `413 Request Entity Too Large` page (Inertia shows it in a white window
over the page) and never reached the app. It surfaced on a wastage record of 27 lines: Wastage Record sends
every line's evidence photos in one save.

- **A form that sends many photos in one save shrinks them and checks the save first.** Wastage Create / Edit
  give `ImageUpload` `target-size-kb` / `max-dimension` (`EVIDENCE_PHOTO_MAX_KB` 300, 1600 px, in
  `resources/js/lib/imageCompression.js`), and refuse a save over the page's `uploadLimits` prop with
  `uploadProblem()` (`resources/js/lib/uploadLimits.js`) before anything is sent. 18 phone photos of 5.4 MB
  each went out as one 4.9 MB save.
- Receipt photos are shrunk to under 900 KB (`shrinkReceiptPhoto()`: Inbound Orders Upload Image and Upload
  Invoice / Receipt, Interco Receiving Attach Image). A PDF is sent as it is.
- **To confirm the limits on a deployment**, post a junk form of about 9 MB to `/login` without logging in:
  nginx's 413 page means its limit did not apply, Laravel's 413 page (title "Laravel") means PHP's
  `post_max_size` did not, and 419 Page Expired means both did. Nothing is written either way.
- site10 (IIS) has its own limits, which the repo does not set.

The same build is also sent by FTP to **site10** (MonsterASP, Windows / IIS), the `deploy_ftp` job of
[main.yaml](../../.github/workflows/main.yaml). There a PHP file a live request is reading cannot be
overwritten, and the server answers `550 Could not access file: driver error: calling GetHandle: failure`
(routes/web.php, 2026-11-06, after 14 green runs). The upload is therefore tried three times (30 s and
90 s apart); a retry resends everything changed since the last complete run, since FTP-Deploy-Action saves
its sync-state file only at the end.
