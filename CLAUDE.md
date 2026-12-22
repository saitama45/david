# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Permanent session instructions

1. At the beginning of every new session, read this file and Claude auto memory first.
2. Do not start a task by broadly or recursively scanning the entire repository.
3. Use the project map below to identify the relevant subsystem, then read only the files needed.
4. Perform broader exploration only if the documentation is missing, stale, or contradicted by source.
5. Source code remains authoritative when it conflicts with documentation.
6. After a verified architectural or workflow change, update this file and the relevant note in `docs/knowledge/`.
7. Save reusable discoveries, conventions, debugging insights, and architectural knowledge to auto memory.
8. Do not save temporary progress, speculative conclusions, or task-specific status as memory.
9. Keep this file concise to minimize startup tokens. Detailed knowledge belongs in `docs/knowledge/`;
   open only the relevant note per task — do not `@`-import them all.
10. Before ending each significant task, check whether documentation or memory has gone stale, and update it.

## Detailed knowledge (read only what the task needs)

| Note | Read it for |
|---|---|
| [docs/knowledge/Architecture.md](docs/knowledge/Architecture.md) | Layering, service catalogue, middleware order, frontend structure |
| [docs/knowledge/Data-Flows.md](docs/knowledge/Data-Flows.md) | Request lifecycle, import/queue flow, approvals, entity switching |
| [docs/knowledge/Database.md](docs/knowledge/Database.md) | Schema, tenancy columns, SQL Server dialect, migrations, safety |
| [docs/knowledge/Authentication.md](docs/knowledge/Authentication.md) | Entity login, permission enforcement, QA accounts |
| [docs/knowledge/Integrations.md](docs/knowledge/Integrations.md) | Google Drive, Excel, PDF, Redis, Sanctum, Ziggy, deployment |
| [docs/knowledge/Decisions.md](docs/knowledge/Decisions.md) | Why the architecture is shaped this way, and what it costs |

## System purpose

- **DAVID Inventory System** — inventory, ordering and multi-level approval platform for a
  multi-branch food operation (entities: Nono's, Coffee Bean & Tea Leaf).
- Store ordering (regular / mass / DTS / interco / emergency / F&V / ice cream), approval matrices,
  receiving, wastage, month-end counts, stock adjustments, cost and inventory reporting.
- Ingests sales and masterfile data (POS, SAP) through queued Excel imports.
- Scale: ~91 page modules, 107 module controllers (122 files incl. `Auth/` and `Api/`), 72 models, 159 migrations, 574 routes.

## Architecture

- **Frontend:** Vue 3 + Inertia 1 SPA, PrimeVue 4, Tailwind, Vite; Ziggy for named routes.
- **Backend:** Laravel 11 / PHP 8.3. Thin controllers → services → Eloquent. **No repository layer.**
- **Database:** SQL Server (`sqlsrv`); session, cache and queue all on the database driver.
- **Auth:** Breeze session login (**requires an entity**) + Sanctum for the small API surface;
  Spatie `laravel-permission` enforced per route.
- **Background:** dedicated `imports` queue, worker started by `startup.sh`, state in `import_logs`.
- **Integrations:** Google Drive, maatwebsite/excel, dompdf, Redis (installed, not the cache), Sanctum.

## Entry points

- [public/index.php](public/index.php) — HTTP front controller
- [bootstrap/app.php](bootstrap/app.php) — middleware stack, aliases, registered commands
- [routes/web.php](routes/web.php) — all app routes (~88 KB, 374 permission guards)
- [routes/auth.php](routes/auth.php) · [routes/api.php](routes/api.php) · [routes/console.php](routes/console.php)
- [resources/js/app.js](resources/js/app.js) — Inertia + Vue bootstrap
- [resources/views/app.blade.php](resources/views/app.blade.php) — root Blade shell
- [artisan](artisan) — CLI entry
- [startup.sh](startup.sh) — Azure boot: migrations, permission seeder, queue worker

## Directory responsibilities

- `app/Http/Controllers/` — 106 module controllers + `Auth/`, one per module, kept thin
- `app/Http/Services/` — **primary business logic** (35 classes)
- `app/Services/` — infrastructure only: Google Drive, import queue, UOM commits
- `app/Models/` — 72 models; 48 use `BelongsToEntity`
- `app/Models/Concerns/`, `app/Models/Scopes/` — `BelongsToEntity`, `EntityScope`
- `app/Support/` — `EntityContext`, `StockQuantity`
- `app/Http/Middleware/` — `SetActiveEntity`, `HandleInertiaRequests`, `CheckUserPermission`, `CheckSidebarMenuActive`
- `app/Imports/` (22) · `app/Exports/` (54) — Excel readers/writers
- `app/Jobs/` — `StartImportJob`, `SAPMasterfileImportJob`, `StoreTransactionImportJob`, `ProcessStoreTransactionJob`
- `app/Console/Commands/` — import reconcilers, `david:e2e`
- `app/Enum/` **and** `app/Enums/` — two live namespaces (see pitfalls)
- `resources/js/Pages/<Module>/` — Inertia pages, one directory per module
- `database/migrations/` (159) · `database/seeders/` (52)
- `tests/Feature/`, `tests/Unit/` — Pest · `e2e/` — self-contained Playwright suite
- `docs/knowledge/` — detailed notes indexed above

## Main data flows

1. Request enters [routes/web.php](routes/web.php) behind `auth` + `check.persmission:<permission>`.
2. [SetActiveEntity](app/Http/Middleware/SetActiveEntity.php) binds the active entity into
   [EntityContext](app/Support/EntityContext.php).
3. Validation in the controller (`$request->validate`), then delegation to `app/Http/Services/*`.
4. Persistence via Eloquent; [BelongsToEntity](app/Models/Concerns/BelongsToEntity.php) filters by
   `entity_id` and stamps it on create.
5. [HandleInertiaRequests](app/Http/Middleware/HandleInertiaRequests.php) shares auth, permissions,
   entities, sidebar settings and approval-count notifications.
6. Renders an Inertia page in `resources/js/Pages/<Module>/`.
7. Heavy work → `imports` queue → `import_logs`, reconciled every 60s in production.

Full detail: [Data-Flows.md](docs/knowledge/Data-Flows.md).

## Key components

**Services** ([app/Http/Services/](app/Http/Services/)): `RuleExceptionService`, `OrderingCutoffService`,
`OrderApprovalService`, `MassOrderService`, `CpoOrderService`, `StoreOrderService`, `DTSStoreOrderService`,
`OrderCalculatorService`, `OrderReceivingService`, `IntercoService`, `IntercoReceivingService`, `WastageService`,
`MonthEndCountSettingsService`, `MonthEndCountReadinessService`, `MonthEndCountRejectionService`,
`MonthEndCountIncidentReportService`, `MonthEndClosedPeriodService`, `MonthEndCountPostingService`,
`WastageApprovalSettingsService`,
`InventoryMovementService`, `MassOrderApprovalLevelService`,
`RoleService`, `UserService`, `AdoptionRateTrackingService`, `SuccessRateService`, `GoLiveStoresService`.

**Models**: `StoreOrder` + `StoreOrderItem` (core aggregate, discriminated by `variant` and
`order_status`), `Wastage`, `ProductInventory`, `SupplierItems`, `SAPMasterfile`, `POSMasterfileBOM`,
`StoreBranch`, `Entity`, `User`, `MonthEndCountItem`, `SidebarMenuSetting`,
`SuccessRateWeeklyTicket`.

**Controllers**: `DashboardController`, `MassOrdersController`, `DTSMassOrdersController`,
`IntercoController`, `WastageController`, `CSMassCommitsController`, `StockManagementController`,
`MonthEndCountController`, `RuleExceptionController`.

**Repositories**: none — services use Eloquent directly.

## Database

SQL Server (`sqlsrv`), timezone `Asia/Manila`. `entities` is the tenant root, `store_branches`
belongs to it, and 46 models carry `entity_id` filtered by a global scope. Most models are audited
(`owen-it/laravel-auditing`). Migrations run automatically on deploy.
Full detail: [Database.md](docs/knowledge/Database.md).

## Authentication and authorization

Login posts **`entity_id` with email/password**;
[AuthenticatedSessionController](app/Http/Controllers/Auth/AuthenticatedSessionController.php)
rejects inaccessible entities, then stores `session('active_entity_id')` and `users.last_entity_id`.
`SetActiveEntity` re-resolves and re-validates it per request. Authorization is Spatie permissions
via the `check.persmission:<permission>` route alias; the full permission list is shared to the
frontend so Vue gates UI with `can(...)`. `CheckSidebarMenuActive` is a second gate on top.
Entity switching: `POST /entity/switch {entity_id}` with `X-XSRF-TOKEN`.
Full detail: [Authentication.md](docs/knowledge/Authentication.md).

## Commands

- **Development:** `composer dev` (server + queue:listen + pail + vite), or `php artisan serve` +
  `npm run dev`. Use `PHP_CLI_SERVER_WORKERS=10` when driving Playwright.
- **Build:** `npm run build`
- **Lint:** `./vendor/bin/pint`
- **Tests:** `php artisan test` · `--testsuite=Unit` · `--filter=MassOrdersIndexTest` ·
  `./vendor/bin/pest tests/Feature/MassOrdersIndexTest.php`
- **E2E** (from `e2e/`): `npm run qa` (read-only) · `qa:watch` (headed) · `qa:full` (destructive) ·
  `qa:purge`
- **Imports** (dry-run unless `--apply`): `imports:reconcile`, `imports:doctor`,
  `imports:requeue-stuck`, `imports:recover-incomplete-jobs`, `imports:repair-failed-logs`,
  `migrations:reconcile`
- **QA fixture:** `php artisan david:e2e seed-user` / `php artisan david:e2e purge`

## Database safety

- **`daviddb` is a protected local database.** Never run destructive operations against it.
- Never run `migrate:fresh`, `migrate:refresh`, `migrate:reset`, `db:wipe`, destructive seeders,
  `DROP`, or `TRUNCATE` against it.
- Laravel tests must always use a separate isolated test database. [phpunit.xml](phpunit.xml)
  force-overrides `DB_DATABASE` to `daviddb_test`, and [tests/Pest.php](tests/Pest.php) applies
  `RefreshDatabase` to `tests/Feature` — that combination wipes whatever database is effectively
  configured.
- **Verify the active connection before running tests, migrations, seeders, or any
  database-modifying command.** `APP_ENV=testing` alone proves nothing.
- Restores, drops and truncations are for the user to run manually.

## Architectural decisions (summary)

Multi-tenancy by global scope; services instead of repositories; imports queued and reconciled;
route-level permissions shared to the frontend; data-driven sidebar; migrations run on deploy;
SQL Server as the target. Rationale and trade-offs: [Decisions.md](docs/knowledge/Decisions.md).

## Pitfalls and non-obvious behavior

- **`check.persmission` is misspelled** in `bootstrap/app.php` and used by 374 routes. Do not fix it.
- **Queued jobs and console commands have no session**, so no entity is bound — and with no context
  `EntityScope` does **not** filter. Use `EntityContext::runAs($id, fn () => ...)`.
- **A new model with `entity_id` is unscoped** until it uses `BelongsToEntity`.
- **`Model::insert()`, `upsert()` and `DB::table()` skip `BelongsToEntity`**, so `entity_id` lands NULL
  (invisible, and it collides on `(entity_id, …)` unique indexes). Stamp it from `EntityContext` explicitly.
- **`DeliverySchedule` (the 7 weekday rows) is shared, not entity-scoped.** All entities' store schedules
  point at ids 1–7; scoping it hid every non-Nono's store from templates. Don't add `BelongsToEntity` back.
- **`d_t_s_delivery_schedules` is shared by two pages, told apart by `variant`.** Delivery Schedules (DSP) files a
  Mass Orders template's days under its supplier code; DTS Delivery Schedules files `ICE CREAM` / `SALMON` /
  `FRUITS AND VEGETABLES`, and its save replaces those three only (it once detached every variant, dropping the
  store from its templates). Mass Orders' F&V is supplier `DROPS`, whose days count from **either** label: look a
  template's days up with `Supplier::scheduleVariants()`, never `wherePivot('variant', $supplierCode)`.
- **Dashboard Success Rate tab: only tickets are typed in.** `success_rate_weekly_tickets` stores
  Incoming/Closed per module and nothing else. Transaction volume is counted per week from the five
  Adoption Rate datasets (MEC has no indicator, so it contributes none), and Success Rate / Close
  Rate / totals are derived in `SuccessRateService`. Never add a transactions column.
  Transactions + adoption fallback are cached **together, and separately from the ticket data** —
  sharing one cache entry makes every save re-run the slow Adoption Rate trend and the save looks
  hung. With `HELPDESK_API_URL`/`KEY` set, Incoming/Closed come from ghelpdesk instead
  (`HelpdeskTicketTallyClient`, 5-min cache). A ticket type showing 0 there is a ghelpdesk item
  missing its "DAVID Success Rate" type on helpdesk `/items` (`items.report_key`), not a DAVID bug;
  NONOS counts every helpdesk company's tickets (`DAVID_TALLY_ALL_TICKETS_ENTITY` in ghelpdesk).
- **Adoption Rate only counts go-live stores, and its commit and sales upload indicators are always
  100%.** `AdoptionRateTrackingService::liveRows()` drops every row of a store that was not live on the
  row's date (live = from the Monday of its go-live week, `GoLiveStoresService::goLiveDates()`, the
  Go-Live tab's own definition) from all five datasets, so those rows reach no rate, no Overall section
  and no Success Rate transaction count. Only My Actions passes `include_not_live` to keep them.
  Committing is no longer a prerequisite of receiving (CS Commit Required does not change this indicator),
  so `commitStatus()` returns `Yes` (`NA` only for DROPS / CPO / PUL-O finished goods); sales post automatically from the POS replica (`pos:sync-sales`),
  so a live store's sales day is `Yes`, upload or not. Both must stay `Yes`, not `NA`: the Success Rate
  tab counts Yes/No rows as transactions. A new dataset must call `liveRows()` too.
- **A new permission is invisible in the role editor until it is listed in
  `RoleService::getPermissionsGroup()`'s `$permissionStructure`.** Unlisted permissions are silently
  dropped, not grouped under "Others". Admin still gets them (the seeder syncs all permissions to it),
  so the gap only shows when another role needs access.
- **An inactive user (`users.is_active` false, Users > Edit > Status) cannot log in** (`LoginRequest`) and is
  signed out on the next request (`EnsureUserIsActive`, first in the web stack). Use `User::isInactive()`:
  only a stored false counts, since an in-memory user built without the column (tests) has `is_active` null.
  Nobody can make their own account inactive.
- **The shared banner prop is `pageAnnouncements`, not `announcements`.** A page prop of the same name
  replaces a shared one, so Sidebar Management's list once showed every banner on its own page.
- **Announcements are banners per module** (Sidebar Management > Announcements, table `announcements`, keyed
  by sidebar `menu_key`, entity null = all). `CheckSidebarMenuActive::menuKeyFor()` maps a route to its module,
  falling back to its `.index` page, so `orders-receiving.show` shows Inbound Orders' banner; a page missing
  from that `ROUTE_MAP` gets none. No delete: switched off or `ends_on`.
- **An approved mass order CS has not committed by its commit cutoff is auto-committed** (since 2026-12-21,
  `AutoCommitService`, per template on Ordering Template Approval: `suppliers.auto_commit_from` + days before, time,
  minimum hours; default 1 day before, 11:59 PM, 4 hours; a new template starts on). Never a pending order. The line keeps
  `auto_committed_at`, has **no** `committed_by`, and CS can never change it: ask `StoreOrderItem::isCommitted()` /
  `->committed()`, never `committed_by` alone, and a new CS edit path must refuse such a line. Reports > Commit Performance
  (`CommitPerformanceService`) reads only marks that never move: `cs_committed_at` (first commit; `committed_date` is
  re-stamped by every Confirm All), `auto_committed_at` and `store_orders.commit_deadline_at` (fixed at the first commit).
  Get a CS deadline from `AutoCommitService`, never a hard-coded "1 day before". `orders:auto-commit` and
  `orders:remind-approvers` run in `startup.sh`'s orders-watch loop: production has no Laravel scheduler.
  Detail: [Data-Flows.md](docs/knowledge/Data-Flows.md#auto-commit-and-commit-performance).
- **Placing a CPO order needs the CPO template assigned to the user** (`user_suppliers`), on top of
  `create cpo orders`, as Mass Orders did; the role grant was data-migrated from CPO users' roles.
  **Each entity has its own CPO** (since 2026-12-07 a supplier code is unique per entity, and
  `user_suppliers` carries `entity_id`): "not assigned" in TC means TC has no CPO supplier or the user
  lacks TC's. Its items (and AO / EO / ALOC's) come from `SupplierItems::commissaryCodes()`: Nono's four
  commissary codes, or, in an entity with none of them (TC), every active template of its own (an empty CPO
  template download meant this). A form's `belongsToMany` sync must stay inside the active entity, or saving a user in TC
  drops their Nono's stores and templates. Detail: [Database.md](docs/knowledge/Database.md#pivots-of-scoped-models).
- **The "Business rules and next actions" panel (`WorkflowGuidance.vue`) can be switched off globally** in
  Sidebar Management (`settings` key `workflow_guidance.panel_visible`, default on). Off, the shared
  `workflowGuidance` prop is null on every page, so a missing panel is that setting, not a bug.
- **Bump the notification cache key** (`user_notifications_v7_<id>`, 1-min TTL in
  `HandleInertiaRequests`) when changing that payload's shape, and every `Cache::forget` of it.
- **There is no live approval matrix.** `WorkflowService`, `ApprovalMatrixService` and their
  controllers/tests are dead code (tables dropped 2025-11-30). Real approvals are a Spatie permission
  + the approver's store assignment + a status column on the module's own table.
- **Mass Orders Approval decides an order once.** Approve and Reject pass only while the order is
  `pending`, or `approved` with nothing committed or received (`MassOrdersApprovalController::decisionProblem()`,
  also sent to the page to hide both buttons). Never approve by id without it: approving a received
  order reset its status and, on CPO, added receiving rows a finalized delivery can never receive.
  Detail: [Data-Flows.md](docs/knowledge/Data-Flows.md#approval-flow).
- **Mass Orders Approval runs in levels per template (1-3, `suppliers.mass_order_approval_levels`).**
  An order stays `pending` until its last level approves; `store_orders.approved_level` counts levels
  passed and `approval_levels` is fixed at the first approval. Each level has its own permission
  (`approve mass order` / `... level 2` / `... level 3`, same for reject), checked against
  `MassOrderApprovalLevelService::decisionLevel()`: never decide an order or count "awaiting approval"
  without it, and never treat `pending` as "nobody approved yet". Only the last level commits CPO/AO/EO/ALOC.
  Detail: [Data-Flows.md](docs/knowledge/Data-Flows.md#approval-flow).
- **CPO is ordered in CPO Orders, never in Mass Orders** (since 2026-10-17). `CpoOrdersController` takes a typed
  Cost per line and, optionally, the vendor (`cpo_vendors`, copied onto the order). Since 2026-12-07 CPO follows its
  Ordering Template Approval switch like AO / EO / ALOC (it was locked on): on, `pending` for Mass Orders Approval;
  off, placed `approved` with no CS commit, straight to Inbound Orders. `MassOrdersController` refuses CPO everywhere,
  including moving an order to or from it in edit. **The store completes the order in Inbound Orders** (the office
  places it, the store holds the receipt): Vendor Name + Address, TIN optional (`orders-receiving.update-cpo-vendor`;
  a new name joins `cpo_vendors`), and the invoice / receipt (`attach-invoice`). `deliveryEvidenceProblem()` requires
  both **in place of** the image (`StoreOrder::isCpo()`). A CPO order has only the invoice box, no Image Attachments:
  read its files with `StoreOrder::invoiceFiles()`, never `cpoAttachments` alone, since an image from before counts
  as the receipt. A blank vendor is normal, so read a CPO order's vendor with a fallback.
  **A CPO order is edited in CPO Orders** (`edit cpo orders` + the CPO template, since 2026-11-06), under Mass Orders'
  rules kept in `CpoOrderService::editProblem()`: the list's pencil (`editable`) and the update both ask it. Never edit
  CPO through `StoreOrderService::updateOrder()`, which matches lines by item code alone (a CPO order may carry one
  item in two units). Detail: [Data-Flows.md](docs/knowledge/Data-Flows.md#approval-flow).
- **AO, EO and ALOC order the way CPO did in Mass Orders** (`Supplier::UNRESTRICTED_TEMPLATES`): any date
  but a closed one (`massOrderDateBlock()` null), stores with the template on **any** schedule day
  (`MassOrdersController::deliversOn()`), the commissary catalogue (`SupplierItems::catalogueCodesFor()`),
  priced from it, and no CS commit. While its Ordering Template Approval switch is on (since 2026-10-19 it
  can be turned off, CPO's since 2026-12-07) the order waits `pending` and
  Mass Orders Approval's last level commits it with its receiving rows; off, it is placed `approved` and goes
  straight to Inbound Orders at its ordered quantity. Add a template there, never another `=== 'CPO'` check.
- **Receiving needs no commit unless the template's CS Commit Required is on, so the last approval sets the
  committed quantity.** Inbound Orders lists `approved` orders and receives at `quantity_commited` (placed =
  ordered quantity). Mass Orders Approval's last level copies each line's approved quantity into it (and into
  unfilled `pending` receiving rows); a CS commit can only come after, since it moves the order past `approved`.
  Switching a template's approval off is refused while it has `pending` mass orders, which would otherwise
  vanish from the approval list.
- **CS Commit Required (Ordering Template Approval) holds back only `approved` mass orders placed since it was
  turned on** (`suppliers.cs_commit_required_from`); CS's first committed line releases the order, so
  `partial_committed` is listed. Ask `StoreOrder::waitsForCsCommit()` / its scopes, never the switch alone, and
  leave `RECEIVING_STATUSES` as it is: reports read it. A new receiving action goes through
  `receivingClosedProblem()`; a new Inbound Orders list or export goes through `applyCommonFilters()`. A waiting
  order still blocks the Month End Count, with no link. CPO, AO, EO, ALOC and DROPS cannot have the switch.
  Detail: [Data-Flows.md](docs/knowledge/Data-Flows.md#approval-flow).
- **Ordering cutoffs are enforced on the server** through `OrderingCutoffService` (mass orders, DTS).
  Never re-derive cutoff maths in a controller or Vue page. A blocked action may only pass with an
  approved one-time grant from `RuleExceptionService`, consumed **inside** the action's transaction.
  Detail: [Data-Flows.md](docs/knowledge/Data-Flows.md#business-rule-exceptions).
- **DTS batch update deletes and recreates the batch.** Any guard must run before its transaction.
- **Sales are dated by `store_transactions.order_date`, not `created_at`.** `created_at` is only the
  import timestamp — a day's POS file is uploaded the next day, and one upload usually carries
  several earlier sales dates. Any sales-by-date report must filter `order_date` (date-only, so
  `whereBetween` is already inclusive). The Inventory Movement Report had this wrong until 2026-09-18.
- **Wastage is dated by `wastages.wastage_date`, not `created_at`** (Inventory Movement Report and all that reads
  it, since 2026-12-21): stores encode late, and TC's November wastage showed 0 in November. Use
  `InventoryMovementService::wastageDate($table)` (falls back to `created_at` for old records), also for frozen
  `bom_consumptions` lines, whose own `business_date` is not reliable for wastage; `Wastage::wastageDay()` is its
  PHP twin. The Wastage Report (export included) and the wastage lists follow it too. Two things keep another date on
  purpose: the stock history row (approval day) and the bell's monthly count (encoding day).
  Detail: [Data-Flows.md](docs/knowledge/Data-Flows.md#sub-prep-wastage).
- **A negative sales quantity is a returned line and adds its BOM ingredients back** (since 2026-11-10, POS
  and Excel). POS return flag `1` (the sale later returned) posts as a sale; flag `2` (the return, negative
  lines) posts `add` movements, but only once its original is in `pos_sync_receipts`. Voids post nothing.
  Reports net returns because they sum `store_transaction_items.quantity`: never filter sales to positive
  quantities. Detail: [docs/pos-sales-sync.md](docs/pos-sales-sync.md).
- **A month end count is identified by its MEC Scheduled Date, not by a calendar month.**
  `month_end_schedules.calculated_date` often sits in the month after the schedule's `year`/`month`
  (the March 2026 count is dated Apr 5), so never map a picked date to a count through its month. The
  Qty / Cost Variance report picks its one count from a dropdown of those dates (`mec_date`), not from
  a free From / To range.
- **A count's period ends on its MEC Scheduled Date, never today.** The template's Current SOH and the
  download / upload blockers (`MonthEndCountReadinessService::countPeriod()`) read the 1st of the month
  counted through `MonthEndStockVariance::periodFor()`'s end, cut at today only while that date is still
  ahead. Run to today, October's undelivered orders withheld September's count (fixed 2026-10-05).
  **The template's Current SOH column is switched off for now** (2026-11-06, `config('month_end_count.template_current_soh')`,
  env `MEC_TEMPLATE_CURRENT_SOH`); the blockers still run, and uploads store `current_soh` 0 without it.
- **Sidebar badges of Orders, Commits, Wastage and MEC are the bell's counts** (`notifications.*Count`, read in
  `Sidebar.vue`'s `moduleBadges`); a closed group shows the total of its items. Change a count in
  `HandleInertiaRequests`' notifications (bump its cache key), never with a second query in the sidebar.
- **Notification emails come from Administration > Email Notifications, not `.env`**: a no-reply SMTP account in
  `settings` (`notification_mail.*`), built per send by `NotificationMailService::mailer()`. The commit variance email
  (CS Mass Commits Confirm All, lines committed at a quantity other than ordered) goes after the response to the
  store's Head Chef / Director of Operations / VP of Operations / AOM emails, once per committed quantity
  (`store_order_items.commit_variance_notified_qty`). The wastage approved email goes after the response from
  `WastageService::finalizeWastageApproval()` (every final approval) to the store's Wastage Approval Email
  (`store_branches.wastage_approval_email`) only. Detail: [Integrations.md](docs/knowledge/Integrations.md#mail).
- **SQL Server hands integer columns back as strings** (`"entity_id":"1"`), so `$item->committed_by !== $user->id` is
  always true. Compare ids with `(int)` or `==`.
- **The Inbound Orders sidebar badge is the list it opens** (`OrderReceivingService::dueToday()`: `applyCommonFilters()`
  + the Committed tab + today's Delivery Date, shared as `inboundDueToday`, cached a minute per user, entity and day).
  Change what it counts only by changing those list filters, never with its own query.
- **The Qty / Cost Variance report has no figures of its own - they are the Inventory Movement Report's.**
  `MonthEndStockVariance::rows()` reads `InventoryMovementService::movementDataForBranches()` over the
  count's `period()` (1st of the month counted through the MEC Scheduled Date, kept inside that month),
  so Actual / Theoretical / Qty Variance = Actual MEC / Theoretical SOH / Variance in the SAP base unit,
  Supplies Used included. Cost is `SupplierUnitCost::find()` for that unit (0 when unpriced, never 1).
  Never read theoretical back from the stock ledger again: it ignored Supplies Used and mixed count units.
  Detail: [Data-Flows.md](docs/knowledge/Data-Flows.md#qty-variance--cost-variance-report).
- **Supplies usage has no transaction - only the MEC count reveals it.** An item is supplies when its
  SAP Item Type is OPERATING / CLEANING SUPPLIES or a supplier item's category is `Supplies`. Nobody
  logs usage (the Stock Management log-usage / cost-centre path has never been used), so the level-2
  MEC adjustment is where it lands. The Inventory Movement Report's Supplies Used is the book balance
  the count does not find (never negative; recipe items like cups are already in Sales).
- **Never join `sap_masterfiles` on `ItemCode` inside a SUM.** An item has one row per AltUOM (and can
  have two `BaseUOM=AltUOM` rows), so every line is counted once per matching row. Sum per
  `(item_code, unit)` from the source table and convert with `AltQty × AltUOM = BaseQty × BaseUOM`.
  The Inventory Movement Report does this: one row per ItemCode, in the SAP BaseUOM of its conversion
  rows (36 Gm sold of a 1000 Gm Bag = 0.036 Bag), with inconvertible units listed in `unconverted_units`
  (fixed 2026-09-24; it had doubled every total).
- **SAP Item Type belongs to the ItemCode, not the `sap_masterfiles` row.** It lives in
  `sap_item_type_assignments (entity_id, item_code)`; read it with `SAPMasterfile::withItemType()` /
  `whereItemType()`. Never add a per-row type column - rows are per AltUOM and would drift apart.
  Types are deactivated, never deleted. An import without an `Item Type` column leaves types alone.
- **Stock lives on one base row per linked unit group - resolve it with `App\Support\ItemStockUnit`.** Never
  pick "the `BaseUOM = AltUOM` row" with `->first()`: an item can have two (Can/Can + Case/Case). Units
  SAP links by conversion share the SAP base unit's row (48 Can = 1 Case -> Case); an unlinked base
  (Sprite's Can next to LIT) keeps its own. Convert with `factor()` (BaseQty / AltQty, chained), never
  `BaseQty` alone. Misplaced history: `php artisan stock:rekey-base-rows` (dry run; `--apply`).
  Item pickers and stock lists offer **every unit** (Gm has no Gm/Gm row) once each via
  `ItemStockUnit::onePerUnit()` - never filter to `BaseUOM = AltUOM` rows. Price a unit with
  `App\Support\SupplierUnitCost` (supplier cost is per ItemCode + uom), never by ItemCode alone.
  The Mass Orders upload priced a Pack line with the Gm row (0.19 for 187) until 2026-11-23; it now uses
  `SupplierUnitCost::fromRows()` over the template's catalogue. Still by ItemCode alone: DTS, Store Orders,
  CS Mass Commits edits and `OrderListImport`. Mass Orders Edit holds one line per ItemCode (`updateOrder()`).
- **SAP import key is ItemCode + AltUOM + BaseUOM** (per entity). SAP restates a pack in a second
  base (Case = 48 Can and Case = 18720 Gm); both rows import. A second base is still refused unless
  the file gave that same AltUOM under the accepted base first. Stored blank-BaseUOM pairs match without it.
  The one-by-one Create on `/sapitems-list` applies the same key and base guard (a pack already on file may be
  restated); Supplier Items' Create applies the import's assigned-supplier and SAP ItemCode + unit checks.
- **A supplier item's unit may be a unit SAP gives only as a BaseUOM** (since 2026-11-22). TC's SAP Masterlist
  writes "1000 Gm = 1 Bag" with no Bag / Bag row, so its ordering unit was refused while the import and Create
  checked AltUOM alone. Look a unit up with `SAPMasterfile::unitsOf()` / `forUnit()` (AltUOM row first, else the
  row it is the BaseUOM of), never `UPPER(AltUOM) = ?` alone; `singleRowPerJoinKey()` adds the missing 1 = 1 row
  so report joins on `AltUOM = uom` still find the item. Stock already converts it through `ItemStockUnit`.
  The MEC template upload and the store count upload look the Bulk UOM up the same way (2026-11-23: TC's
  64-row template list imported 9). **Stock unit is not report unit:** such an item's stock stays on the small
  unit's row (`unit()`), but reports show `ItemStockUnit::sapBaseUnit()` / `sapBaseFactors()`, the unit its
  conversions point at (6 Slice = 1 Loaf -> Loaf). On prod only TC differs (60 of 220 items). Never post in it.
- **An order line can have no supplier item.** Add Unlisted Item (`/orders-receiving/show`) briefly
  (2026-10-02) took any active SAP Masterlist item, so `store_order_items` rows exist whose
  `supplierItem` is null (ordered qty 0). Read the line's own `item_code` / `uom` / `item_description`,
  never `supplierItem->…` or `supplier_item.…` without a fallback: Confirm Receive All used the supplier
  item's code and would have marked such a line received without posting stock. Add Unlisted Item now
  takes only the order's supplier list (item + unit, at the supplier cost); the SAP tab was removed "for now".
- **Receiving is locked by Final Receive All, not by time.** `store_orders.receiving_finalized_at/_by`;
  every item-list action (receive, edit/delete history, add unlisted, confirm) checks
  `OrderReceivingService::receivingLockedProblem()`. Confirm Receive All leaves the list open.
  The old 3-day window from `order_date` is gone. Delivery receipts and images stay editable.
- **An Inbound Orders delivery cannot be received before its Delivery Date** (`order_date`, Manila day).
  `OrderReceivingController::receivingClosedProblem()` (locked, else `receivingNotDueProblem()`) guards
  every item-list action; a new one must call it. The page hides the buttons and shows a notice from the
  `receivingNotDue` prop. Interco Receiving does not apply the rule.
- **Only Final Receive All posts a delivery to stock** (since 2026-10-06; Confirm Receive All posted too
  before). Confirm Receive All (`confirmUnpostedReceipts()`) only turns `pending` rows into `received` at
  their committed quantity and marks the order received; `OrderReceivingController::postReceiptsToStock()`
  is called by Final Receive All alone. Never post stock from another receiving action. A confirmed
  delivery therefore counts in no report and holds its Month End Count back until it is finalized;
  Inbound Orders lists them under the For Final Receive All tab (`currentFilter=for_final`: open order
  with a `received` row). Interco Receiving has the same three actions (Zero All, Confirm Receive All,
  Final Receive All), with per-line posting (next bullet). Detail: [Data-Flows.md](docs/knowledge/Data-Flows.md#approval-flow).
- **`product_inventory_stocks` is not a balance.** Receiving and interco `create()` rows in it (several per
  store and item, some negative), so `->first()` reads one fragment. SOH is the stock history, store-filtered
  and unscoped: `SohAdjustmentService::balances()`, the same sum the interco item search shows as Sender SOH.
  The interco save check (`IntercoRequest`) read the cache until 2026-10-20. On Create Store Transfer the
  **Sender Store (source of stocks)** (`sending_store_branch_id`, any active store) is chosen first, then the
  **Destination Store** (`store_branch_id`, the user's assigned stores); quantities may be any amount above 0.
  Lines hold Sender SOH until received, and units of one item share one balance: the item endpoints send
  `stock_row_id` + `stock_factor`, the pages subtract with `resources/js/lib/intercoSoh.js`, and
  `IntercoRequest` sums lines per stock row. Keep all three in step.
- **An interco line received short or over waits for the sending store, and nothing moves for it.**
  `IntercoReceivingService::finalReceive()` posts only lines whose receipts add up to `quantity_commited`
  (4 dp); the rest become receipt status `for_confirmation`, which the `pending`/`received` lists of every
  receiving action already skip. The sending store (assigned + `receive interco requests`) answers on
  `/interco/show`: Confirm posts at the received quantity, Re-Send returns the row `received` with
  `sender_decision = resent`. The transfer is RECEIVED and locked only once every receipt is `approved`.
  Receiving opens at `approved`: the Store Commits commit is optional, and the first receiving action
  moves the transfer `in_transit`, which closes Store Commits. A `for_confirmation` row holds the
  sending store's MEC (`interco_confirm`) - not the dropped "not committed" check. The `/interco` "For Your
  Confirmation" card and filter (`status=for_confirmation`, which the MEC blocker links to) both use
  `IntercoService::whereAwaitingSenderConfirmation()`; rows carry `for_confirmation_count`. Outbound Interco in
  the Inventory Movement Report is posted receipts only, never `quantity_commited`; what is not posted
  yet shows in its Pending Interco Transactions column (`interco_pending_qty`, + in / - out), which
  is in no balance: never add it to Theoretical SOH, Variance or Final Variance.
  Detail: [Data-Flows.md](docs/knowledge/Data-Flows.md#interco-receiving-and-sender-confirmation).
- **Receiving has no approval step.** A receipt row's `approved` status means *posted to stock* by the
  store's Final Receive All (`pending` → `received` → `approved`); `/receiving-approvals` is a
  legacy page outside the process. Never tell a user a receipt is "awaiting approval" or link there:
  an unposted quantity is "waiting for Final Receive All", in Inbound Orders.
- **Zero All is the one receiving action that needs no delivery receipt and no image.** It is for a
  delivery that did not arrive: `OrderReceivingService::zeroUnconfirmedReceipts()` sets every unposted
  row to 0 / `Unserved` (status `received`) and posts nothing. Confirm / Final Receive All check
  `postingEvidenceProblem()`, which waives the receipt + image only while every receipt of the order is
  0; an untouched placeholder still carries its committed quantity. Every other action that records a
  quantity keeps `deliveryEvidenceProblem()`.
- **Wastage approval may take SOH negative** while Wastage Settings' "Negative Stock on Approval" is on
  (the default). A shortfall needs `confirm_negative_stock` on the approve request, enforced by
  `WastageService::approvalStockProblem()`; never re-add a hard stock block in the controllers.
  Detail: [Data-Flows.md](docs/knowledge/Data-Flows.md#approval-flow).
- **Wastage and Month End Count each take 0, 1 or 2 approval levels, saved per entity** (since 2026-12-21;
  TC runs both at 0). At 0 the store's own action is final: Save Wastage Record posts the record
  (`WastageService::postWithoutApproval()`, flag `wastages.posted_without_approval`) and Submit Count posts
  the count. The final status never changes (`approved_lvl2` / `level2_approved`), so never read it as
  "a Level 2 approver approved this", and never assume a record passes Level 1 first. Ask
  `WastageApprovalSettingsService` (`postsOnSave()`, `level1IsFinal()`) and
  `MonthEndCountSettingsService::approvalLevels()`, never a hard-coded two-level flow. A count is posted
  to stock only by `MonthEndCountPostingService::post()`, from whichever step is final. Wastage Settings'
  levels and Negative Stock on Approval read `<key>.entity_<id>` and fall back to the old shared key:
  never write the shared key. A record or count already waiting when levels are lowered is finished at
  the level it waits at, and that approval page stays in the sidebar until it is empty (`show_level1` /
  `show_level2`). Detail: [Data-Flows.md](docs/knowledge/Data-Flows.md#wastage-and-month-end-count-approval-levels).
- **`pos_masterfiles.Category` is free text, not a Menu Categories key.** Forms must offer
  `POSMasterfileController::categoryNames()` (menu categories + categories in use); a Select given only
  `MenuCategory::options()` shows blank for every other category. `pos_masterfiles.UOM` (2026-10-05) is
  free text for reference only; nothing computes with it.
- **A figure of the Inventory Movement Report opens its transactions** (`InventoryMovementDetailService`,
  `/reports/inventory-movement/details`). Each of its queries is the row-by-row twin of the one
  `InventoryMovementService` sums for that column: **change a column's source, filter or unit in one
  and change it in the other**, or the popup stops adding up to the figure
  (`InventoryMovementDetailTest` compares all ten). Unit conversion is shared through `itemUnits()`.
  The popup's Export Excel (`InventoryMovementDetailExport`) is the same `details()` unpaged; its
  headings are `LABELS`, a copy of `detailColumns` in the page - rename a column in both.
- **The Inventory Movement Report's Adjustment explains a Variance; it posts no stock.**
  `inventory_movement_adjustments` holds one signed quantity + required reason per store, ItemCode and
  month (the To Date's, the rule that picks Actual MEC), and Final Variance = Variance + Adjustment.
  `InventoryMovementAdjustmentService::apply()` adds both in the report's controller only, so the MEC
  template and the Qty / Cost Variance report, which read `InventoryMovementService` directly, never see
  them. Saving needs `adjust inventory movement variance`; a 0 with a reason takes one back, nothing is
  deleted. Detail: [Data-Flows.md](docs/knowledge/Data-Flows.md#inventory-movement-report-adjustment).
- **An Item Type carries an Inventory Class** (`sap_item_types.inventory_class`: INVENTORIABLE or NON-INVENTORIABLE,
  set on `/sapitems-list/types`), and the Inventory Movement and Qty / Cost Variance reports list one class at a
  time, INVENTORIABLE by default. The filter lives in those two controllers (`SapItemTypeService::inReport()`), never
  in `InventoryMovementService`, so the MEC template still reads every item. An item with **no Item Type stays on
  the INVENTORIABLE list**: most codes have none, and hiding them would empty the report. The class has nothing to do
  with Supplies Used, which still goes by the type names in `SUPPLIES_ITEM_TYPES`. A type's **Count in Report Totals**
  (`counts_in_totals`) is separate from its class: No keeps its items listed but out of the Qty / Cost Variance
  report's totals, which is how Finance reads them without SMALLWARES and CAPEX.
  Detail: [Data-Flows.md](docs/knowledge/Data-Flows.md#inventory-class-of-an-item-type).
- **`Dialog`, `DialogContent`, `DialogHeader`, `DialogTitle`, `DialogDescription` and `DialogFooter` are registered
  globally in `app.js`**, and over thirty pages rely on it. Without them Vue renders the browser's native `<dialog>`: the
  form opens inline under the page, with no window, and still works, so nothing fails (this went unnoticed from
  2025-11 to 2026-11). **A PrimeVue picker inside a Dialog needs `append-to="self"`**: a modal turns pointer events off for
  the page and traps focus, so a list opened on the body shows but cannot be clicked, and its search box loses what is
  typed. `tests/Unit/DialogComponentsRegisteredTest.php` guards both.
- **A report prints every quantity, amount and percentage with four decimals**, whatever the value
  (5 -> 5.0000), the same on the page, in the PDF and in the Excel export. Pages use
  `resources/js/lib/reportNumbers.js`; exports use `App\Support\ReportNumber` (`EXCEL` number formats,
  `format()` for text) and need `WithStrictNullComparison`, or a 0 is written as an empty cell. Never
  format a report number locally or send Excel a `number_format()` string. Counts and ranks stay whole.
- **An SOH adjustment waits as a stock history row no balance counts.** `SohAdjustmentService` files
  it as `product_inventory_stock_managers` action `soh_adjustment` (signed difference, in the item's
  stock unit, on its stock row); approving rewrites that same row to `add` / `out` and refreshes the
  cache, rejecting parks it as `soh_adjustment_rejected`. Never add either action to a balance, and
  never post a correction any other way. `/soh-adjustment` lists SAP unit rows, not the dead
  `product_inventories` table. Detail: [Data-Flows.md](docs/knowledge/Data-Flows.md#soh-adjustment).
- **A wastage line can have no SAP item: a POS item line, a Sub-Prep or (since 2026-12-20) a finished good.**
  `wastages.pos_masterfile_id` is set and `sap_masterfile_id` NULL. A Sub-Prep (`POSMasterfile::isSubPrep()`)
  is filed in its POS UOM at its Supplier Items cost; a finished good (any other active POS item with a BOM)
  by the `Order` when it has no UOM (`wastageUnit()`; none has one on the live lists), at the total of its BOM
  lines' **Total Cost** (`SubPrepRecipe::unitCost()`; the SRP is a selling price, never a cost). Never price a
  BOM line as BOM Qty x Unit Cost where it has a Total Cost: Nono's BOMs give the Unit Cost per recipe gram
  beside a BOM Qty in LIT / KG. Read a line's item with `Wastage::lineItem()`, never `sapMasterfile->...`
  without a fallback; a POS line is `pos_masterfile_id` set (`sub_prep` is true for a Sub-Prep only), and
  `wastageType()` words it. It holds no stock: approval deducts, and the Inventory Movement Report charges,
  its raw materials through `App\Support\SubPrepRecipe` (BOM Qty x quantity, **per one unit, as a sale reads
  the BOM**; a prep mix on the BOM is broken down into its own raw materials). Anything that sums wastage per
  SAP item must add that breakdown. The search lists a product as itself, never its ingredient list (that
  list was removed 2026-11-22 at the business's request).
  Detail: [Data-Flows.md](docs/knowledge/Data-Flows.md#finished-good-wastage).
- **A Sub-Prep is broken down into its BOM wherever its code appears, and is never a report row** (since 2026-11-23).
  TC also lists its mixes on the SAP Masterlist and the MEC template (SP-0001 Matcha Prep Mix, 430 Gm = 1 Batch), and
  drinks' BOMs name them. `App\Support\SubPrepBreakdown` (POS Category SUB-PREP **with** a BOM; BOM Qty per POS UOM,
  converted through the mix's own SAP rows, nested mixes followed) is the one rule: a sale posts the raw materials
  (frozen lines carry `bom_consumptions.sub_prep_code`), and `InventoryMovementService::breakDownSubPreps()` moves
  counts, old sales lines, SAP-row wastage and orders filed under the code onto the raw materials (`sub_prep_parts`).
  The popup (`withSubPreps()`), the report's item list (`reportItems()`), the Qty / Cost Variance rows and the wastage
  search follow. The mix's SAP rows only convert units: never post stock to them. **A counted mix adds only to raw
  materials counted in the same count** (an uncounted one's book already holds it): MEC Level 2 posts that part as
  its own `SUBPREP_REF::` movement and sets the mix row to 0 (`SubPrepCountStock`), and the report's Beg Bal /
  Actual MEC follow the same rule. Counts approved before: `stock:break-down-sub-preps` (dry run; `--apply`). Detail:
  [Data-Flows.md](docs/knowledge/Data-Flows.md#sub-prep-breakdown).
- **Wastage's out-of-stock block is in the search box only, and an entity can switch it off.** Wastage
  Settings' "Out-of-Stock Items on Create" is per entity (`settings` key
  `wastage.create_allow_out_of_stock.entity_<id>`, default off); the search answers `allow_out_of_stock`
  and `ItemAutoComplete` lets such rows be picked. Save never checks stock; approval does, through
  Negative Stock on Approval. Detail: [Data-Flows.md](docs/knowledge/Data-Flows.md#wastage-item-search).
- **"No Wastage for the Day" (`no_wastage_days`) and a wastage record never stand for the same store and
  date.** `NoWastageDayService::problem()` refuses the mark while a non-cancelled record is dated that
  day, and a marked day takes no record: `recordProblem()` is checked by `WastageRequest` and by both
  wastage create paths; a new way to create wastage must call it too. A mistaken mark is undone with
  Unmark (`withdrawn_at/_by`), never deleted. Detail:
  [Data-Flows.md](docs/knowledge/Data-Flows.md#no-wastage-for-the-day).
- **A Month End Count can be rejected at Level 1 or Level 2, and both return it to the store** through
  `MonthEndCountRejectionService::returnToStore()` (rows `rejected`, upload reopened, re-upload replaces
  them and starts again before Level 1). Never give one level its own reject logic. Before submitting,
  the store replaces its own `uploaded` count with Re-upload Count (upload with `replace=1`); a sheet or
  count with nothing counted (every Bulk / Loose Qty 0) is refused at upload and at submit.
  Detail: [Data-Flows.md](docs/knowledge/Data-Flows.md#month-end-count-approval-and-rejection).
- **A posted Month End Count takes forgotten items only through Add Missed Items** (since 2026-12-22,
  `MonthEndCountMissedItemsService`, Store Progress, permission `add missed month end count items`, meant for
  Accounting). Add only: an ItemCode already counted is never changed. Only the store's latest posted count,
  no date cutoff. The line is a normal `level2_approved` row with `added_after_posting_*`, and its stock is posted
  on the count's own posting day (`postedOn()`), never today, Sub-Preps included. A blank sheet line is simply
  not in the count (its stock is untouched); Review lists such template lines before Submit.
  Detail: [Data-Flows.md](docs/knowledge/Data-Flows.md#add-missed-items-after-posting).
- **A store still pending after the MEC Scheduled Date owes an Incident Report, and the gate outlives
  the pendings.** `MonthEndCountIncidentReportService::problem()` refuses the template and the upload
  until the report is filed, even once every pending is finished; a new way to take or upload a count
  must call it. The report row is opened only when the server sees the pendings (page, download,
  upload - nothing sweeps the stores) and collects them until filed. Switched per entity by
  `month_end_count_settings.incident_report_required` (default on); a test of the pendings gate alone
  must switch it off. Detail: [Data-Flows.md](docs/knowledge/Data-Flows.md#month-end-count-incident-report).
- **A final (Level 2) approved Month End Count closes the store's dates through its MEC Scheduled Date**,
  kept inside the month counted (`MonthEndStockVariance::periodFor()`: a count dated Oct 29 leaves Oct 30-31
  open, March's dated Apr 5 closes Mar 31). `MonthEndClosedPeriodService` is the only source. Pages get
  `closedThrough` (per store) or `closedForAllStores` (a calendar several stores share) to disable the
  dates, and the server refuses them again with `problem()`: mass order upload / template / edit, DTS
  store / update, wastage create, sale create, receipt date. Only *choosing* a closed date is refused - a
  transaction keeps one it already has. POS sales sync / import and receipts stamped `now()` are not
  checked. A new form with a transaction date must use the service, never its own month maths.
  Detail: [Data-Flows.md](docs/knowledge/Data-Flows.md#closed-dates-after-the-final-month-end-count-approval).
- **`supplier_items` text columns (category, brand, classification, packaging_config) and `config` are NOT
  NULL**, but blank form inputs arrive as null (ConvertEmptyStringsToNull). Store `''` / `0`, as the import does.
- **Fresh migrations create a UNIQUE index on `sap_masterfiles.ItemCode`** that the live database does
  not have (one row per AltUOM). Test fixtures needing two UOM rows must drop it.
- **A POS BOM line is POSCode + ItemCode + BOMUOM + Assembly, but one item may repeat with a different
  BOMQty** (each line is deducted separately per sale). The import updates the line with the same
  BOMQty; a repeat with a new BOMQty is held back in the session for the user to allow or dismiss on
  `/pos-bom-list`, never written over the line before it (it silently did until 2026-09-25).
  The one-by-one Create there refuses the same line + BOMQty, saves a repeat only with `allow_repeat`
  (the form asks first), and - stricter than the import - requires BOMUOM to be a SAP unit of the item.
  **BOMQty may be negative, never 0** (since 2026-11-11, import accepts "(0.25)" too): a sale adds that item
  back, its return takes it out, and a Sub-Prep's negative line adds back on wastage approval
  (`SubPrepRecipe` keeps it; the wastage search leaves it out of the stock coverage). Never filter BOM lines to `> 0`.
- **A past sale or POS item wastage (Sub-Prep, finished good) is read from what it used, never from today's BOM** (since 2026-11-11).
  Posting and wastage approval freeze their ingredient lines into `bom_consumptions` (`App\Support\BomConsumptions`)
  and set `bom_frozen_at`; the Inventory Movement Report, its popup and its activity filter sum those lines and
  fall back to the BOM only where `bom_frozen_at` is NULL (`InventoryMovementService::frozenConsumption()` /
  `notFrozen()`). Never join `pos_masterfiles_bom` for a past figure again; only PMIX (a forecast) does, on purpose.
  A correction marks lines `superseded_at`, never deletes them. Older sales: `bom:freeze-history` (dry run; `--apply`).
  Detail: [Data-Flows.md](docs/knowledge/Data-Flows.md#frozen-bom-consumption-and-the-bom-change-history).
- **The TC entity's manual sales upload is a daily summary, not POS receipts** (since 2026-11-20).
  `SalesUploadFormat` picks the reader by entity code (`TC` -> `TcSalesSummaryImport`); each store +
  date posts as one sale (terminal `DAILY`, receipt `YYYYMMDD`) through the shared receipt processor,
  so a re-upload of that day is refused. A new manual layout goes through `SalesUploadFormat`.
  Detail: [Data-Flows.md](docs/knowledge/Data-Flows.md#manual-sales-upload-layout-per-entity).
- **Every write to a BOM line or POS item records the BOM Change History** through `App\Support\PosRecipeHistory`
  (`pos_recipe_changes`, `/pos-bom-list/history`): forms, both imports and allowed repeats. The BOM import writes
  with `DB::table`, which the auditing package never sees, so a new write path must call the recorder itself.
- **Two enum namespaces**: `App\Enum\` (OrderStatus, UserRole, Days, TimePeriod) and `App\Enums\`
  (IntercoStatus, WastageStatus).
- **Services live in `app/Http/Services/`**, not `app/Services/`.
- **SQL Server, not MySQL**: no `LIMIT` in raw SQL, `CONVERT(date, col)` not `DATE()`, `DATEDIFF`
  not `TIMESTAMPDIFF`, `STRING_AGG` not `GROUP_CONCAT`. Multi-column distinct counts need a subquery.
- **`Cannot roll back trans3. No transaction or savepoint of that name was found` is never the real
  error.** A statement inside nested transactions failed in a way that rolled the whole SQL Server
  transaction back, usually a PHP float below 0.0001 sent to a decimal column as `5.3E-5`. Store a
  computed quantity as fixed-point text, as `MonthEndCountItem::setAttribute()` does.
  Detail: [Database.md](docs/knowledge/Database.md#eloquent-gotchas).
- **Never chain `->with()` onto `selectRaw` + `groupBy`** — Eloquent silently returns null relations.
- **Date-only columns need `'date:Y-m-d'` casts**, or UTC serialization shows the previous day.
- **`startup.sh`'s foreground must stay instant**: php-fpm starts only when the script ends, and until then every
  visitor gets `502 Bad Gateway`. Put anything that runs artisan, composer or a recursive command in its background
  block. Detail: [Integrations.md](docs/knowledge/Integrations.md#deployment-platform).
- **Upload limits live in three files that must agree** (`App\Support\UploadLimits`): nginx `client_max_body_size`
  in `default.conf` (100 MB; unset it is 1 MB and nginx answers a bare `413 Request Entity Too Large` page) and
  PHP's `post_max_size` / `upload_max_filesize` / `max_file_uploads`, written by `startup.sh` at boot (the image's
  own: 8 MB, 2 MB, 20 files). None was set until 2026-12-21, when a 27-line wastage record was refused: it sends
  every line's evidence photos in one save. A form that sends many photos in one save shrinks them (`ImageUpload`
  `target-size-kb`) and checks the save with `uploadProblem()` first; receipt photos use `shrinkReceiptPhoto()`.
  Detail: [Integrations.md](docs/knowledge/Integrations.md#deployment-platform).
- **Toast each action from one place.** The layout mounts the only PrimeVue `<Toast />`; a page adding its
  own shows every toast twice. Inertia 1.3 re-creates the page on any visit without `preserveState`,
  even a redirect back to itself, so a page that toasts `flash.success` in `onMounted` already covers
  its forms and imports. Their `onSuccess` must not toast it again.
- **Any Inertia visit cancels the one in flight (Inertia 1).** The layout's 30-second
  `router.reload({ only: ['notifications'] })` once landed during uploads: the server finished, the page
  dropped the response, and no result showed (MEC templates, 2026-11-23). It now skips while a visit runs
  (`router.on('start'/'finish')` in `Layouts/App.vue`); a new background poll must do the same, or use `fetch`.
- **The entity switcher rebuilds the page (`preserveState: "errors"` in `EntitySwitcher.vue`).** An Inertia
  POST keeps the page's own state by default, so a form filled from props (`useForm({ x: props.x })`) kept the
  previous entity's values after a switch, and saving wrote them into the entity switched to (Wastage
  Settings, 2026-12-21). Never take the option away, and send any other "change of context" visit the same
  way. A page that must reopen on a tab puts it in the address with `keepTabInAddress()`
  (`resources/js/lib/tabInAddress.js`, a `preserveState` visit) and reads `tab` back from the controller:
  `history.replaceState` alone is lost, because Inertia rewrites the address from its own copy of the page
  before every visit, the 30-second poll included. `EntityController::switch()` also forgets the per-user
  notification cache. `tests/Unit/EntitySwitchRebuildsPageTest.php` guards both.
- **Nothing shows `flash.error` unless the page does.** The layout's `<Toast />` toasts nothing by itself, so
  an Inertia form answered with `back()->with('error')` just closes: Supplier Items' Update List looked like
  "nothing happens" for a user with no supplier in the entity (fixed 2026-11-21). Refuse a form with a
  `ValidationException` on its field. That upload runs in the request; it never reaches the Work Queue.
- **An import reads a formula cell as its text** (`=M2+1` -> 0) unless it implements `WithCalculatedFormulas`,
  and a `WithChunkReading` import cannot recalculate a formula pointing at an earlier chunk. Read the result
  Excel saved instead, as `SupplierItemsImport::useSavedFormulaResults()` does.
- **`e2e/.env.e2e` names `storerep@gmail.com`, which does not exist** in `daviddb`; the working QA
  pair is in auto memory (`reference_david_qa_profiles`), not the one in the `regression-test` skill.
- **Repo root holds throwaway diagnostics** (`check_*.php`, `debug_*.php`, `find_*.php`). Not app code.
- **Every New Release, Enhancement and Removed feature goes into the Change Log automatically, in the
  same task and commit - never wait to be asked.** Entries live at the top of
  [resources/js/Pages/ChangeLog/entries.js](resources/js/Pages/ChangeLog/entries.js) (page `/change-log`,
  the header button beside Knowledge Base). Write the process and the business rules in plain words for
  store and office users: no table, file, class or command names. Types are New Release, Enhancements
  and Removed; there is no "Fixed" (a correction is an Enhancement). Internal-only work is not logged.
  Follow the project `change-log` skill ([.claude/skills/change-log/SKILL.md](.claude/skills/change-log/SKILL.md)).
- New CRUD module → `laravel-inertia-module` skill. After changes → `regression-test` skill, then
  the `change-log` skill for anything users will notice.
  Commit messages: one-line subject, no body.
