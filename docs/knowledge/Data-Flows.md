# Request and Event Flows

Detail behind the summary in [CLAUDE.md](../../CLAUDE.md).

## HTTP request lifecycle

1. **Route** — [routes/web.php](../../routes/web.php), guarded by `auth` and
   `check.persmission:<permission>` (374 such guards).
2. **Entity binding** — [SetActiveEntity](../../app/Http/Middleware/SetActiveEntity.php) resolves
   session `active_entity_id` → `users.last_entity_id` → first accessible entity, re-validating the
   choice against the user's accessible entities, then binds
   [EntityContext](../../app/Support/EntityContext.php) (a singleton, request-scoped).
3. **Validation** — inline `$request->validate([...])` in the controller for most modules.
4. **Business logic** — `app/Http/Services/*`.
5. **Persistence** — Eloquent. `BelongsToEntity` adds `EntityScope` to every query and stamps
   `entity_id` on create.
6. **Shared props** — [HandleInertiaRequests](../../app/Http/Middleware/HandleInertiaRequests.php)
   attaches `auth` (user, roles, permissions, accessible entities, `activeEntity`), `flash`,
   `sidebarSettings`, `wastageApprovalConfig`, and `notifications`.
7. **Render** — Inertia page under `resources/js/Pages/<Module>/`.

### Notification payload (performance-sensitive)

The `notifications` prop runs roughly a dozen count queries for pending approvals across every
subsystem. It is cached per user for **one minute** under `user_notifications_v7_<id>`.

- Bump the version in that cache key whenever the payload's **shape** changes, or users keep the
  stale structure for up to a minute.
- Counts are deliberately limited to the **current calendar month**.
- Several counts wrap a distinct subquery (`DB::table($q->select(...)->distinct(), 'sub')->count()`)
  because SQL Server cannot count multi-column distincts directly.

## Import / queue flow

```
Upload → controller → ImportQueueService → import_logs row (pending)
       → StartImportJob on the `imports` queue
       → SAPMasterfileImportJob / StoreTransactionImportJob
       → import_logs updated (processing → completed | failed)
```

The worker is started by [startup.sh](../../startup.sh):
`queue:work database --queue=imports --tries=1 --timeout=3600 --max-jobs=1 --max-time=3500`.

Because a single stuck row blocks the queue, a reconciler runs **every 60 seconds** in production
(`imports:reconcile --apply`), and four more commands exist for manual repair. All of them
**dry-run by default**:

| Command | Purpose |
|---|---|
| `imports:reconcile [--apply] [--stale-minutes=]` | Update logs, dispatch the next pending import |
| `imports:doctor` | Diagnose queue/log state |
| `imports:requeue-stuck [--apply] [--include-failed] [--stale-minutes=60]` | Requeue stalled processing logs |
| `imports:recover-incomplete-jobs [--apply]` | Reset recoverable logs, clean stale queue rows |
| `imports:repair-failed-logs [--apply]` | Repair failed log rows |

**Queued jobs have no session**, so no entity is bound. When `EntityContext` is empty, `EntityScope`
does **not** filter — an entity-aware job must set it explicitly, ideally
`EntityContext::runAs($id, fn () => ...)`.

**Only SAP Masterfile and sales uploads use this queue** (the Work Queue page). Supplier Items'
Update List imports inside the request (`SupplierItemsImport`: TC's 273-row list takes about a second)
and returns its summary as the `import_summary` flash, so it never appears on the Work Queue. It refuses
(no supplier assigned in the active entity) and fails with a `ValidationException` on `products_file`,
because the page shows no `flash.error`. A Sort Order typed as a formula is read as the result Excel
saved with it (`useSavedFormulaResults()`), since a chunked read cannot recalculate across chunks.

### Manual sales upload layout per entity

`StoreTransactionImportJob` asks `App\Support\SalesUploadFormat::importer()` which reader to use,
under the import log's entity. The entity with code **`TC`** uploads a daily sales summary
(`TcSalesSummaryImport`: Store Code | Date | Item Code | Item Name | Actual Item Name | Qty |
Net Sales, header found by content, row 6 in the template); every other entity uploads the POS
receipt report (`StoreTransactionImport`). The Store Transactions page (`salesUploadFormat` prop)
and `/excel/store-transactions-template` (`tc_sales_template.xlsx`, force-added: `storage/app/*` is
git-ignored) follow the same switch. Manual only: TC has no POS sync.

The TC file has no receipts, so each **store + date is one sale** with terminal `DAILY` and receipt
`YYYYMMDD`, posted through `StoreTransactionReceiptProcessor` like every other channel: the day's
items post together or not at all, and re-uploading a store/date is refused by the receipt key
(no second deduction). Store Code matches `location_code` or `branch_code` in the entity, and rows
are grouped by the store found, not the text. Item Code = POS Code; the two names are not checked.
Net Sales = `net_total` = `line_total`, discount 0, price = |Net Sales / Qty| rounded to 4 dp.
Qty and Net Sales both 0 or blank = no sale; an unreadable date refuses the whole file.

## Approval flow

Orders, wastage, month-end counts, interco and cash pull-out share the same shape: a status column
advances through levels (`pending` → `approved_lvl1` → `approved` and variants), gated per level by a
Spatie permission and the approver's store assignment, and written by that module's own controller.
There is no generic matrix (`WorkflowService` / `ApprovalMatrixService` are dead code). Which levels
exist can be a setting — read the relevant settings service before assuming a two-level flow.

**Wastage stock check.** Both wastage approval levels run `WastageService::approvalStockProblem()`
before writing. `wastage.approval_allow_negative_stock` (`WastageApprovalSettingsService`, `/wastage-settings`,
default **on**) decides what a shortfall does: on, it lands in `negative` and is deducted below zero
(a missing stock row is opened at 0); off, it is a blocking error, as before 2026-10-03. A unit that
does not convert to a stock row always blocks. A shortfall passes only when the approve request carries
`confirm_negative_stock`, which the Show page sends from its "Approve with Negative Stock?" dialog,
so stock that drops after the page loaded is refused again rather than approved silently. The Show
pages get the preview as `negative_stock_items` from `getApprovalStockCheck()`.

**Mass Orders Approval decides an order once.** `MassOrdersApprovalController::approve()` and
`reject()` run `decisionProblem()` under a row lock and refuse unless the order is `pending`, or
`approved` with nothing committed or received: no `receiving_finalized_at`, no receiving row in
`received` / `approved`, status not `partial_committed` / `committed` / `received` / `incomplete` /
`rejected`. `show()` passes the same reason to the page as `decisionProblem`, which then hides Approve
and Reject. Until 2026-10-05 neither action looked at the status, and the page lists every order under
its ALL tab: approving a received order set it back to `approved` (or `committed` for CPO), and on a
CPO order `updateOrCreate(['status' => 'pending'])` found no pending row left and added a second,
date-less row per item that a delivery locked by Final Receive All could never receive. 46 production
orders carried a wrong status from this; `database/queries/repair_mass_orders_reapproved_after_receiving.sql`
puts them back. A CPO order is committed by its approval, so it cannot be approved a second time.

**Mass Orders Approval levels** (2026-10-19). Ordering Template Approval sets
`suppliers.mass_order_approval_levels` (1-3, default 1 = the old single approval) beside the
`is_forapproval_massorders` switch. All level rules live in `MassOrderApprovalLevelService`:

- **The order stays `pending` until its last level approves.** `store_orders.approved_level` counts
  the levels passed (0 = none), so "waiting for Level N" is `pending` + `approved_level = N - 1`.
  Every reader of `pending` (My Actions, workflow guidance, MEC blockers) keeps working unchanged.
  Only the last level sets `approved` / `committed`, `approver_id` and `approval_action_date`; for
  CPO / AO / EO / ALOC only the last level commits and opens receiving.
- **`store_orders.approval_levels` is fixed at the first approval** (`requiredLevels()`: that value,
  else the template's setting while pending, else 1 for orders decided before levels existed), so
  changing a template only affects orders nobody has approved yet. An already `approved` order
  (re-approved or rejected while nothing is committed) is decided at its last level.
- **Each level has its own permission pair.** Level 1 keeps `approve mass order` /
  `reject mass order`; levels 2-3 are `approve|reject mass order level N`. The routes admit any
  level's permission; `approve()` / `reject()` then refuse unless the user holds the permission of
  `decisionLevel()`, under the row lock. One user may approve several levels if their roles hold
  them (no separation-of-duties rule was asked for).
- **History.** Every approve / reject writes `store_order_approvals` (order, level, action, user,
  `acted_at`); the Show page's Approval Levels card is built from it by `steps()`.
- **Pages.** The index adds a "FOR LEVEL N" tab per level while `levelsInUse()` > 1 (template
  settings and in-flight orders); an approver of later levels only lands on their first level's tab.
  The bell's `massOrdersApprovalCount` counts, for an approver, only orders waiting for a level they hold.
  Ordering Template Approval lists the roles holding each level's permission and warns when a level
  in use has none besides admin.
- **A store edit does not reset the progress.** Editing a pending order (Mass Orders edit) keeps
  `approved_level`, as editing an approved order never sent it back to pending either.
- **The last level sets what the store receives.** Inbound Orders needs no commit: it lists `approved`
  orders and receives at `quantity_commited`, which placing the order sets to the ordered quantity.
  So the last level copies each line's approved quantity into `quantity_commited` (without
  `committed_by`: it is not a CS commit, the "TO COMMIT" badge stays, by the user's choice) and into
  the line's unfilled `pending` receiving rows (opened by Inbound Orders before a re-approval). No CS
  figure can be overwritten: a CS commit moves the order to `partial_committed` / `committed`, which
  `decisionProblem()` refuses. Earlier levels leave the committed quantity alone.

**Which templates wait for approval** (2026-10-19). `is_forapproval_massorders` decides it for every
template. CPO was locked on (`Supplier::ALWAYS_FOR_APPROVAL`, removed 2026-12-07: TC wanted its CPO orders
placed approved). AO / EO / ALOC were locked on too until 2026-10-19; switched off now, their orders (and
CPO Orders', `CpoOrderService::processUpload()`) are placed `approved` and go straight to Inbound
Orders at the ordered quantity (they still have no CS commit: `pendingCommitKeys()` and the bell's
`csMassCommitsCount` skip `UNRESTRICTED_TEMPLATES`). Switching any template off is refused while it
has `pending` mass orders, because `forMassOrderApproval()` would drop them from the approval list and
nothing else would ever decide them.

**CS Commit Required** (2026-11-05). Inbound Orders treats `approved` as ready to receive
(`OrderReceivingService::COMMITTED_STATUSES`, the "auto-commit" since 2026-09-18), and until this switch
nothing could change that. `suppliers.cs_commit_required_from` (Ordering Template Approval) is null while
off, and otherwise the moment it was turned on. `StoreOrder::csCommitWait()` is the one definition: a
`mass regular` order still `approved` whose `created_at` is at or after that moment waits. CS's first
committed line moves it to `partial_committed` and releases it, so a partially committed order is listed.

- **Never read the template's switch on its own.** Use `waitsForCsCommit()` / `scopeWaitingForCsCommit()` /
  `scopeNotWaitingForCsCommit()`. Older orders, and orders placed while it was off, are still received
  without a commit. The moment moves only when the switch really changes, because the page sends it with
  every save (changing the levels must not release anything).
- **The status lists stay as they are.** The Inventory Movement Report reads `RECEIVING_STATUSES`, so the
  rule sits on top: `applyCommonFilters()` (list, tab counts, export), `receivingNotCommittedProblem()` in
  `receivingClosedProblem()` and `addUnlistedItem()`, and `ensureReceivingPlaceholders()` (the rows open at
  CS's commit, at its quantity). The order page opens by direct link with a notice and no receiving actions;
  delivery receipts and images can be added, as before the Delivery Date.
- **Month End Count** still blocks on a waiting order (the user's decision), as `orders_waiting_for_cs_commit`
  with no link, split out of `orders_not_yet_received` because the store cannot find the order.
- **Only templates CS commits can have it** (`Supplier::hasCsCommit()`): not `UNRESTRICTED_TEMPLATES`
  or DROPS, which nothing would ever release. The controller refuses them.
- **Left as they were:** the Adoption Rate commit indicator stays Yes, the Inventory Movement Report's
  Committed column still counts a waiting order, and the bell and My Actions offer a receive task only
  from `committed` (true before this switch too, so an `approved` or `partial_committed` order in Inbound
  Orders has no bell count or receive task).

**CPO Orders** (`/cpo-orders`, 2026-10-17). CPO left Mass Orders: `MassOrdersController` drops it from
the template list and the listing, and refuses it in upload / template / available dates / edit /
update (no order moves to or from CPO there). `CpoOrdersController` + `CpoOrderService` run the same
template flow with CPO fixed and three additions:

- **Vendor.** `cpo_vendors` (entity-scoped, audited, never deleted; name unique per entity, address
  required, TIN optional) is picked with `CpoVendorPicker` (server search, 3 characters, exact name
  below that) and added / edited inline over JSON (`cpo-orders.vendors.*`). The order keeps a copy in
  `store_orders.cpo_vendor_id / _name / _tin / _address`, so a vendor edit never rewrites a placed order.
  **Optional at creation since 2026-11-05**: a blank vendor is normal, and the store enters it on
  `/orders-receiving/show` in the Vendor Details card (`OrderReceivingController::updateCpoVendor()`, route
  `orders-receiving.update-cpo-vendor`, `receive orders` + admin or store assignment, CPO orders only; not locked
  by Final Receive All or the Delivery Date). `CpoOrderService::saveVendorDetails()` stores what was typed on the
  order; a name not in `cpo_vendors` is added there, and an existing vendor's own TIN / address are left alone, so
  a store cannot rewrite the list. `CpoVendorPicker` with `allow-new` is the free-text name field, searching
  `orders-receiving.cpo-vendors` because store users do not reach `cpo-orders.vendors.search`. Pages show
  "Not entered yet" with no vendor, including CPO orders placed in Mass Orders before 2026-10-17. No data was
  backfilled.
- **Cost from the receipt.** The template adds a `Cost` column (`MassOrderTemplateExport` writes it when
  `Cost` is among the static headers). Every row with a store quantity needs Item Code (in
  `SupplierItems::forSupplierCode('CPO')`), a Unit that is a catalogue or SAP unit of it, and Cost > 0;
  any problem refuses the file, one `rows.N` error per row (Inertia keeps only the first message of a key).
- **Invoice / receipt, uploaded by the store while receiving** (2026-10-31; until then CPO Orders took
  1-5 files with the Excel file and linked them to every order of the upload). The person placing the
  order does not hold the receipt, so the store uploads it on `/orders-receiving/show`
  (`OrderReceivingController::attachInvoice()`, route `orders-receiving.attach-invoice`, `receive orders`
  + admin or store assignment, CPO orders only): one JPG / PNG / PDF of 5 MB per upload, at most
  `CpoOrderAttachment::MAX_FILES` (5) per order, on the private `local` disk (`cpo-invoices/`,
  `cpo_order_attachments`). Not locked by Final Receive All or the Delivery Date, like images. The files
  open through `cpo-orders.attachments.show` (`view cpo orders`, `view mass order approval` or
  `view approved order`, plus admin or store assignment). CPO Orders and Mass Orders Approval show
  "Not uploaded yet" until then, so approvers decide a new CPO order without it or its vendor.
  `StoreOrder::invoiceFiles()` is what every page, the receiving check and the file limit read: these files
  plus any `image_attachments` row of the order. Before this box existed a CPO order's receipt was uploaded as an
  image, so that image is shown inside the box and counts (2026-11-05). A CPO order no longer offers Upload Image.

Every CPO order is created `pending`. `Supplier::forMassOrderApproval()` / `needsMassOrderApproval()`
always include CPO (approval list, counts, notification, My Actions), and Ordering Template Approval
refuses to switch CPO off. Approval itself is unchanged: CPO approval commits and opens the receiving
rows. Duplicate guard: one non-rejected order per store, date and vendor, a blank vendor counting as one, which
catches the same file uploaded twice; entering a vendor in Inbound Orders runs no such check. The order page reuses
`MassOrders/Show` through `MassOrderService::orderDetails()` with a `cpo` prop.

**Editing a CPO order** (2026-11-06, `cpo-orders.edit` / `update` / `items.search`, permission `edit cpo orders`
plus the CPO template assigned, page `CpoOrders/Edit`). Mass Orders' edit rules, kept in
`CpoOrderService::editProblem()`: status in `massOrderEditableStatuses('CPO')` (pending / approved, so until the last
approval commits it), no receiving started (`withReceivingRecords()`, the same count Mass Orders uses), and before
`massOrderEditDeadline('CPO', created_at)` (no CPO cutoff row exists, so no deadline today; no rule-exception path,
since `mass_order.edit_after_cutoff` needs `edit mass orders`). The list sends `editable` per order from the same
method, so the pencil never shows for an edit the server refuses; the update re-checks it under a row lock.
`CpoOrderService::update()`: a new store must be one of `scheduledStores()` and takes a new order number; a changed
store or date is checked with `MonthEndClosedPeriodService::problem()`; lines are checked as upload rows (catalogue
item, catalogue or SAP unit, qty and cost > 0 at 4 dp, item + unit once; errors under `lines.N.field`); the
per-vendor duplicate guard runs when store, date or vendor change (excluding the order itself). Lines are matched by
id: kept ones updated, new ones created, missing ones deleted one by one (audited); `quantity_approved` and
`quantity_commited` restart at the new quantity, and `approved_level` is left alone, as in Mass Orders. An unchanged
vendor keeps the order's `cpo_vendor_*` copy. The item picker searches `itemOptions()` (catalogue code or name, 3
characters, exact below, 8 per page).

**Receiving: delivery evidence and Zero All.** Recording a quantity on `/orders-receiving/show`
(receive, edit, Add Unlisted Item) needs a delivery receipt and an image
(`OrderReceivingService::deliveryEvidenceProblem()`). On a CPO order (`StoreOrder::isCpo()`) the vendor's
name and address, and its invoice / receipt (`StoreOrder::invoiceFiles()`), replace the image, so a CPO order
placed in Mass Orders before CPO Orders existed needs the vendor too. The page swaps the Image Attachments card
for a required "Upload Invoice / Receipt" card, adds a Vendor Details card above it, and shows a red notice of
what is missing (`cpoInvoice` prop); `cpoHoldsReceiving` drops the red on a finalized order or one with
nothing received, where nothing is being held back. Zero All (`PUT /orders-receiving/zero-all/{id}`,
`zeroUnconfirmedReceipts()`) is the exception, for a delivery that did not arrive: under a row lock it
sets every `pending` / `received` row to quantity 0, remarks `Unserved`, status `received`, stamped
with the receiver and the Manila time, and leaves `approved` rows alone. It posts nothing and does not
lock. Confirm Receive All and Final Receive All then run `postingEvidenceProblem()`: no receipt or
image is asked for while every receiving row of the order is 0, posted or not, and one row above 0
brings the requirement back (an untouched placeholder holds its committed quantity, so it counts).
The page mirrors this with `nothingReceived`.

**Receiving opens on the Delivery Date** (2026-10-06). `OrderReceivingService::receivingOpensOn()`
returns `store_orders.order_date` while it is after today in Manila, and `receivingNotDueProblem()` the
message. `OrderReceivingController::receivingClosedProblem()` (locked, else not due) guards every
item-list action - receive, edit and delete history, Zero All, Confirm and Final Receive All - and
`addUnlistedItem()` checks it in the service. Delivery receipts and images are not guarded. The page
gets `receivingNotDue` (`date`, `weekday`, `days`), hides every receiving button and shows a notice in
Receiving History. Interco Receiving does not apply it: the check is deliberately not inside the
shared `assertReceivingNotFinalized()` / `zeroUnconfirmedReceipts()`.

**Receiving: only Final Receive All posts to stock** (2026-10-06). Until then Confirm Receive All posted
too. Now:

- Saving a line, Add Unlisted Item and Zero All record a quantity (`received`), as before.
- **Confirm Receive All** (`OrderReceivingService::confirmUnpostedReceipts()`) turns every `pending`
  row into `received` at the committed quantity it carries (date, receiver and remark stamped), leaves
  recorded rows as they are and re-evaluates the order status (RECEIVED). No stock, no `approved`, no
  `store_order_items.quantity_received`, no lock: every row stays editable. The page shows the button
  while a `pending` row exists or the order is not yet received / incomplete (`needsConfirmReceive`).
- **Final Receive All** (`OrderReceivingController::postReceiptsToStock()`) posts every `pending` /
  `received` row (`approved`, stock row, batch, `add_quantity` history, line `quantity_received`) and
  locks the delivery. It is the only caller.
- `approved` therefore still means *in stock*, so everything reading it (Inventory Movement Received,
  Delivery Report, Actual Cost / COGS, Adoption Rate delivery logging, the MEC blocker below) follows
  without change: a confirmed delivery counts nowhere until it is finalized. Rows posted by the old
  Confirm Receive All stay posted.
- **Interco Receiving follows the same rule** (`IntercoReceivingController`, 2026-10-06): Zero All
  (`POST interco-receiving/zero-all/{intercoNumber}`, the shared `zeroUnconfirmedReceipts()`), Confirm
  Receive All (shared `confirmUnpostedReceipts()`, no stock) and Final Receive All
  (`POST interco-receiving/final-receive/{intercoNumber}` → `IntercoReceivingService::finalReceive()`),
  which since 2026-10-16 posts per line - see
  [Interco receiving and sender confirmation](#interco-receiving-and-sender-confirmation).
  **A transfer stays `in_transit` until every line is posted**: RECEIVED still means the stock moved, so the
  IN TRANSIT tab, My Actions and the MEC "interco transfer not yet received" blocker keep holding it.
  Evidence is an image only (`evidenceProblem()`), waived while every receipt is 0. Saving a line marks
  it `received`. The actions check the receiving store's assignment and, since 2026-10-16, the route
  permission `receive interco requests` (as Inbound Orders gates its own with `receive orders`).
- **For Final Receive All tab** on `/orders-receiving` (`currentFilter=for_final`,
  `applyForFinalReceiveFilter()`): receiving statuses, `receiving_finalized_at` null, and at least one
  `received` row. It cuts across the status tabs and is not part of the ALL count. Each listed order
  carries `unposted_receipts_count`, which the list shows as a "For Final Receive All" marker.

## Auto-commit and Commit Performance

Asked by the business on 2026-12-21: if CS has not committed by the day before the delivery, the system commits,
and a KPI shows how often CS did it on time. Confirmed answers: cutoff 11:59 PM one day before; **the order must be
approved** (no auto-approve, approvers get a reminder email instead); **CS cannot edit an auto-committed line**; every
template subject to a CS commit.

**The rule** (`AutoCommitService`, one place):

- Per template on Ordering Template Approval (Auto-Commit card, templates with `Supplier::hasCsCommit()`):
  `suppliers.auto_commit_from` (the moment it was turned on, null = off; applies to orders placed since, as
  `cs_commit_required_from` does), `auto_commit_days_before` (0-14), `auto_commit_time` ("H:i", Manila, to the end of the
  minute), `auto_commit_min_hours` (0-72). `Supplier::creating` turns it on for a new template with a CS commit.
- `commitsAt()` = the later of the cutoff and `readyAt()` (last approval, else created) + the minimum hours. An order that
  reached CS with less than that left is **short notice**: committed late, and never counted against CS.
- `runDue()` takes `mass regular` orders `approved` / `partial_committed`, commits the lines with neither `committed_by`
  nor `auto_committed_at` at the `quantity_commited` already on them (the approved quantity), and sets the order
  `committed` with its receiving rows (`ensureReceivingPlaceholders()`). Row lock + status re-check in a transaction. It
  uses query updates on purpose: a page visit may trigger it, and the audit trail must not name that visitor.
- `fixDeadline()` stores `commit_deadline_at` / `commit_short_notice` on the order at its **first** commit, so changing a
  template's cutoff never rewrites past results.
- **Who runs it:** `orders:auto-commit` every 2 minutes in `startup.sh`'s orders-watch loop (also in
  `routes/console.php` for a host with a scheduler); plus the pages themselves (`runDueForPage()` in CS Mass Commits for
  the dates shown and before every CS write, `runDueForList()` in Inbound Orders and the report, once a minute per
  entity), so a host with no background process (the Test site) still holds the cutoff.
- The commit variance email goes out for auto-committed lines too.

**CS Mass Commits**: the grid sends `auto_<brand_code>` per cell (AUTO badge, read-only), `commitCutoffs` lists when the
open orders will be committed. Confirm All now takes only `approved` / `partial_committed` / `committed` orders: it used to
commit pending and rejected ones. A store's edit in Mass Orders no longer stamps `committed_by` on templates with a CS
commit; it made uncommitted lines look committed.

**Commit Performance** (`/reports/commit-performance`, `CommitPerformanceService`): orders placed since
`settings.commit_performance.tracked_from` (set by the migration: earlier orders have no reliable marks), by delivery date,
the user's stores. Result per order, and per team from that team's lines: `on_time`, `partly_auto`, `fully_auto`, `missed`
(cutoff passed with no auto-commit: switch off, or received first), and outside the rate `waiting`, `late_to_cs` (short
notice), `waiting_approval`. Commit Rate = on time / the first four. Teams follow the edit permissions
(`userCanEditCommit()`): CONTROL classification, else finished goods category, else Others. It names a team, never a
person. Lines with `quantity_ordered` 0 (unlisted receipts) are left out. Target: `commit_performance.target.entity_<id>`,
typed on Ordering Template Approval, blank by default. The Adoption Rate's commit indicator is unchanged (always Yes).

**Approval reminder**: see [Integrations.md](Integrations.md#mail).

## Wastage and Month End Count approval levels

Both modules take **0, 1 or 2 approval levels, saved per entity** (2026-12-21; Rachelle asked to switch
approval off for TC only). 2 is the default and what every entity had before. 0 means the store's own
action is the final step and nobody reviews it.

| | Wastage | Month End Count |
|---|---|---|
| Where it is set | `/wastage-settings`, "Required approval levels" (`manage wastage settings`) | `/month-end-schedules` > Configuration > Approval (`manage month end count settings`) |
| Stored | `settings` key `wastage.approval_required_levels.entity_<id>` | `month_end_count_settings.approval_levels` |
| Read with | `WastageApprovalSettingsService::requiredLevels()` / `postsOnSave()` / `level1IsFinal()` | `MonthEndCountSettingsService::approvalLevels()` |
| Shared to pages as | `wastageApprovalConfig` | `mecApprovalConfig` |
| Level 0 | Save Wastage Record posts the record | Submit Count posts the count |
| Level 1 | Level 1 approval is final | Level 1 approval is final |

- **Per entity, with a fallback.** Wastage's levels and Negative Stock on Approval were one bare `settings`
  key shared by every entity. They are now read from `<key>.entity_<id>` and fall back to the bare key
  (then the default), so an entity changes only when someone saves the page while working in it. Never
  write the bare key again.
- **The final state is unchanged.** A wastage record is final as `approved_lvl2` and a count as
  `level2_approved`, whatever number of levels produced it, so every report, the closed dates and the
  email keep reading one status. A wastage record posted with no approval carries
  `wastages.posted_without_approval` and a NULL `approved_level2_by`; a count posted from submit has
  `level1_approved_by` NULL and the submitting user in `level2_approved_by`.
- **One posting path per module.** Wastage: `WastageService::finalizeWastageApproval()`, reached at level 0
  through `postWithoutApproval()`, in the transaction that created the records. Month End Count:
  `MonthEndCountPostingService::post($schedule, $branch, $fromStatus, $userId)`, called by Level 2
  (`FROM_LEVEL2`), by Level 1 when it is final (`FROM_LEVEL1`) and by `submitForApproval()` at level 0
  (`FROM_SUBMIT`). Never post stock for either module any other way.
- **Wastage save at level 0.** The page asks `wastage.stock-check` (JSON) first, before any photo is
  sent: `blocked` refuses the save, `negative` opens "Save with Negative Stock?" and the save then
  carries `confirm_negative_stock`. `WastageController::store()` repeats the check before the Drive
  uploads (`saveStockCheck()` over `draftLines()`, unsaved models) and again inside the transaction, so
  stock that dropped in between refuses the save and stores nothing. The user must be assigned to the
  store (`abortUnlessOwnStore()`).
- **Lowering the levels strands nothing.** A record or count already waiting is finished at the level
  it waits at: Level 1 is final when the entity's levels are 1 **or 0**, and Level 2 still decides what
  already passed Level 1. `show_level1` / `show_level2` in both configs are true while that level is
  required **or something waits there**; the sidebar links, their badges and the guidance panel follow
  them, so an approval page disappears only once it is empty.
- **Amounts on the wastage approval pages** (since 2026-12-21). Both `Show` pages list Cost and Total Cost
  under `view total cost in wastage approval level 1` / `2`, the permission of the lists' Total Cost;
  without it the controller sends `cost` as null. Total Cost is cost x **that level's approved quantity**
  (`useWastageApprovalCost()`), as the wastage approved email counts it, while the lists and the Wastage
  Record page use `wastage_qty`. `wastages.cost` keeps two decimals, so a per-Gm cost is rounded.
- **Not recorded:** `Setting` and `MonthEndCountSetting` are not audited, so who changed a level is not
  kept. Auditing `Setting` would copy the notification mailbox password into `audits`.
- A database that has not run the two migrations yet still reads: a missing `approval_levels` is 2 and a
  missing `posted_without_approval` is false. Only saving a level or posting with no approval needs them.

## Interco receiving and sender confirmation

Since 2026-10-16 (`IntercoReceivingService`):

- **Receiving opens at `approved`.** The sending store's commit (Store Commits) is optional. Interco
  Receiving lists `approved`/`committed`/`in_transit` under IN TRANSIT, and `ensureLines()` gives each
  line its `pending` row at `quantity_commited` (the approved quantity unless restated) on show and
  before every action. The first receiving action (`startReceiving()`: save a line, Zero All, Confirm,
  Final) moves the transfer `in_transit`, and Store Commits only edits `approved` transfers, so the
  sender can restate a quantity until then. A restatement, or a late commit, updates the `pending` row.
- **Final Receive All posts per line.** A line whose receipts sum to `quantity_commited` (to 4 dp) is
  posted (out of the sending store, into the receiving store, rows `approved`). Any other line, short
  or over, Zero All included, becomes `for_confirmation` (`confirmation_requested_at` stamped). Every
  receiving action reads only `pending`/`received` rows, so those rows are frozen for the receiving
  store, and `updateReceiveDateHistory()` refuses them explicitly.
- **The sending store answers** on `/interco/show/{id}` (`senderConfirmation` prop; user assigned to the
  sending store with `receive interco requests`): `POST interco/{id}/received-quantity/confirm` posts
  the rows at the received quantity (`sender_decision = confirmed`), `.../resend` sets them back to
  `received` with `sender_decision = resent` and an optional `sender_remarks` shown to the receiving
  store, which recounts and runs Final Receive All again. `store_order_item_id` absent = every line.
- **Completion:** `finishIfComplete()` stamps `receiving_finalized_at/_by` and RECEIVED only when every
  receipt is `approved` - by Final Receive All or by the sender's last Confirm.
- **Holds:** a `for_confirmation` row holds the sending store's MEC (`interco_confirm`, by `order_date`
  in the count period) and puts `interco_confirm` in its My Actions; the receiving store stays held by
  "not yet received". This is not the dropped "not committed" check.
- **Reports:** Inventory Movement Outbound Interco (and its drill-down) sums posted receipt rows
  (`oird.status = 'approved'`, `quantity_received`) by the sending store, dated by `order_date`, as
  Inbound Interco does. It used to sum `quantity_commited` of every transfer, whatever its status.
- **Pending Interco Transactions** (`interco_pending_qty`, between Variance and Adjustment on the page,
  PDF and Excel): lines of transfers in `PENDING_INTERCO_STATUSES` (approved, committed, in_transit)
  with no posted receipt, dated by `order_date`. Coming in: the line's receipt rows' `quantity_received`
  (`quantity_commited` while it has none); going out: `-quantity_commited`. Information only, at the
  business's request: it is in no balance (not Theoretical SOH, Variance, Final Variance, Supplies Used).
  The drill-down twin is `InventoryMovementDetailService::pendingInterco()`; `kind` = in/out picks the link.

## Wastage item search

`/wastage/create` and `/wastage/edit` search through `WastageController::getAvailableItems()`
(`wastage.items.search`). A term matches SAP items by ItemCode / ItemDescription, one row per unit,
and POS products by `pos_masterfiles_bom.POSCode` / `POSDescription` (`productsMatching()`: a
Sub-Prep, or - since 2026-12-20 - a finished good, any other POS item, only while active; 10 at
most, `more_products` flags the rest). Matched on the BOM, so a product with no recipe is never
offered. **A product is one row, wasted as itself; its ingredients are never listed.** From
2026-10-05 to 2026-11-21 a matched product listed one SAP row per ingredient under an "Ingredients
of" heading with an "Add all" button (searching "oat" listed the ingredients of every Oat drink);
that code (`recipeIngredientRows()`, `items-selected`, `recipe_qty`) is gone, and from 2026-11-22
to 2026-12-19 a finished good was not listed at all. The ten products' BOMs and SAP rows are read
in one go (`SubPrepRecipe::forItems()`), not per product.

`ItemAutoComplete.vue` (shared with Interco, whose rows never carry `product`) lists a product under
its heading, worded by `product.type` (Sub-Prep / Finished Good); a POS row is `pos_masterfile_id`
set. **A row with stock <= 0 is listed but cannot be picked** (`canPick()`), unless
the search answered `allow_out_of_stock: true`: Wastage Settings' "Out-of-Stock Items on Create",
**set per entity** (`settings` key `wastage.create_allow_out_of_stock.entity_<id>`, default off,
`WastageApprovalSettingsService::allowsOutOfStockItems()`). Then the row reads "Can still be added",
and a Sub-Prep whose raw material is out is not blocked (`stock_note` names it; other block reasons
stay). Interco never gets the flag. The block is in the search box only: `store` / `update` do not
check stock, which is still checked at approval (`approvalStockProblem()`), so an out-of-stock line
needs Negative Stock on Approval on to be approved. The search row on both pages is always stacked
- their scoped `.grid-cols-1` rule outranks `md:grid-cols-12` - so do not add a `col-span` child to it.

## No Wastage for the Day

A store states it had no wastage on a date, so accounting can tell that from a record not yet made
(2026-11-22, TC's request). `no_wastage_days` holds one row per store + date (unique), with
`declared_by/_at`; `NoWastageDayService` owns the rules and `NoWastageDayController` the four routes
(`wastage.no-wastage.store`, `.unmark`, `.status`, `.edit`, all behind `create wastage record`, store must be assigned).

- **Refused** (`problem()`): a future date, a date closed by a final MEC approval
  (`MonthEndClosedPeriodService::problem()`), a store that has a non-cancelled wastage record dated
  that day, or a day already marked.
- **A marked day takes no wastage record** (user rule, 2026-11-22): the mark is saved at once, so
  `recordProblem()` refuses a record for that store + date in `WastageRequest` and in both create
  paths of `WastageService`. Create Wastage Record locks Search Items, Add Items and Save while marked.
- **Unmark, never delete.** A mistaken mark is undone with Unmark (`wastage.no-wastage.unmark`,
  `unmarkProblem()`: must be marked, date not closed), which sets `withdrawn_at/_by`; items can then be
  recorded. Marking again later reuses the row. Lists read `NoWastageDay::standing()`.
- **Where it shows.** Create Wastage Record: the button under Wastage Date (disabled while the cart has
  items), or a green "Marked No Wastage for this day" with Unmark. Wastage Records: the "No Wastage Days" tab, whose
  Edit opens `wastage.no-wastage.edit` (Unmark, then "Record wastage for this day" = Create with `?store_branch_id=&wastage_date=`)
  (`?tab=no_wastage`, filters `no_wastage_store` / `no_wastage_date`, page name `no_wastage_page`),
  the user's assigned stores only. Nothing else (reports, MEC, notifications) reads it yet.

## Sub-Prep wastage

A POS item whose Category is `Sub-Prep` (`POSMasterfile::isSubPrep()`, case-insensitive) is wasted
**as itself** (2026-10-05). It is not a SAP item and holds no stock, so three places read its BOM
through `App\Support\SubPrepRecipe::ingredients()` — one entry per raw material + BOM unit, with the
stock row and factor from `ItemStockUnit`. **The BOM Qty is per one unit of the POS item, exactly as
a sale reads it** (`StoreTransactionReceiptProcessor`): 5 ml wasted x 100 Gm BOM Qty = 500 Gm.

- **The line.** `wastages.pos_masterfile_id` is set and `sap_masterfile_id` is NULL
  (`WastageRequest` allows one or the other, and only an active Sub-Prep with a UOM). Quantity is in
  `pos_masterfiles.UOM`; `cost` is `SubPrepRecipe::unitCost()` - the Supplier Items cost under the
  POS Code and that UOM (`SupplierUnitCost::find()`, so another priced unit converts through SAP;
  0 when unpriced; **not the SRP**, as it was for a few hours on 2026-10-05) - set by `WastageService`
  whatever the form sent (an existing line keeps the cost it was filed at). Pages still read `sap_masterfile` in their payloads:
  `Wastage::lineItem()` fills it with the POS item under the same keys (`sub_prep: true`).
- **Search.** A Sub-Prep group is the Sub-Prep row alone (`sub_prep`, `pos_masterfile_id`,
  `cost_per_quantity` = that Supplier Items cost); its raw materials are not listed. Its `stock` is how many units its raw materials cover (the minimum of
  on-hand / BOM Qty), and `blocked_reason` says why it cannot be added: inactive, no UOM, a BOM unit
  that does not convert, or a raw material at stock <= 0 (named in the reason; only noted in
  `stock_note` while the entity allows out-of-stock items). A raw material is wasted on its own by
  searching it directly.
- **Approval.** `WastageService::buildFinalApprovalDeductions()` turns a Sub-Prep line into deductions
  on each raw material's stock row (quantity x BOM Qty x factor; ledger cost = BOM Qty x BOM Unit
  Cost), so the negative-stock check and confirmation work per raw material. No BOM, or a unit that
  does not convert, is a blocking error. `Scrap` deducts nothing, as for a SAP line.
- **Dated by Wastage Date** (since 2026-12-21, every entity). The Inventory Movement Report, its popup and
  item filter, the reports reading the same service and the Month End Count's wastage blockers all date a
  wastage with `InventoryMovementService::wastageDate($table)`: `wastage_date`, else (records before
  2026-09-15) the `created_at` day. They went by `created_at`, so TC's November wastage encoded on Dec 19-20
  was 0 on the November report. Frozen lines are dated through their `wastages` row, never their
  `business_date`, which lines before that day took from `created_at`. The Wastage Report (filters, months,
  order, export), the wastage list's `date_range` and the pages' Wastage Date column follow it as well, with the
  encoding time shown beside it; `Wastage::wastageDay()` gives the same day in PHP.
  **Not moved, on purpose:** a wastage's stock history row keeps the approval day as `transaction_date`. A count
  resets stock on the day of its final approval, so a wastage approved after it but dated before it would sit in
  front of a count that never included it (25 stores have such records). The bell counts what was *encoded* this
  month: by Wastage Date, a late-encoded record would never reach the approver's badge.
- **Wastage Record's Export to Excel is its list** (it never worked before 2026-12-21). The page and
  `WastageController::export()` read the same `listFilters()` and `WastageService::listedLines()`; a search that
  matches one item exports the whole record. The two cost columns are dropped without `view cost wastage record`,
  the permission that shows costs on the page.
- **A wastage line's unit is its SAP row's `AltUOM`**, the unit the store picked and approval deducts by; `BaseUOM`
  is only what it converts to. The Wastage Report printed `BaseUOM` until 2026-12-21 (2 PACK(100) read 2 PC).
- **Reports.** `InventoryMovementService` step 3.5 adds approved Sub-Prep wastage to `wastage` per
  `(bom.ItemCode, bom.BOMUOM)`, and `InventoryMovementReportController::applyMovementFilter()` lists
  a raw material whose only movement is one. Each row also carries `wastage_sub_preps` (code,
  description, uom, wasted_qty, quantity in the display unit) - the part of `wastage_qty` that is a
  Sub-Prep - which the Excel export shows as a shaded cell with a note. **The page and the PDF show only
  the total** (the lines under Wastage Qty were removed 2026-12-21 at the business's request; the popup
  names each wasted product, so do not add them back). The Qty / Cost Variance report and the MEC template's
  Current SOH follow, since they read the same service. The Wastage Report and both wastage exports
  show the line by its POS code, name and UOM (`leftJoin pos_masterfiles`, grouped by both ids).

Approval reads the BOM as it is at that moment and freezes what it used (next section), so editing a
BOM afterwards no longer changes the wastage's figures in the report.

## Finished good wastage

Since 2026-12-20 (Rachelle: "pati yung mga Finish Goods avail sya sa wastage choices ... magbbreakdown
sya into raw mats pagdating sa inventory movement") any other POS item with a BOM - a drink, a dish -
is wasted as itself too, through the same line and the same code as a Sub-Prep. What differs:

- **Which.** Active, with a BOM line of a non-zero BOM Qty (`WastageRequest::posItemRules()`, which
  now asks a BOM of a Sub-Prep too). An inactive finished good is not even listed; an inactive
  Sub-Prep still is, blocked, so its row can say why.
- **Unit.** No finished good has a `pos_masterfiles.UOM` on the live lists, so the line is filed by
  the `Order` (`POSMasterfile::wastageUnit()` / `wastageUnitOf()`, `ORDER_UNIT`): 1 = one order as
  the BOM is written. One that has a UOM is filed in it. Never `UOM` raw for a wastage line.
- **Cost** (confirmed by the business): the total cost of its BOM, `SubPrepRecipe::unitCost()` =
  the sum of `ingredients()[].cost`. A BOM line costs its **Total Cost**; BOM Qty x Unit Cost only
  where the total is blank. Nono's BOMs give the Unit Cost per recipe unit (0.10 per GRAM of milk)
  beside a BOM Qty in the BOM unit (0.15 LIT, Total Cost 15.56), so the product of the two is
  centavos; TC's lines have Total Cost = BOM Qty x Unit Cost on every line. The same `cost` is the
  stock movement's cost at approval, for a Sub-Prep as well.
- **A prep mix on the BOM** (a drink naming SP-0001) is not deducted from the mix's SAP rows:
  `SubPrepRecipe` replaces the line with the mix's raw materials (`SubPrepBreakdown::breakDown()`, as
  a sale posts them), and each entry keeps `sub_prep_code` / `sub_prep_description`, which the frozen
  `bom_consumptions` lines carry. A mix in a unit its SAP rows do not convert blocks the row and the
  approval. A Sub-Prep whose own BOM names another mix follows the same rule.
- **Search row.** `sub_prep` false, `pos_item_type` "Finished Good", `stock` = orders the raw
  materials cover, added up per stock row (a raw material may be on the BOM directly and again
  inside a mix).
- **Words.** `POSMasterfile::wastageType()` / `wastageTypeOf()` / `wastageTypeSql()` give "Sub-Prep"
  or "Finished Good" to the search heading, the cart badge, `lineItem()['pos_item_type']`, the
  report's `wastage_sub_preps[].type` (Excel note) and the popup's line. The
  payload key stays `wastage_sub_preps`.

Everything else is the Sub-Prep section above: approval, negative stock, Scrap, freezing, reports.

## Sub-Prep breakdown

"Not a SAP item" stopped being true for TC (2026-11-23, Rachelle: "dapat walang lalabas na subprep mix sa
inventory movement"). TC lists its mixes on the SAP Masterlist and its MEC template (SP-0001 Matcha Prep
Mix: `430 Gm = 1 Batch` beside Gm/Gm, Item Type SUB-PREP) so stores count them, and drink BOMs name them.
Those quantities landed on the mix's own code, and the report listed the mix with its own Beg Bal / Sales /
Actual MEC, while its raw materials missed them. Wasting the POS Sub-Prep was the only path ever broken down.

- **One rule, `App\Support\SubPrepBreakdown`.** A Sub-Prep is a POS item of Category SUB-PREP **with BOM
  lines**, per entity (one without a BOM stays an item of its own). `breakDown(entity, code, unit, qty)`
  converts the quantity into the POS UOM (`posUnitsPer()`: 1 for that unit or blank, else through the mix's
  own SAP rows via `ItemStockUnit`; null when they do not link), multiplies by each BOM line, follows a
  mix inside a mix (5 levels), and tags each line with the outer Sub-Prep.
- **Sales posting.** `StoreTransactionReceiptProcessor` posts a BOM line naming a Sub-Prep as its raw
  materials (stock movements on their rows, remarks "via Sub-Prep SP-0001"); `bom_consumptions` lines keep
  `sub_prep_code` / `sub_prep_description`. A unit that does not convert skips the receipt. Sales posted
  before 2026-11-23 keep their stock movements on the mix.
- **Report.** `InventoryMovementService::breakDownSubPreps()` runs on every metric's rows after the queries:
  a row under a Sub-Prep code (MEC count, old frozen sale line, wastage against its SAP row, an order) becomes
  raw-material rows; an unconvertible unit is kept as `"<UNIT> of <code>"` so it lands in `unconverted_units`.
  `sub_prep_parts[metric]` (code, description, quantity in the display unit) also takes frozen sale lines
  that carry `sub_prep_code`; the page shows them as "Sub-Prep" lines under Beg Bal, Sales, Wastage and
  Actual MEC. A Sub-Prep code is never output. The item filter always adds the entity's Sub-Prep codes.
- **Popup.** `InventoryMovementDetailService::withSubPreps()` unions each Sub-Prep that holds the item and has
  lines for the metric, its source query wrapped with a `CASE` on the unit (factor x BOM Qty), `via` naming it.
- **Item list.** `InventoryMovementReportController::reportItems()` (page and both exports) leaves Sub-Prep
  codes out and lists the raw materials of a Sub-Prep that moved (`applyMovementFilter(..., $alsoItems)`).
- **Qty / Cost Variance.** `MonthEndStockVariance::rows()` drops counted Sub-Prep rows; their count is in the
  raw materials' Actual. A raw material counted only inside a mix gets no row (the drill-down is by count line id).
- **Wastage search.** The mix's SAP rows are not offered; the Sub-Prep row is.
- **Counted mixes: only raw materials counted with them.** Making a mix posts nothing, so an uncounted raw
  material's book already holds what is inside the mix. A mix count therefore adds only to raw materials
  counted in the same count. `MECApproval2Controller::approveLevel2()` (both Level 2 routes go through it)
  skips the mix's own count movement and calls `App\Services\SubPrepCountStock`. `plan()` lists the in-mix
  quantity per counted raw stock row and the mix rows; `post()` runs after the counts and adds the in-mix part
  as a separate `add` movement (`||SUBPREP_REF::<schedule>,<branch>`), then sets each mix row to 0. The remark
  avoids "month end" / "MEC", so `MonthEndHistoryRepair` / `stock:repair-month-end` (which rebuild a count
  movement from the item's own lines) treat it as an ordinary later movement and keep it. The report applies the
  same rule to Beg Bal / Actual MEC (`breakDownSubPreps()`), as does the popup's beg_bal.
- **Counts approved before 2026-11-23:** `php artisan stock:break-down-sub-preps` (dry run; `--apply`). Per store it
  reads the latest final-approved count of its mixes, runs the same plan dated on the approval day, and skips a
  store already marked with `SUBPREP_REF::` or whose mix row has moved since. On prod (dry run, 2026-11-23) it was
  Glorietta 1's October count (schedule 82): +41.144 Gm 751A2H, +1,172.615 Gm 545A2A, +198.7 Gm 802A2C,
  +1,218.25 Gm 304A2A, and SP-0001..SP-0004 to 0.
- **Prod data (2026-11-23):** no product BOM names a Sub-Prep and no sale ever posted to one; the mixes reached
  stock only through that Level 2 approval. Counts and old sales are broken down with today's Sub-Prep BOM.

## Frozen BOM consumption and the BOM change history

Since 2026-11-11 a sale and an approved POS item wastage (a Sub-Prep, or since 2026-12-20 a
finished good) keep the ingredients they used.

- **Frozen lines.** `bom_consumptions` holds one row per ingredient line used: `source_type` `sale`
  (with `store_transaction_id` / `store_transaction_item_id`) or `wastage` (`wastage_id`), the POS
  code and description *as they were*, the BOM line, `item_code` + `bom_uom`, `bom_qty`, `units`,
  `qty` = BOM Qty x units (signed as the report sums it), and the stock row, stock quantity, unit
  cost and movement it went with. `App\Support\BomConsumptions` writes them:
  `StoreTransactionReceiptProcessor` beside each stock movement (POS sync, Excel, manual create and
  corrections all go through it), `WastageService::finalizeWastageApproval()` per Sub-Prep line
  (`recordSubPrepWastage()`, Scrap included, because the report counts it).
- **`bom_frozen_at`** on `store_transactions` and `wastages` marks a frozen source - set even with no
  lines (a non-inventory product), so a BOM added to that product later cannot reach back.
- **Reports read the lines.** `InventoryMovementService` (Sales; Sub-Prep part of Wastage), its twin
  `InventoryMovementDetailService`, and `InventoryMovementReportController::applyMovementFilter()` sum
  `frozenConsumption()` (`superseded_at IS NULL`) and fall back to today's BOM **only** for sales and
  wastages with `bom_frozen_at` NULL (`notFrozen()`). The Qty / Cost Variance report and the MEC
  template follow, since they read the same service. **`OrderCalculatorService` PMIX stays on today's
  BOM on purpose**: it forecasts the next order.
- **Corrections** (`SalesPostingCorrection`) mark the sale's current lines `superseded_at` +
  `superseded_by_correction_id` and move the replacement's lines onto the original sale id, as they
  move its items. Nothing is deleted.
- **Backfill.** `php artisan bom:freeze-history` (dry run; `--apply`; `--branch=`; `--output=` CSV of
  the Sales figure per store, month, item and unit at today's BOM vs frozen) freezes every sale and
  approved Sub-Prep wastage still open. A sale with a `sales_postings` row is frozen from its posting
  snapshot - what was really deducted (the remark "CODE: BOM qty uom" gives the BOM unit; an
  unreadable one keeps the stock row's unit); an older sale and a wastage at the BOM of that day
  (`origin` `current_bom`). It also copies the `audits` rows of BOM lines and POS items made before
  the history's first own change into the history (`audit_log`). Running it again adds nothing.

**BOM change history** (`pos_recipe_changes`, page `/pos-bom-list/history`, permission
`view POSMasterfile BOM list`): one row per BOM line or POS item created, changed or deleted, with
who, when, only the fields that changed (old and new, normalised: `170.0000000` = `170`, blank =
null), and the source - `form`, `import` (+ file name), `allowed_repeat` (+ file) or `audit_log`.
Every write path calls `App\Support\PosRecipeHistory`: the BOM import's `write()` (raw `DB::table`,
which the auditing package never sees), the BOM and POS Masterfile forms (create, edit, delete) and
the POS Masterfile import. An import or edit that changes nothing records nothing. A POS Code edit is
allowed and recorded (user's decision, 2026-11-11). Entity-scoped like the lines (a row with no entity
shows everywhere). Changed By is an autocomplete over the users who made a change (3 characters, or
an exact short name). Entry points: BOM List's Change History button and the POS Masterfile page's
History button (filtered to its POS Code). Export is one row per changed field, sent `no-store`.

## Inventory Movement Report drill-down

Ten columns of `/reports/inventory-movement` are clickable (2026-10-05): Ordered, Committed,
Received, Beg Bal Qty, Sales Qty, Wastage Qty, Supplies Used, Inbound and Outbound Interco, and
(2026-10-16) Pending Interco Transactions. The page
calls `reports.inventory-movement.details` (branch, dates, `sap_code`, `metric`, `page`), which only
answers for a store the user is assigned to.

`InventoryMovementDetailService::source()` returns, per metric, one row per source line with the
same joins and filters as the grouped query in `InventoryMovementService`, as `tx_date, ref_no,
ref_id, d1, d2, unit, qty`. The service pages it (25), sums it per unit and converts with the
report's own `itemUnits()`, so `total` equals the cell. Sales and the Sub-Prep part of Wastage read
the frozen `bom_consumptions` lines (POS code as it was at posting), plus today's BOM for anything not
frozen yet - see the section above. Wastage is a `UNION ALL` of the item's own lines and the Sub-Prep
lines. Supplies Used has no source: its popup is the
calculation (`calculation`) with the current count as its one reference.

Ref No. links (`url()`): an order opens where it was placed - `mass-orders.show` by order number,
`dts-mass-orders.show` by `batch_reference` for a DTS variant, `store-orders.show` otherwise (that
module is unused: every live order is a mass variant); Received `orders-receiving.show`; Sales
`store-transactions.show`; Wastage `wastage.show.by-number`; Beg Bal / Supplies
`month-end-count-approvals.show`; Interco in `interco-receiving.show` (by interco number), out
`interco.show` (by order id). Each target keeps its own permission.

**Export Excel in the popup** (2026-10-05): `reports.inventory-movement.details.export-excel` takes the
popup's own parameters through the same `detailRequest()` check and calls `details()` with
`$perPage = null`, so the file is every line of the figure, not the page showing.
`InventoryMovementDetailExport` writes the popup's columns with dates and quantities as real values,
each Ref No. as a hyperlink, the total row, the notes and - for Supplies Used - the calculation. Its
column and date headings come from `InventoryMovementDetailService::LABELS`, a copy of `detailColumns`
in the page: a renamed column must be changed in both.

## Inventory Movement Report adjustment

The last two columns of `/reports/inventory-movement` (2026-10-06) are **Adjustment** and **Final
Variance**: a signed quantity entered against an item's Variance with a required reason, and
`Final Variance = Variance + Adjustment`. It explains the variance on this report only - it posts
**no stock**; a stock correction is still an SOH adjustment.

- **Storage:** `inventory_movement_adjustments` (`InventoryMovementAdjustment`, entity-scoped, audited):
  one row per `store_branch_id` + `item_code` + `year` + `month`, with `quantity` (in the report's
  display unit, `uom` kept beside it), `reason` (500) and `adjusted_by`.
- **Which month:** the To Date's (`InventoryMovementAdjustmentService::period()`), the same rule
  `InventoryMovementService` picks the Actual MEC count by. The page's default dates run from the 1st
  to today, so a key on the exact dates would lose the adjustment the next day.
- **Reading:** `InventoryMovementAdjustmentService::apply()` adds `adjustment_qty`, `adjustment_reason`,
  `adjustment_by`, `adjustment_at` and `final_variance_qty` to each row in the controller's
  `getMovementData()`, so the page, its sort, the PDF and the Excel export share them.
  `InventoryMovementService` itself is untouched: the MEC template and the Qty / Cost Variance report
  read it directly and do not see adjustments.
- **Saving:** `POST reports.inventory-movement.adjustment.save` (`branch_id`, `date_to`, `sap_code`,
  `quantity`, `reason`) behind `adjust inventory movement variance`, for a store the user is assigned
  to. `updateOrCreate` replaces the month's row; nothing is deleted - a 0 with a reason takes one back.
  The page posts with axios and overlays the answer on the row instead of reloading the report.
- **Exports:** Excel columns S `Adjustment`, T `Final Variance`, U `Adjustment Reason` (fixed width,
  wrapped, taken back from `ShouldAutoSize` in `AfterSheet`); the PDF prints the reason under the figure.

## Inventory Class of an Item Type

`sap_item_types.inventory_class` (2026-11-04) is `INVENTORIABLE` or `NON-INVENTORIABLE`, set per type on
`/sapitems-list/types` (`SapItemType::INVENTORY_CLASSES`). It decides which list the Inventory Movement
and Qty / Cost Variance reports show the type's items on; each report lists one class, INVENTORIABLE
unless `inventory_class` says otherwise.

- **Where it filters:** only in the two report controllers, through `SapItemTypeService::byItemCode()`
  (ItemCode => type name + class, for the active entity) and `inReport()`. `InventoryMovementService` and
  `MonthEndStockVariance` are untouched, so the MEC template's Current SOH still reads every item.
- **No Item Type = INVENTORIABLE.** Only a type marked otherwise takes an item off that list. Most item
  codes have no type (583 of 5,547 active codes on local `daviddb`, 2026-11-04), and a whole entity can have
  none, so requiring one would empty the report. The two lists together are therefore every item.
- **Item Type column and `filter_item_type`:** a part-of-the-name match, inside the class selected. It is a
  text filter, not a dropdown: the types are a table, and the pick-list rule keeps those out of dropdowns.
  The column is the Item Type and not the Supplier Items category on purpose: category is free text per
  supplier row, differs by entity, and an ItemCode can carry several, while a report row is one ItemCode.
- **Inventory Class is not Supplies Used.** `InventoryMovementService::SUPPLIES_ITEM_TYPES` still names
  OPERATING and CLEANING SUPPLIES, whatever their class. A type under another name (JANITORIAL SUPPLIES) gets
  no Supplies Used, so its usage shows as Variance.
- **Exports:** both follow the filters. The Inventory Movement PDF and Excel print the class in their heading;
  the Qty / Cost Variance sheet has no heading block, so its file name carries it.
- **Count in Report Totals** (`sap_item_types.counts_in_totals`, default yes) is separate from the class. The stores
  want SMALLWARES and CAPEX on the INVENTORIABLE list, and Finance wants totals without them, so those types are
  INVENTORIABLE with this set to No. `SapItemTypeService::inTotals()` puts `in_totals` on each Qty / Cost Variance row;
  the page's three cards skip the false ones, a line under them names what was left out and how much, each such row says
  Not in totals, and the export's last column (Counted in Totals) lets a filter on Yes match the cards. An item with no
  Item Type counts. The Inventory Movement Report has no money totals, so it does not read this.

## Report numbers

The seven reports (Qty / Cost Variance, Inventory Movement, PMIX, Wastage, Delivery, Actual Cost /
COGS, Interco) print every quantity, amount and percentage with **four decimals whatever the value**
(2026-10-05), so a page matches its exports.

- **Pages** import `formatReportNumber` / `formatReportCurrency` / `formatReportPercent` /
  `formatReportCount` from `resources/js/lib/reportNumbers.js` (their local `formatNumber` etc. are
  aliases of these). Counts of records, items and ranks use `formatReportCount` and stay whole.
- **Excel exports** keep cells numeric and apply `App\Support\ReportNumber::EXCEL` /
  `EXCEL_PESO` / `EXCEL_PERCENT`. Each has `WithStrictNullComparison`: without it maatwebsite/excel
  writes 0 as an empty cell. `WastageReportExport` inserts its two title rows **before** working out
  any row number - doing it after left the first two lines unformatted.
- **PDF** (Inventory Movement only) and notes use `ReportNumber::format()`.

## SOH adjustment

`/soh-adjustment` (`SOHAdjustmentController` + `SohAdjustmentService`, rebuilt 2026-10-05; the page
had only ever read uploads through a `product` relation that no longer exists, so it showed an
empty list and its search threw).

- **Items tab.** The store's SAP items, one row per item + unit as Stock Management lists them,
  each with its SOH in that unit (`balances()`: the same sum as `MonthEndStockAdjustment::balance()`).
  "Adjust" posts the **new SOH** in the row's unit.
- **Filing.** The service stores the *difference* (new - current), converted to the item's stock
  unit, as a `product_inventory_stock_managers` row on the stock row: action `soh_adjustment`,
  signed quantity, `is_stock_adjustment_approved = false`. No balance counts that action, so nothing
  changes yet. One may wait per stock row and store; an unchanged SOH is refused. Remarks carry the
  reason, the typed SOH and who requested (`... | requested by Name`).
- **Approving** (`approve soh adjustment`, created 2026-10-05) rewrites that same row to `add` or
  `out` with the absolute quantity, dated today, and calls `MonthEndStockAdjustment::refreshCache()`.
  **Rejecting** sets the action to `soh_adjustment_rejected` and keeps the row. Nothing is deleted.
- **Upload.** Stock Management's "SOH Update" (`UpdateStockManagementSOH`) goes through the same
  service with a variance per row; the ID must be the SAP row of the Item Code beside it, since old
  files carry ids of `product_inventories` (an empty, dead table). `StockMangementSOHExport` writes
  the file from the SAP Masterlist.

## Business-rule exceptions

For a store that cannot meet a business rule or deadline. `RuleExceptionService` +
`RuleExceptionController` (`/rule-exceptions`), rules in `config/rule_exceptions.php`, one evaluator
per rule in `app/Http/Services/RuleExceptions/`.

| Family | Rules | Effect of approval |
|---|---|---|
| **unlock** — the server blocks the action | `mec.upload_window`, `mass_order.late_order`, `mass_order.edit_after_cutoff`, `dts_mass_order.late_order`, `dts_mass_order.edit_locked` | a **one-time grant**, valid until a time the approver sets, consumed by the action |
| **excuse** — nothing is blocked, the item is scored late | `receiving.late_logging`, `sales.late_upload`, `wastage.late_upload` | the Adoption Rate row shows `Excused` + reason |

Excuses exist only for rows the Adoption Rate report holds, and it holds go-live stores only (from
their go-live week); a row of a store that is not live is refused as "not in the report".
`sales.late_upload` is dormant: a live store's sales day is always scored `Yes` (sales post
automatically from the POS), so there is nothing to excuse.
`receiving.late_logging` can no longer be requested from the UI: the "Request excuse" link on the
Order Receiving tab (then "Delivery Logging Timeliness") was removed on 2026-10-01. The rule stays on the server so excuses
approved before then still show as `Excused`.

An ordering template with **no `orders_cutoff` row** is unrestricted: `OrderingCutoffService` opens
tomorrow + 59 days for both mass orders and DTS (CPO stays fully unrestricted). Mass orders also
accept today and the past `MASS_ORDER_BACKDATE_DAYS` (60) days — a temporary allowance added 2026-09-24;
set it to 0 to restore tomorrow-only. The Mass Orders create
dialog no longer offers the *late order* request link (removed 2026-09-22); the rule and its grants remain.

Flow: blocked screen → *Request exception* dialog (asks `/rule-exceptions/eligibility` first) →
`pending` → module approver approves/rejects in the queue → unlock: action succeeds once and the grant
becomes `consumed`; unused grants become `expired` (`rule-exceptions:expire`, every 15 min).

Controls, all enforced in the service rather than the UI:

- Requester holds the rule's performer permission; approver holds the module's **existing** approver
  permission (DTS uses `approve mass order`). Both must be assigned to the store; the approver is
  never the requester.
- A request is refused unless the evaluator confirms the action is **currently blocked** (or the row
  is really `No`, filed within 7 days). Only time rules are waivable — status, permission, store
  scope, delivery schedule, booked DTS dates, received DTS batches and past delivery dates are not.
- One open (pending/approved) request per `rule_key` + `subject_key`: service check plus a SQL Server
  filtered unique index.
- Validity is capped by the rule (`max_validity_hours`) and by the subject (the delivery day's start).
- Consumption locks the grant row inside the protected transaction, so a failed action leaves the
  grant unused and a second use fails. `consume()` throws if called outside a transaction.
- Every transition writes one append-only `rule_exception_request_actions` row (IP, user agent,
  snapshot); the model throws on update/delete. Evidence files live on the private `local` disk.

Where each unlock is consumed: `MassOrdersController@uploadMassOrder` (per store, via the
`processMassOrderUpload` callback — ungranted stores are skipped), `MassOrdersController@update`,
`DTSMassOrdersController@store` / `@update`, `MonthEndCountController@upload` (import + consume in one
transaction). The legacy admin MEC reopen still works alongside.

Excuses are overlaid in `AdoptionRateTrackingService::applyExcuses()`. `Excused` is neither Yes nor
No, so every Yes/No adoption denominator skips it, but `SuccessRateService` still counts it as a
transaction and `WorkflowGuidanceService::reportMetrics()` ignores it.

## Month End Count template: Current SOH

**Switched off since 2026-11-06** (business request, "for now"): `config('month_end_count.template_current_soh')`
(env `MEC_TEMPLATE_CURRENT_SOH`, default false) leaves the column out of the template, skips the Theoretical SOH
computation, and hides the page's Current SOH note; the download blockers still apply. The upload reads columns
by heading, so templates with and without it both upload; without it `month_end_count_items.current_soh` is stored
0 (NOT NULL, default 0), which Review and the Level 1 / Level 2 pages show. Set the env to true to restore all of it.

The downloaded template's **Current SOH** is the Inventory Movement Report's **Theoretical SOH**
over the period of the count: previous month's count + approved receipts +
interco in − sales − level 2 wastage − interco out. Both call `InventoryMovementService::movementData()`,
so they cannot drift apart. The value is per ItemCode in the SAP base unit, restated in each template
line's Bulk UOM through the report's own unit sizes (`InventoryMovementService::itemUnits()`, i.e.
`ItemStockUnit::sapBaseFactors()`, not the stock-unit `factors()`); a line with no SAP item or no
conversion shows 0.

**The period is per branch, not the calendar month** (`MonthEndCountReadinessService::periods()`): it
is the period of the count the branch takes next - the last scheduled count while the branch has not
submitted it (rejected rows do not count), else the next one on the schedule. A count is taken after
its month ends (September's on October 1); "1st of this month → today" then covered an empty October
and every Current SOH came out 0 (fixed 2026-10-01).

**A count's period ends on its MEC Scheduled Date, not today** (`countPeriod()`, 2026-10-05): the 1st
of the month counted through `MonthEndStockVariance::periodFor()`'s end (the scheduled date, kept
inside the month counted), cut at today only while that date is still ahead. It is the same period
the Qty / Cost Variance report and the closed dates use. Until then it ran through today, so on Oct 5
a store's October orders (not yet delivered, or awaiting approval) withheld its September template and
upload, and October movements leaked into September's Current SOH.

**Zeros need `WithStrictNullComparison`.** maatwebsite/excel writes `0` as an empty cell without it
(`0 == null`), which is why those zeros looked like a missing column. With it, `''` is written too, so
`MonthEndCountDownloadExport::collection()` turns `''` into `null` to keep the fillable cells empty.

The download is **withheld** while the store has open work in that period
(`MonthEndCountReadinessService::blockersForPeriods()`): orders not RECEIVED (approval or receiving
open - there is no "awaiting commit" blocker, since an approved order is received directly and so just
counts as not yet received), a RECEIVED order with a recorded quantity not posted yet (see below), an incoming interco
transfer not received, wastage below level 2, and the previous month's count not level 2 approved.
`/month-end-count` lists them per branch with links; the server refuses too. Sales have
no approval step (`StoreTransactionApprovalController` queries a dropped `is_approved` column).
Two checks were dropped on 2026-10-01 at the user's request and must not come back: an interco
transfer the store sends but has not committed, and unapproved SOH adjustments. A different one was
added on 2026-10-16: the sending store is held while an interco line it sent waits for its
confirmation of a short or over receipt (`interco_confirm`).

**Receiving has no approval step, so there is no "receipt awaiting approval" blocker** (2026-10-05).
A receipt row (`ordered_item_receive_dates.status`) goes `pending` (worksheet placeholder, TO RECEIVE)
→ `received` (a quantity recorded or confirmed) → `approved`, and `approved` only means *posted to
stock* by the store's own Final Receive All (until 2026-10-06 also by Confirm Receive All);
`/receiving-approvals` is a legacy page outside the process. The blocker is a RECEIVED order, not
finalized, with an **item** that has a `received` row whose quantity is not 0 and no `approved` row at
all - every delivery the store confirmed and has not finalized yet. It leaves out what the store cannot
post, what moves no stock and what is already in stock: a delivery locked by Final Receive All, a zero
(Unserved) line, a `pending` row on a RECEIVED order, and any row beside a posted receipt of the same
item (a leftover, e.g. from the Mass Orders re-approval bug; posting it would add the item twice).

One line per order (`receipt_confirmation_<order number>`, "NNFIL-00329 has 1 item waiting for Final
Receive All"), linked to `orders-receiving.show`, not the list: the order's status is RECEIVED either
way, and on its page a recorded row and a posted row both read RECEIVED - only the "Not in stock on
hand yet" notice and the row's edit button tell them apart. The first version (one counted line linked
to the list) left a store with 39 RECEIVED orders and no way to find the one meant; the list now has
the For Final Receive All tab for that.

## Qty Variance / Cost Variance report

`/reports/qty-variance-cost-variance-report` shows one count (picked by MEC Scheduled Date), one row per
store + ItemCode with a level 2 approved line. **It computes nothing itself**: `MonthEndStockVariance::rows()`
calls `InventoryMovementService::movementDataForBranches()` and relabels the Inventory Movement Report's
row - Actual Inventory = Actual MEC, Theoretical Inventory = Theoretical SOH (Supplies Used already
deducted), Qty Variance = Variance, UoM = the SAP base unit (`ItemStockUnit::sapBaseUnit()`: the unit
the conversions point at, Loaf for TC's 6 Slice = 1 Loaf, even though its stock is kept per Slice). The drill-down
(`getBreakdown`) returns the same row's Beg Bal / Received / Interco / Sales / Wastage / Supplies Used.
`tests/Feature/QtyVarianceCostVarianceReportTest.php` asserts the two reports agree line for line.

**Period** (`MonthEndStockVariance::period()`): the 1st of the schedule's `year`/`month` through its
`calculated_date`, clamped to that month. The clamp is deliberate: `movementData()` takes Beg Bal from the
schedule of the month before `date_from` and Actual MEC from the schedule of `date_to`'s month, so a range
ending in April would compare March's stock with April's count. The page prints the period so the same
dates can be typed into the Inventory Movement Report.

**Cost** is `SupplierUnitCost::find()` for the row's base unit: the supplier price of that unit, else a
linked unit's price through the SAP factors (37.50 per Can = 1,800 per Case at 48 Can), else 0. `for()`
keeps its 1.0 fallback for the stock writers.

Until 2026-10-04 theoretical was read back from the ledger (counted − the `MEC_REF` adjustment) and cost
was the latest supplier row by ItemCode. That ignored Supplies Used (a supplies item the count explained
still showed a shortage), summed count lines in their own units, and priced a Case at the Can's cost.

**Long item lists are not bound into SQL.** pdo_sqlsrv costs about 0.5 ms per bound parameter on every
query of every request, so a month's item list (≈600 codes × a dozen queries) took 4-5 s. Above 200 codes
`movementDataForBranches()` and `SupplierUnitCost::forItems()` leave the item filter out: each query is
already narrowed to the branches and period, and rows of other items are never looked up. Item codes are
cast to strings before binding - a numeric code ("213") becomes an int array key, and SQL Server then
casts the whole `ItemCode` column to int and fails.

The **upload is withheld on the same checks** (`blockersForUpload()`, over the same `countPeriod()` of
the schedule being uploaded): a branch with open work is taken out of the upload form's branch list and shown in a
notice with what it must finish, and `MonthEndCountController@upload` refuses it too. The upload form
follows the branch picked in the download box: once a branch is picked the form shows only if that
branch can upload, so a pending branch never sits above a form meant for the user's other stores. Until 2026-10-01
only the download was gated, so a store could upload a count it could not have taken on the template.
The window rules still apply first; a branch that clears its pending work after the deadline needs a
reopen like any other late store.

## Month End Count approval and rejection

`uploaded` (store reviews) → `pending_level1_approval` → `level1_approved` → `level2_approved` (stock
applied). Statuses live on every `month_end_count_items` row of a schedule + branch.

Either approver can **reject** a count waiting at their own level, with the same permission as that
level's approve: `MonthEndCountApprovalController@rejectLevel1` (`pending_level1_approval`) and
`MECApproval2Controller@rejectLevel2` (`level1_approved`, added 2026-10-04). Both go through
`MonthEndCountRejectionService::returnToStore()`, so a rejection means the same thing at either level.
It needs a reason and a re-upload deadline, and in one transaction it:
- sets the rows to `rejected`, which every "has this branch submitted?" check already excludes;
- writes a `month_end_count_rejections` row (who, at which `level`, why, how many items) that outlives
  those rows;
- grants a `month_end_count_reopens` row until the deadline, never shortening a later one. The store
  can re-upload even after the window closed.

A Level 2 rejection goes to the **store**, not back to Level 1 (the user's decision), and no stock
moves: stock is only posted by Level 2 approval, and a `level2_approved` count cannot be rejected.

The re-upload (`MonthEndCountController@upload`) deletes the `rejected` rows inside the import
transaction, so the new count replaces the old one rather than merging with it, and it starts again
before Level 1 whichever level returned it. `/month-end-count` shows the store the reason and the level
(`returnedCounts`, built by `MonthEndCountRejection::toNotice()`, as are both approval pages' banners).
Both pages use the one dialog, `resources/js/components/month-end-count/RejectCountDialog.vue`.

**The store can replace its own count before submitting it** (added 2026-12-02). A branch uploads one
count per schedule; a second plain upload is refused. While every row is still `uploaded`, Month End
Count Review offers **Re-upload Count** (`canReupload`: `upload month end count transaction` + all rows
`uploaded`), which posts the same upload route with `replace=1`. The upload then deletes the
`uploaded` (and any `rejected`) rows inside the import transaction, so the new file overwrites the
count rather than merging with it. Every other upload guard still applies (window or reopen, period
blockers, Incident Report). Once any row has moved past `uploaded`, `replace` is refused too: only a
rejection sends a submitted count back.

**A count must have something counted.** `MonthEndCountImport` refuses a sheet where no line has a
Bulk Qty or Loose Qty other than 0 (blank lines are skipped, so an untouched template is refused
too); the throw rolls back the transaction, so a refused re-upload leaves the old count in place. A
single 0 line is a valid count. `submitForApproval()` refuses a count whose rows are all 0, which
catches counts saved before the rule.

**A blank line is not part of the count, and the review says so** (added 2026-12-22). The import skips
a line with no Bulk Qty and no Loose Qty, so the item keeps its book balance; it is never zeroed. While
the count is `uploaded`, Review gets `uncountedTemplateItems` (active template lines whose ItemCode the
count lacks, `MonthEndCountMissedItemsService::missingLines()`) and lists them in a notice and in the
Submit confirmation. Submitting is still allowed.

### Add Missed Items (after posting)

Once a count is posted nothing reopens it (no rejection after `level2_approved`), and with 0 approval
levels (TC) the store's own submit posts it. Rachelle's rules (2026-12-22): **only Accounting** adds a
forgotten item, **no date cutoff** for now, and (the user's choice) **add only**. Month End Count
Schedules > Store Progress shows **Add Missed Items** beside a store whose count can take them
(`openBranchIds()`), for the `add missed month end count items` permission (admin only by migration;
Accounting is ticked in Roles). It opens `/month-end-count/missed-items/{schedule}/{branch}`
(`MonthEndCountMissedItemsController`, mapped to the schedules menu in `CheckSidebarMenuActive`).

`MonthEndCountMissedItemsService` holds every rule:
- `problem()`: the store's non-rejected rows must all be `level2_approved`, and no later count of the
  store may be posted (the older count is history then; this is not a date cutoff).
- Lines are the active template lines with no ItemCode in the count; an ItemCode already counted, in
  any unit, is refused. Each line needs a Bulk or Loose Qty (0 is a count) and the batch a reason.
- Each line is a normal row (`level2_approved`, `level2_approved_by` = the adder) plus
  `added_after_posting_at/_by/_reason`, so reports and Beg Bal / Actual MEC read it like any count line.
- Stock is posted **on the count's own posting day** (`postedOn()`: the latest `level2_approved_at` of
  the store's own rows), against that day's book, with the usual `MEC_REF` remark: exactly what the
  original posting would have written, so sales since then stay counted. Never post it as of today.
- Sub-Preps follow `SubPrepCountStock` as one whole count would: a raw material added late gets its
  share of every mix in the count (the mix rows are not touched again), and a mix added late adds its
  contents to the raw materials the count already held and sets its own row to 0.

## Month End Count Incident Report

Added 2026-10-08. A store that still has pendings (the readiness blockers above) **after the MEC
Scheduled Date** of a count it has not submitted owes an Incident Report: a reason for each pending,
the action taken, and a target date while anything is still open. `MonthEndCountIncidentReportService`,
`MonthEndCountIncidentReportController`, table `month_end_count_incident_reports` (one row per
schedule + branch, unique).

- **Switch:** `month_end_count_settings.incident_report_required` (Configuration tab of
  `/month-end-schedules`, default **on**, the user's choice). Off: nothing is recorded and
  `problem()` returns null, so an open report holds nothing back. Filed reports stay readable.
- **Nothing sweeps the stores.** The row is opened (`record()`) the moment the server sees the
  pendings: `MonthEndCountController@index`, `@downloadTemplate` and `@upload`. A store that finishes
  everything before anyone opens the page is never asked. `required_at` is that moment.
- **The row accumulates until it is filed.** Each sighting merges the current blockers into `pendings`
  by key, keeping the highest count, so the store explains everything that was late and not only what
  is left. Filing stamps each pending with its `reason` and `open` (still a blocker then).
- **The gate outlives the pendings.** `problem($schedule, $branchId)` refuses the template and the
  upload while a report is unfiled, even with no blocker left; the page drops such a branch from the
  upload form and replaces the download button with a notice (`blocks_template`). Filing lifts only
  this gate: remaining pendings still block as before.
- **A filed report is final** (`file()` locks the row and refuses a second filing). No approval step.
- **Which count:** the one the branch owes, `MonthEndCountReadinessService::owedPastCount()` (the
  latest schedule whose date has passed, unless submitted; `periods()` uses the same method), plus the
  upload schedule when a reopened older count is being uploaded.
- **PDF:** `GET /month-end-count/incident-reports/{report}/pdf` streams
  `pdf.month-end-count-incident-report` inline (dompdf), so the link opens in a new tab. Filing and the
  store's own PDF need `perform month end count` and the branch assignment; `view month end schedules`
  reads any store's PDF, linked per store in Store Progress (`getDetails()` → `incident_report`).
  No new permission was added.

## Closed dates after the final Month End Count approval

Once a branch's count is `level2_approved`, the period that count covers is settled, and no create or
edit form may take a transaction date inside it. `MonthEndClosedPeriodService` (2026-10-05) is the one
source of the rule:

- `closedThrough($branchIds)` → branch id => last closed date. It is the end of the period the count is
  read over, `MonthEndStockVariance::periodFor()`: the MEC Scheduled Date, kept inside the month counted.
  September's count dated Sep 30 closes through Sep 30; March's dated Apr 5 closes through Mar 31; a
  count dated Oct 29 closes through Oct 29, so the store still records Oct 30 and 31. The latest approved
  count wins. Rows in any other status (`rejected` included) close nothing.
- `closedForAll($branchIds)` → for a date picker several stores share: the last date closed for *every*
  one of them, or null while any is open. A later date stays selectable and the closed stores are
  refused one by one.
- `problem($branchId, $date)` → the message to show, or null. Every server check goes through it.

It reads `month_end_count_items` joined to `month_end_schedules` by branch with the query builder, not
the entity-scoped models: a branch belongs to one entity, and older schedules carry no `entity_id`.

| Module | Date picker | Server |
|---|---|---|
| Mass Orders (create) | `closedForAllStores` strikes the dates through, CPO included; `available-dates` drops them | `uploadMassOrder` skips a closed store with the reason (the rest still order); the template leaves it out |
| Mass Orders (edit) | `closedThrough[branch]`, or `closedForAllStores` once a new date cleared the store; `get-branches` drops closed stores | `update` refuses when the date or store changed into a closed period |
| DTS Mass Orders | `available-dates` drops dates closed for all stores; the Create grid locks a store's closed cells (`closed_through`) | `store` refuses; `update` refuses cells the batch does not already hold (checked before its delete-and-recreate transaction) |
| Wastage (create) | `min` on Wastage Date for the picked store, red note on a typed closed date | `WastageRequest` rule on `wastage_date` |
| Store Transactions | Edit's date is read-only | `StoreStoreTransactionRequest` rule on `order_date`; the update applies it only when the date or store changed |
| Inbound Receiving | - (receipts are stamped `now()`) | `ReceiveOrderRequest` rule on `received_date` (its dialog is not reachable from the page today) |

Only *choosing* a closed date is refused. A transaction that already carries one can still be edited
(Wastage Edit and the sales correction have no selectable date). Not checked on purpose: the POS sales
sync and the sales import, which post whatever the POS recorded, and every receipt stamped with the
current time. The rule is not a business-rule exception: no grant lifts it.

`StoreTransaction/Create.vue` does not load (it uses `ref` / `watch` without importing them and expects
a `menus` prop the controller stopped sending in 2025), so its date picker carries no limit yet; the
server rule covers the endpoint.

## Entity switching

`POST /entity/switch {entity_id}` with an `X-XSRF-TOKEN` header. It updates
`session('active_entity_id')` and `users.last_entity_id`, so every subsequent request is scoped to
the new entity. Any view that shows entity-scoped data or an entity name must be re-checked after a
switch — a hard-coded entity label is a recurring bug.
