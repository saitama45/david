# Architecture

Detail behind the summary in [CLAUDE.md](../../CLAUDE.md). Read this when you need the layering,
where a responsibility lives, or which class owns a subsystem.

## Stack

| Layer | Technology |
|---|---|
| Frontend | Vue 3 + Inertia 1 SPA, PrimeVue 4, Tailwind 3, Vite 5 |
| Routing in JS | Ziggy (`tightenco/ziggy`) exposes named Laravel routes |
| Backend | Laravel 11, PHP 8.3 |
| Database | SQL Server (`sqlsrv`); session, cache and queue all on the database driver |
| Auth | Laravel Breeze (session) + Sanctum (tokens) + Spatie permissions |
| Audit | `owen-it/laravel-auditing` on most models |

## Layering

```
routes/web.php  →  Controller (thin)  →  app/Http/Services/*  →  Eloquent model
```

There is **no repository layer**. Services talk to Eloquent directly. Controllers validate,
delegate, and return an Inertia response; they should not hold business rules.

Two service directories exist and mean different things:

- `app/Http/Services/` — **domain logic**, 20 classes. New business logic goes here.
- `app/Services/` — infrastructure only: `GoogleDriveService`, `ImportQueueService`,
  `CommitUomChangeService`.

## Domain services

Approvals are per module, not generic: each is a Spatie permission (e.g. `approve mass order`,
`approve wastage level 1`), the approver's store assignment, and a status column on the module's own
table. Level counts can be settings — `WastageApprovalSettingsService::shouldShowLevel2()` decides
whether wastage has a second level. `WorkflowService` / `ApprovalMatrixService` are **dead code**:
their tables were dropped on 2025-11-30 and nothing live calls them.

`OrderingCutoffService` is the single source of the Mass Order and DTS cutoff rules (available
delivery dates, mass-order edit deadline, DTS batch edit lock), enforced on the server. It replaced
copies in `MassOrdersController`, `DTSMassOrdersController` and the Mass Orders page, and was proven
equivalent to them (80,352 cutoff/time combinations, 0 mismatches). `StoreOrderController` and
`AdoptionRateTrackingService::cutoffForTemplate()` still carry their own copies.

`RuleExceptionService` governs business-rule exceptions — see
[Data-Flows.md](Data-Flows.md#business-rule-exceptions). One evaluator per rule lives in
`app/Http/Services/RuleExceptions/`; the rule registry is `config/rule_exceptions.php`.

Ordering is split by variant: `StoreOrderService` (regular), `MassOrderService` (mass),
`DTSStoreOrderService` (direct-to-store), `IntercoService` (inter-company), `IntercoReceivingService` (interco receiving, per-line posting, sender confirmation),
`OrderCalculatorService` (suggested quantities), `OrderReceivingService` (receiving),
`OrderApprovalService` (approval transitions).

Supporting: `RoleService` (permission grouping for the role UI), `UserService`,
`MonthEndCountSettingsService`, `WastageService`, `AdoptionRateTrackingService`,
`SuccessRateService`, `GoLiveStoresService`, `ConsolidatedSOReportService`, `DeliveryScheduleService`,
`StoreTransactionService`, `CSCommitService`, `ApprovalNotificationService`.

`SuccessRateService` backs the Dashboard **Success Rate** tab, a port of the
"David - Adoption Rate and Success Rate" workbook. The **only** hand-keyed inputs are weekly
helpdesk ticket counts — Incoming and Closed per module (the workbook's "c/o SO" columns).

Transaction volume (the workbook's "c/o BS" columns) is **derived, never entered**: for each week a
module's transactions are the rows in that module's Adoption Rate adoption denominator, so Success
Rate and Adoption Rate are measured over exactly the same population.

| Ticket module | Adoption Rate dataset | Row date field |
|---|---|---|
| Order | `getOrderingTimelinessData` | `david_delivery_date` |
| Commit | `getCommitOrderTimelinessData` | `delivery_date` |
| Receiving | `getDeliveryLoggingTimelinessData` | `sap_dr_date` |
| Sales Upload | `getSalesUploadTimelinessData` | `date_of_sales` |
| Wastage | `getWastageUploadTimelinessData` | `date_of_wastage` |
| MEC | *none* — contributes no transactions | — |

MEC is a ticket type with no adoption indicator, matching the workbook, whose MEC transactions
column is empty for all 18 weeks. Admin/Technical concerns likewise carry no transaction base.

The Commit indicator no longer measures timeliness. Committing stopped being a prerequisite of
receiving, so `commitStatus()` scores every order that needs a commit as `Yes` (100%) and keeps `NA`
for DROPS, CPO and PUL-O finished goods. The rows stay `Yes` rather than `NA` so they still count as
commit transactions here; commit dates remain on the report for reference only.

The Sales Upload indicator is fixed at 100% for the same kind of reason: sales post automatically from
the POS replica (`pos:sync-sales`, see [pos-sales-sync.md](../pos-sales-sync.md)), so
`buildSalesUploadRows()` scores a live store's day `Yes` whether or not anything was uploaded. The
"Uploaded?" column, upload date and network days stay factual.

**Only go-live stores are measured.** `AdoptionRateTrackingService::liveRows()` removes, from all five
indicator datasets, every row of a store that was not live on the row's date. Live means from the
Monday of the store's go-live week, using the Go-Live Stores tab's definition
(`GoLiveStoresService::goLiveDates()`: the store's first `/mass-orders` order), not the POS feed list in
`config/pos_sync_profiles.json`. Such rows therefore count toward no indicator rate, get no section on
the Overall tab or series on the dashboard, and are not Success Rate transactions; a live store's days
before its go-live week are left out the same way. The one caller that keeps them is My Actions
(`include_not_live`), because a store that is not live still has orders and sales uploads to be
reminded of — that is also the only place the real "uploaded within 1 working day" verdict of a
not-live store is still read.

From those two the service derives Success Rate (`1 - total tickets / total transactions`), Close
Rate (`total closed / total tickets`), the module-vs-technical split and the running averages.
Per-week Adoption Rate falls back to `getWeeklyAdoptionTrend()` unless the week carries a manual
override. A week whose tickets were never encoded reports **no** success rate rather than a
misleading 100%, since its denominator is live but its numerator is simply unrecorded.

A **Weekly / Monthly** toggle (`period=week|month`) only regroups the weekly rows: each whole ISO
week joins the month holding its Thursday, counts and transactions are summed, Success Rate is
re-derived over encoded weeks only, Close Rate from the summed counts, and Adoption Rate averages
the month's weeks. Encoding stays weekly, and `totals` (the running averages) stay weekly in both
views. The derived-data cache is keyed on user + entity + filters + **accessible stores**, never on
the period, so a store-assignment change re-tallies and toggling the view reuses the cache.

The transaction counts and the adoption trend come from the same five datasets, so they are computed
and cached **together, and separately from the ticket figures**: fetching them twice would double
the cost of the page's most expensive query, and sharing a cache entry with the tickets made every
encoded week invalidate the (very slow) trend so the save appeared to hang.

Production PHP stops a request at 128MB (a local CLI usually allows 1024MB, so test with
`php -d memory_limit=128M`). `getIndicatorDatasets()` therefore keeps only `INDICATOR_ROW_FIELDS` of
each row (store, date, Yes/No statuses) and builds the commit dataset without reading the order
lines, because `commitStatus()` depends on the template alone. Anything new that the Overall, Adoption
Rate or Success Rate tab reads from a row must be added to that list, and a commit status that depends
on commit dates again needs the lines back. The report's Excel export raises its own limit, as the
Inventory Movement export does: every cell is in memory and writing the file takes a 16MB buffer.

`GoLiveStoresService` backs the Dashboard **Go-Live Stores** tab (`dashboard.go-live-stores`,
permission `view go-live stores dashboard`) — a rollout tracker, not an activity metric. A store goes
live in the ISO week of its first ordering transaction: its first `store_orders` row with
`variant = 'mass regular'` (the /mass-orders page), any status, bucketed on `created_at` (not
`order_date`, which is the future delivery date). It then stays live; whether it keeps ordering is the
Success Rate / Adoption Rate tabs' job. The store universe is every **active** (`is_active = 1`)
branch of the entity, independent of the viewer's store assignments. Default range starts at ISO
week 19. One grouped `toBase()` query (EntityScope kept, StoreOrder's default `$with` skipped).

`store_branches` carries two status fields: `is_active` ("Active Status") is authoritative;
`store_status` is legacy free text that reads "Active" even for inactive branches — do not use it.

## Core models

`StoreOrder` + `StoreOrderItem` are the central aggregate — every order variant is a `StoreOrder`
discriminated by `variant` (`mass regular`, `mass dts`, `INTERCO`, …) and `order_status`.

Other high-traffic models: `Wastage`, `ProductInventory`, `SupplierItems`, `SAPMasterfile`,
`POSMasterfileBOM`, `StoreBranch`, `Entity`, `User`, `MonthEndCountItem`, `SidebarMenuSetting`.

`Entity` is the tenant root and the parent of `StoreBranch`. 46 of 59 models carry `entity_id` via
the `BelongsToEntity` trait — see [Database.md](Database.md).

## Middleware

Appended to the `web` group in [bootstrap/app.php](../../bootstrap/app.php), in order:

1. `SetActiveEntity` — binds the active entity into `EntityContext`
2. `HandleInertiaRequests` — shares auth, permissions, notifications, sidebar
3. `AddLinkHeadersForPreloadedAssets`
4. `CheckSidebarMenuActive` — blocks routes whose sidebar entry is deactivated

Aliases: `check.persmission` (note the misspelling), `check.sidebar.active`, plus Spatie's `role`,
`permission`, `role_or_permission`.

## Frontend structure

- `resources/js/Pages/<Module>/` — one directory per module (~90), matching the controller name.
- `resources/js/components/` — shared components; `layouts/` — app shells; `composables/` —
  reusable logic (e.g. sidebar ordering); `lib/` — helpers.
- Sidebar order and labels are data-driven through `SidebarMenuSetting` and the `sidebarSettings`
  Inertia prop, with drag-reorder in the UI.
- The header (`layouts/App.vue`) links to two help pages: **Knowledge Base** (`/knowledge-base`,
  database-backed articles) and **Change Log** (`/change-log`). The Change Log is a static page with no
  controller, table or permission (`Route::inertia`, behind `auth`): its entries are the array in
  `Pages/ChangeLog/entries.js`, newest first, each with a date, module, type (New Release /
  Enhancements / Removed - there is no "Fixed"; a correction is logged as an enhancement), summary,
  process steps and business rules. It is written for users, so it ships with the
  code change it describes rather than being edited in the app.

## Background processing

`app/Jobs/`: `StartImportJob`, `SAPMasterfileImportJob`, `StoreTransactionImportJob`,
`ProcessStoreTransactionJob`. All Excel work runs on the dedicated **`imports`** queue over the
`database` driver, coordinated by `ImportQueueService` and tracked in `import_logs`.
See [Data-Flows.md](Data-Flows.md).

`app/Imports/` holds 22 maatwebsite readers; `app/Exports/` holds 54 writers.
