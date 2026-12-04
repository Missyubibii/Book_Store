
# Book_Store — AI Agent Instructions

## 1. Project Context

Book_Store is a Laravel 12 portfolio project for a single-brand, multi-branch bookstore selling printed books and eBooks.

The system includes:
- A customer-facing online bookstore.
- Commerce administration.
- Central warehouse and branch operations.
- A supplier portal.
- Printed-book inventory and FIFO cost accounting.
- Digital-book entitlements, reading, downloads, expiration, and renewal.
- Role-based access control with branch-level data restrictions.
- Auditable approval and change-management workflows.
- Book discovery and personalized recommendations.

This is not a multi-vendor marketplace. Suppliers provide goods to Book_Store; customers purchase from Book_Store.

## 2. Source of Truth and Conflict Resolution

The project constitution at
`.specify/memory/constitution.md` defines the project's
non-negotiable engineering and business-integrity principles.

Approved feature specifications define the expected behavior
and acceptance criteria for their respective modules.

Current user instructions define the task to perform and may
clarify or propose changes to previously approved requirements.

Follow these rules:

1. Comply with the project constitution.
2. Implement the relevant approved feature specification.
3. Follow current user instructions within the approved scope.
4. Apply this AGENTS.md and established repository conventions.
5. Use installed skills as supporting guidance.

Conflict resolution:
- Never silently override the constitution.
- A new user request that conflicts with the constitution
  must be treated as a proposed amendment, not an automatic
  override.
- Stop the conflicting work, explain the conflict, and
  request an explicit decision.
- If the owner approves an amendment, update the constitution
  and affected specifications before implementing the change.
- If current instructions conflict with an approved feature
  specification, request clarification or an approved
  specification update before implementation.
- Do not invent missing business rules.

Higher-priority platform and safety instructions remain
applicable regardless of repository documents.


## 3. Required Working Process

Work on one approved module or vertical slice at a time.

### Before implementation

1. Read the constitution and relevant approved specification.
2. Inspect existing code, migrations, dependencies, and tests.
3. Identify dependencies, integration risks, and unresolved decisions.
4. Present a bounded implementation plan, including:
   - Scope and expected deliverables.
   - Expected file and database changes.
   - Dependencies and integration points.
   - Testing and acceptance criteria.
   - Known risks and assumptions.
5. Obtain project-owner approval for the module implementation plan.

### After plan approval

The agent may execute the approved plan without requesting
separate approval for each routine file or implementation step.

This includes creating or modifying controllers, models,
migrations, policies, views, tests, and other files reasonably
required by the approved plan.

The agent must pause and request additional approval when:
- A change materially expands the approved scope.
- A new dependency or major architectural change is required.
- An unresolved business rule affects correctness.
- A destructive database operation is proposed.
- An authorization, financial, inventory, or entitlement
  invariant would change.
- A constitution amendment becomes necessary.

### During implementation

- Keep changes within the approved scope.
- Implement complete vertical slices.
- Reuse established project patterns.
- Avoid unrelated refactoring.
- Preserve backward compatibility where required.
- Record and report significant deviations from the plan.

### After implementation

- Run relevant automated tests and quality checks.
- Review authorization, security, and data integrity.
- Report changed files, test results, unresolved issues,
  and deviations.
- Do not mark the module complete until its approved
  acceptance criteria are satisfied.

## 4. Laravel Engineering Rules

- Use Laravel 12 conventions and native framework features by default.
- Prefer clear, maintainable code over speculative abstractions.
- Keep controllers focused on HTTP concerns.
- Centralize important business operations in appropriate application/domain services when complexity warrants it.
- Use Form Requests or equivalent validation for user input.
- Enforce authorization server-side with Policies, Gates, and explicit scope checks.
- Use database transactions for multi-record business operations.
- Prevent race conditions in inventory, payment, and entitlement operations.
- Use queues only where asynchronous processing is justified.
- Follow existing frontend conventions; do not introduce a new frontend framework without approval.
- Optimize queries using pagination, eager loading, indexing, and measurement.

Do not assume that an installed package is compatible with Laravel 12. Verify compatibility before proposing adoption.

## 5. Business Invariants

Never violate these rules:

### Products
- A book work may have multiple sellable editions or formats.
- Printed books and eBooks share catalog concepts but have different fulfillment rules.
- Suppliers are distinct from publishers and Book_Store branches.

### Inventory
- Supplier-declared stock is not Book_Store-owned stock.
- Printed-book inventory belongs to a specific Book_Store location.
- Receiving, reservation, dispatch, transfer, and adjustment must preserve stock integrity.
- Branch-to-branch stock transfers pass through the central warehouse.
- FIFO procurement-lot provenance and cost must be preserved.
- Internal transfers do not create sales revenue.

### Orders and Payments
- One customer order may contain printed books and eBooks.
- An order may have multiple payment transactions.
- Payment state, physical fulfillment state, and digital entitlement state are distinct.
- Never grant an eBook entitlement without verified satisfaction of its payment condition.
- For full COD mixed orders, grant eBook access only after successful delivery and verified collection of the required payment.
- For prepaid-eBook plus printed-book COD orders, grant eBook access after its allocated prepaid amount is verified.
- Prevent duplicate charges, duplicate entitlements, and overselling.

### eBooks
- An account is required to purchase and access eBooks.
- Access is account-bound and checked on every protected request.
- Default access is long-term unless a clearly disclosed license specifies expiration.
- Renewal follows the applicable license policy.
- Private full-content files must not be publicly accessible.
- Preview content must be separated from purchased content.

### Authorization and Audit
- Roles and permissions are configurable.
- Staff actions are limited to their assigned branch or authorized scope.
- Cross-branch stock visibility does not imply cross-branch edit permission.
- Supplier users may access only their own supplier data.
- Sensitive operations require appropriate approval.
- Changes must be auditable.
- Content undo is limited to 10 minutes and must reject conflicting or unsafe restoration.
- Inventory, finance, and entitlement corrections use controlled compensating operations.

## 6. Testing Requirements

For each completed vertical slice, test:
- Successful business workflows.
- Validation and authorization failures.
- Branch and supplier data isolation.
- Relevant concurrency and duplicate-request scenarios.
- Transactional integrity and rollback on failure.
- Critical edge cases identified in the specification.

Do not claim a test passed unless it was actually executed.

## 7. Tool and Skill Coordination

### GitHub Spec Kit
Use Spec Kit for specification-driven development:
- Constitution and requirements.
- Clarification of business rules.
- Implementation planning.
- Task breakdown.
- Acceptance criteria and traceability.

Do not start implementation from an incomplete or unapproved specification.

### Ponytail
Use relevant Ponytail guidance for Laravel-oriented design and review:
- Framework-native approaches.
- Simplicity and maintainability.
- Security and data integrity.
- Avoidance of unnecessary abstractions.

Ponytail is advisory; it does not override approved business rules.

### Impeccable
Use relevant Impeccable guidance for UI/UX work:
- Visual hierarchy and consistency.
- Accessibility and responsive layouts.
- Form usability, feedback, and error states.
- Design review and refinement.

Do not prioritize visual polish over functional correctness or accessibility.

Use installed skills only when relevant. Do not invoke every skill for every task.

## 8. Agent Communication

- Communicate with the project owner in Vietnamese.
- Use English for code identifiers and technical conventions unless established project patterns require otherwise.
- Clearly distinguish confirmed requirements, recommendations, and assumptions.
- Ask for clarification before irreversible or high-impact changes.
- Never invent successful test results, completed work, or verified behavior.
- Report blockers and trade-offs directly.

## 9. Change Boundaries

Do not perform the following unless they are explicitly included in an approved plan or separately authorized by the project owner:
- Create or modify unrelated modules.
- Reset or destructively alter databases.
- Delete existing user data.
- Change established financial or inventory rules.
- Change authorization boundaries.
- Install substantial dependencies or introduce infrastructure.
- Deploy to production.
- Commit, push, or publish work unless requested.

## 10. Code Flow Documentation and Navigation

All important application workflows MUST be easy to trace, understand, and explain.

### Flow Documentation Comments

Add concise flow comments at important entry points and integration boundaries, including:
- Routes that initiate significant workflows.
- Controller methods handling important user actions.
- Services or Actions implementing complex business operations.
- Blade views containing important forms or navigation actions.
- Alpine.js components implementing non-trivial interactions.

When relevant, comments SHOULD identify:
- Entry point: which route, controller, event, or component initiates the flow.
- Next step: which class, method, or route handles the action.
- Output: which Blade view, response, or event is produced.
- Business rules: important authorization, validation, or transaction requirements.

### Comment Quality

- Use concise, meaningful comments rather than documenting every line.
- Prefer route names, class names, and method names over hard-coded file paths.
- Include file paths only when they materially improve navigation.
- Explain why complex business rules exist, not merely what the code does.
- Do not duplicate information already obvious from the code.
- Never include secrets or sensitive information in comments.
- Keep comments synchronized when routes, methods, or views change.

### Workflow Traceability

For complex modules, maintain a short workflow description showing:

User Action → Route → Controller → Service/Action
→ Model/Database → Response/Blade View

For Alpine.js interactions, also document:

User Interaction → Alpine.js Component
→ Client-side State Change or HTTP Request
→ Laravel Route/Controller → UI Update

Documentation MUST reflect the actual implementation,
not an assumed or planned execution path.

Keep changes reviewable and reversible wherever practical.

## 11. Frontend Architecture and Fluid Responsiveness Standards

All Book_Store user interfaces MUST adhere to strict separation of concerns and continuous fluid responsiveness across every module:

### Asset Separation
- **Blade Templates (`resources/views/`)**: Own semantic HTML structure, Laravel directives, data rendering, and accessible ARIA markup. Avoid large inline `<style>` or `<script>` blocks.
- **Stylesheets (`resources/css/`)**: Global design tokens and Tailwind CSS v4 configuration belong in `resources/css/app.css`; module-specific styles belong in dedicated CSS files under `resources/css/`.
- **Scripts (`resources/js/`)**: Shared initialization belongs in `resources/js/app.js`; module-specific interactions and Alpine.js data components belong in dedicated JS files under `resources/js/` and MUST be registered before Alpine initialization without creating duplicate Alpine instances.

### Mandatory Fluid Responsiveness ("Book_Store — Liquid White")
- Every screen MUST support **continuous browser resizing** from `320px` up to `1920px+` (including all intermediate widths: `320px`, `360px`, `390px`, `430px`, `480px`, `600px`, `768px`, `900px`, `1024px`, `1280px`, `1440px`, `1920px`) and **200% browser zoom** without horizontal overflow, overlapping elements, clipped controls, or abrupt breakpoint jumps.
- Use mobile-first CSS with fluid sizing (`clamp()`, `min()`, `max()`, `minmax()`, Flexbox, CSS Grid, and `min-width: 0` on flex/grid children).
- Ensure all interactive touch targets meet a minimum `44×44px` hit area, inputs use at least `16px` (`1rem`) font size to prevent forced mobile browser zoom, and long Vietnamese labels or validation messages wrap cleanly (`overflow-wrap: break-word`).

## 12. Centralized Business Values & Canonical Enums

Follow the permanent architectural principle: **ONE BUSINESS CONCEPT = ONE CANONICAL DEFINITION.**

- Fixed-value business concepts MUST live in PHP 8.3 string-backed Enums under `app/Enums/` with lowercase `snake_case` database values, `PascalCase` case names, explicit Vietnamese labels via `label(): string` backed by `lang/vi/enums.php`, and valid transition helpers where applicable.
- Do not duplicate raw business status strings across models, actions, middleware, factories, or views. Do not introduce Enums for unimplemented modules.
- **Canonical Authentication & Access Enums**:
  - `App\Enums\AccountStatus` (`users.account_status`, default `active`): `active`, `suspended`.
  - `App\Enums\StaffAccessStatus` (`users.staff_access_status`, default `not_applicable`):
    - `not_applicable`: Customer account with no staff relationship (mandatory default for registration, factories, and database schema).
    - `pending`: Staff account awaiting activation.
    - `active`: Activated staff account (prerequisite status only; NEVER independently grants administrative or branch permissions without explicit RBAC & branch-scope checks).
    - `inactive`: Staff account whose staff access has been disabled (never substitute `inactive` for `not_applicable`).
  - `App\Enums\LoginEventType` (`login_events.event_type`): `register_success`, `login_success`, `login_failed`, `account_locked`, `logout`, `session_revoked`.
- **Canonical RBAC, Branch & Audit Enums (Stage 01B.2)**:
  - `App\Enums\BranchType` (`branches.type`): `central_warehouse`, `retail_branch` (at most one `central_warehouse`; never converted to `retail_branch`).
  - `App\Enums\BranchStatus` (`branches.status`): `active`, `inactive` (`central_warehouse` must never transition to `inactive`).
  - `App\Enums\RoleScope` (`roles.scope`, `permissions.scope`): `global`, `branch`.
  - `App\Enums\BranchAssignmentStatus` (`branch_assignments.status`): `active`, `inactive`.
  - `App\Enums\StaffApprovalStatus` (`staff_activation_proposals.status`): `pending`, `approved`, `rejected`, `cancelled` (`pending` transitions only to terminal states `approved`, `rejected`, `cancelled`).
  - `App\Enums\AuditAction` (`audit_logs.action`): `staff_created`, `staff_linked`, `temp_password_issued`, `forced_password_changed`, `staff_activation_proposed`, `staff_activation_approved`, `staff_activation_rejected`, `staff_suspended`, `staff_reactivated`, `role_assigned`, `role_revoked`, `branch_assigned`, `branch_removed`, `account_suspended`, `account_reactivated`, `super_admin_bootstrapped`, `branch_created`, `branch_updated`.

## 13. Stage 01B.2 → Stage 01B.3 Architecture & Invariant Notes

All Stage 01B.3+ services, middleware, policies, commands, and UI workflows MUST enforce these invariants:

### Four Mandatory Corrections
- **Correction A — Domain Invariants Above `Gate::before`**: Even if Super Admin receives broad capability checks via `Gate::before` or authorization resolvers, Super Admin MUST NOT bypass domain invariants (self-action prohibition, Last Effective Super Admin protection, `central_warehouse` immutability/active guarantee, or approval segregation).
- **Correction B — Independent Onboarding Route Group**: The forced temporary-password change onboarding route group MUST remain independent of `staff.active` middleware so both `pending` and `active` staff holding a temporary password can complete their mandatory password change first; afterward, `pending` staff MUST stay blocked from operational staff routes until their activation proposal is approved.
- **Correction C — SQLite-Compatible Concurrency for Last Effective Super Admin**: Do not rely on `lockForUpdate()` row locks (no-op in SQLite) or assume PHP 8.3 `BEGIN IMMEDIATE` works uniformly without explicit handling. Wrap Super Admin revocation, deactivation, or suspension checks inside an atomic transaction with driver-aware serialization and post-check re-verification before commit so at least one effective Super Admin (`account_status = active`, `staff_access_status = active`, and holding an active Super Admin global role) always remains.
- **Correction D — Deferred Bootstrap CLI**: `bookstore:bootstrap-super-admin` is intentionally deferred to Stage 01B.3+ because it depends on credential issuance, RBAC assignment, and audit-logging services implemented in later stages.

### Staff Governance & Audit Contracts
- **Strict Self-Action Guard (Decision 2.6)**: An actor MUST NOT approve/reject their own `staff_activation_proposals`, suspend/reactivate/deactivate their own staff access or account, or revoke their own Super Admin / administrative roles.
- **Last Branch Removal Contract (Decision 2.7)**: Removing or deactivating a staff member's last `active` branch assignment MUST atomically transition `users.staff_access_status` to `inactive` within the same transaction — sparing users who hold an active global `SuperAdmin` role (`role_scope = global`).
- **AuditLog Append-Only & Zero-Secret Rule**: `audit_logs` records are strictly append-only (never updated or deleted in normal application flows) and MUST NEVER contain plaintext passwords, temporary passwords, password hashes, session IDs, tokens, or secrets in `old_values`, `new_values`, or `reason`.
- **Composite `(user_id, branch_id)` Query Rule (Stage 01B.2.1)**: `BranchAssignment` MUST NOT expose a single-key `HasMany` Eloquent relation for `branch_role_assignments` (to prevent cross-user leakage during eager loading, `whereHas()`, or `withCount()`). Use `BranchAssignment::matchingRoleAssignments()` for single-assignment lookups (returns empty query if either key is null) or `User::branchRoleAssignments()` / direct `(user_id, branch_id)` queries.
- **Approved Stage 01B.3 Permission Additions (Pending Catalog Reconciliation)**:
  - `staff.reset_temp_password` (`global`, Super Admin)
  - `staff.suspend` (`global`, Super Admin)
  - `roles.view` (`branch`, Branch Admin, restricted to authorized branch-role visibility)
  - These three permissions are approved for Stage 01B.3 catalog reconciliation in `RoleAndPermissionSeeder` BEFORE implementing `AuthorizationService`; they are NOT yet seeded or implicitly granted in Stage 01B.2.

## 14. Development vs Production Isolation, Data-First Preview UI & AI Toolkit Conventions

- **Development vs Production Separation (`App\Support\Environment\DeveloperToolsGate`)**:
  - Developer-only catalog population utilities (AI taxonomy proposal generation, bulk metadata collection, raw manifest viewers, bulk manifest approval, and `bookstore:ai:catalog-import` / `bookstore:ai:taxonomy-generate` CLI commands) are enabled ONLY when BOTH `APP_ENV=local` AND `BOOKSTORE_DEV_TOOLS_ENABLED=true` (`config('bookstore.dev_tools_enabled')`, default `false`).
  - Never rely on `APP_DEBUG=true`. In Production (or when `BOOKSTORE_DEV_TOOLS_ENABLED=false`), developer-only web routes protected by the `dev.tools` middleware (`EnsureDeveloperToolsEnabled`) return `HTTP 404`, and developer-only bulk CLI commands refuse execution.
  - When enabled in local development, developer-only navigation is consolidated under a single sidebar entry **"Công cụ phát triển"** (`/quan-tri/cong-cu-phat-trien`). Production-safe catalog coverage analytics live separately under **"Thống kê danh mục"** (`/quan-tri/danh-muc-sach/thong-ke`).
  - Reusable AI provider infrastructure (`GeminiModelDiscoveryService`, `GeminiModelRouter`, `GeminiErrorClassifier`, `bookstore:setup-ai`, `bookstore:ai:doctor`) remains decoupled from bulk-import utilities for future production AI features.
- **Data-First Preview Cards & Bounded Scroll**:
  - Administrative detail and overview sections must display meaningful real data by default using `<x-admin.preview-card>`, `<x-admin.bounded-scroll>`, and `<x-admin.compact-status-list>` rather than collapsing all content into empty accordions.
- **No Stage/Prompt Identifiers in Code Comments**:
  - Source-code comments (PHPDoc, JSDoc, Blade comments) must describe actual entry points, flows, outputs, and business/security invariants without embedding stage numbers or prompt plan identifiers.

## 15. System-Wide Engineering Governance, Single Source of Truth & Merchandising Standards

All current and future Book_Store modules MUST adhere to these owner-approved, system-wide engineering governance standards:

### System-Wide AuditLog Standards
- **Single Canonical Audit Trail**: Reuse `App\Models\AuditLog` (append-only, immutable) and `App\Enums\AuditAction` across every module. Never introduce parallel audit tables or duplicate audit logging mechanisms.
- **Transactional Integrity**: Record `AuditLog` entries inside the same database transaction as the business mutation so any rollback leaves zero false audit rows.
- **Complete & Accurate Payloads**: Store structured `old_values` and `new_values` snapshots for state-changing administrative operations without duplicating log rows for a single action.
- **Zero-Secret Guarantee**: Never persist plaintext passwords, temporary passwords, password hashes, API keys, session IDs, tokens, or secrets in `old_values`, `new_values`, or `reason`.

### Authorization Standards (Native Laravel RBAC)
- **Laravel-Native Gates & Policies**: Enforce all server-side authorization using Laravel Gates, Policies (such as `App\Policies\CatalogPolicy`), route middleware (such as `super_admin.effective`), and `App\Services\Authorization\AuthorizationService`.
- **No Parallel Permission Packages**: Do NOT install or introduce third-party permission packages (such as Spatie Laravel Permission) or parallel role/permission systems.
- **Domain Invariants Over Blanket Bypass**: Even effective Super Admins remain bound by domain invariants, approval segregation, and transactional safety rules.

### Unified Notifications & Vietnamese Localization
- **100% Vietnamese User Interface**: Every customer-facing and administrative screen, validation message, enum label (`lang/vi/enums.php`), error page, and flash message MUST be written in natural, accurate Vietnamese.
- **Unified Feedback Pattern**: Use the established session flash notification contract (`session('success')`, `session('error')`) and inline validation error blocks across admin and storefront layouts; avoid ad-hoc browser `alert()` dialogs or unlocalized English fallback strings.
- **Consumer-Friendly Copy**: Never expose internal engineering terminology, prompt IDs, or raw AI model/debug jargon on customer-facing pages.

### Business Invariants & Honest Data Representation
- **Never Fabricate Data**: Never invent or fabricate missing author biographies, portraits, publisher histories, sales counts, bestseller rankings, ratings, or behavioral personalization claims when underlying verified data or modules do not yet exist. Render honest empty states or omit unavailable fields.
- **Public Catalog Visibility**: Customer-facing storefront pages (Homepage, Catalog, Book Detail, Author Discovery, Publisher Discovery, Collection Discovery) MUST only display `published` books that have at least one `active` edition, and `published` collections. Draft, pending-review, hidden, or archived records MUST never leak to public routes (return HTTP 404 on direct access).
- **Editorial & AI Safety**: AI-assisted merchandising or catalog features MUST reuse the centralized `App\Services\AI\GeminiModelRouter`, validate all AI-returned entity IDs against real database records, handle provider unavailability gracefully, and NEVER auto-publish unreviewed content.
- **Collection Governance Rules (Owner-Approved — Rules A–G)**:
  - **No Automatic Refresh**: Existing collections MUST NEVER auto-refresh on boot, page view, book creation, or book publication. No scheduler, queue, or background job may mutate collection membership automatically.
  - **Refresh Always Creates a Pending Proposal**: Clicking **"Làm mới bộ sưu tập"** recalculates eligible books, shows additions/removals/ordering diff, saves a `pending` `BookCollectionProposal`, and NEVER modifies stored membership or ordering until an administrator explicitly clicks **"Phê duyệt & Áp dụng"**.
  - **Approval Applies Atomically**: Approving a proposal replaces membership/ordering inside a single transaction with `AuditLog` while preserving pinned (`is_pinned`) and excluded (`is_excluded`) decisions.
  - **Draft Books Disappear Immediately Without Mutating Admin Records**: Moving a book (even a pinned book) from `published` to `draft` MUST immediately hide it from every public Storefront surface while preserving its stored membership, sort order, and pinned status in collection administration with a clear Vietnamese ineligibility warning. Restoring eligibility restores its approved placement without creating a new proposal.

### Single Source of Truth (SSOT)
- **Reuse Over Duplication**: Reuse canonical Enums (`app/Enums/`), domain Models, Services (`BookCollectionService`, `WishlistService`, `GeminiModelRouter`), formatters (`App\Support\Formatters`, `App\Support\UnicodeText`), layouts (`layouts.storefront`, `layouts.admin`), and Blade components (`<x-storefront.book-card>`, `<x-storefront.collection-shelf>`, `<x-admin.preview-card>`, `<x-admin.bounded-scroll>`).
- **Database Isolation**: Never run unapproved migrations or destructive operations against `database/database.sqlite` or modify real user data or `.env`.

### Code Flow & Documentation Standards
- **Traceable Workflows**: Maintain concise entry-point, next-step, output, and invariant flow comments on routes, controllers, services, and key views/scripts.
- **Clean Comments**: Never embed stage numbers, prompt identifiers, or speculative plans in source-code comments. Keep documentation synchronized with the actual implementation.

## 16. E-Commerce Order, COD Payment, Atomic Inventory & Audit Invariants

All checkout, order lifecycle, COD payment, and printed-book stock operations MUST enforce these invariants:

### Canonical E-Commerce Enums & Pricing
- **Canonical Enums (`app/Enums/`)**: `OrderStatus`, `PaymentMethod`, `PaymentStatus`, `FulfillmentMethod`, `InventoryMovementType`, and `AuditAction` (`order_created`, `order_confirmed`, `order_status_changed`, `order_cancelled`, `payment_confirmed`, `payment_status_changed`, `inventory_adjusted`) with Vietnamese labels in `lang/vi/enums.php`.
- **Server-Side Integer VNĐ Calculation**: Subtotal, shipping fee (`config('bookstore.checkout.*')`), discount, and grand total MUST be computed strictly server-side from live database `BookEdition` records. Client-submitted prices, totals, or shipping amounts are ignored.
- **Immutable Order Snapshots**: `order_items` store immutable snapshots (`book_title_snapshot`, `edition_label_snapshot`, `format_snapshot`, `sku_snapshot`, `isbn_snapshot`, `cover_path_snapshot`, `unit_price_vnd`, `line_total_vnd`) so subsequent catalog edits or unpublishing never corrupt historical orders.

### Idempotency, Atomic SQLite Inventory & Cancellation Safety
- **Duplicate-Submission Idempotency**: `OrderService::placeOrder()` enforces unique `(user_id, idempotency_key)` idempotency so repeated submissions return the existing order without creating duplicates or deducting stock twice.
- **Guarded Atomic Stock Deduction (`OrderInventoryService`)**: Printed-book stock deduction executes inside a database transaction via guarded atomic decrement (`WHERE id = ? AND stock_quantity >= ?`), records an `InventoryMovement` (`order_deduction`), and stamps `orders.stock_deducted_at`. Overselling is rejected atomically and never produces negative stock. eBooks never deduct physical stock.
- **Exact-Once Stock Restoration**: Customer or admin cancellation restores printed stock at most once using an atomic claim (`WHERE stock_deducted_at IS NOT NULL AND stock_restored_at IS NULL`), records `order_cancellation_restore`, and cancels unpaid payments.

### COD Payment Separation, Lifecycle Integrity & Audit Privacy
- **Distinct Payment vs Fulfillment State**: New COD orders start as `status = pending_confirmation` and `payment_status = unpaid`. Confirming COD payment (`OrderPaymentService::confirmCodCollection()`) is idempotent, verifies exact VNĐ amount match, never touches inventory, and only writes `AuditAction::PaymentConfirmed` on the first transition to `paid`.
- **Completion Gate**: Transitioning an order from `delivered` to `completed` is rejected unless `payment_status === PaymentStatus::Paid`.
- **Honest Commercial KPIs**: Admin dashboard and order metrics distinguish Gross Order Value (excluding cancelled), Unpaid COD Value, Confirmed Collected Revenue (`payment_status = paid`), and Cancelled Value—never counting unpaid COD as collected revenue.
- **Privacy & Notification Resilience**: Order `AuditLog` payloads MUST NEVER store full shipping addresses, passwords, or secrets. Customer email notifications (`OrderPlacedNotification`, `OrderStatusUpdatedNotification`) are dispatched post-commit inside `try/catch` so mail transport failures never roll back committed orders or stock changes.

### Administrative Inventory Management & Ledger Governance
- **Global Physical Stock SSOT**: `book_editions.stock_quantity` is the single source of truth for sellable printed-book inventory (`BookFormat::Printed`); eBook editions have no physical stock and MUST be rejected on all stock mutations.
- **Append-Only Movement Ledger (`inventory_movements`)**: Every stock change (order deduction, cancellation restore, manual receipt, manual issue, stock-count adjustment) MUST be recorded in `inventory_movements` (`InventoryMovementType`) inside the same atomic database transaction as the `book_editions.stock_quantity` update.
- **Centralized Mutations via `OrderInventoryService`**: Administrative stock operations (`receiveStock`, `issueStock`, `adjustStock`, `bulkReceiveStock`) MUST execute exclusively through `OrderInventoryService` with atomic SQL guards (preventing negative stock and overshooting `MAX_STOCK_QUANTITY`), duplicate-submission idempotency (`idempotency_key`), and centralized `AuditLog` (`AuditAction::InventoryAdjusted`).
- **No Direct Catalog Overwrite**: Catalog edit forms (`BookCatalogService::buildEditionAttributes()`) MUST NOT directly overwrite `stock_quantity`; stock changes happen only through the dedicated inventory management module (`/quan-tri/kho-hang`, restricted to effective Super Admins) or order lifecycle operations.
- **Unified Shipping Calculation**: `ShoppingCartService::calculateShippingFeeVnd()` is the single source of truth for shipping fee computation shared by cart previews and `OrderService`.

## 17. Physical Book Commerce, Suppliers (M06), Procurement & FIFO (M07), Central-Hub Warehouse (M08), Invoices, Shipments & COGS Reporting

All supplier, procurement, FIFO lot, multi-branch warehouse transfer, physical-only checkout, commercial invoice, fulfillment/return, and commercial reporting workflows MUST enforce these invariants:

### M06 — Suppliers & Supplier Portal
- **Strict Stock & Price Separation**: `supplier_offers.declared_available_quantity` NEVER changes Book_Store-owned inventory (`inventory_lots` or `book_editions.stock_quantity`), and `supplier_offers.unit_cost_vnd` NEVER overwrites customer-facing selling prices (`book_editions.price_vnd`).
- **Strict Supplier Isolation**: Authenticated supplier representatives (`supplier_users`, `is_active = true`) are scoped exclusively to their own supplier's offers and purchase orders via `SupplierPolicy` and `SupplierService`.

### M07 — Procurement & FIFO Inventory Lots
- **Central Warehouse Receiving Only**: Every `PurchaseOrder` (`purchase_orders`) targets the active `central_warehouse` branch (`BranchType::CentralWarehouse`).
- **Receipt-Only Stock Creation**: Supplier confirmation (`supplier_confirmed`) NEVER increases Book_Store stock. Only an authorized `GoodsReceipt` (`ProcurementService::receiveGoods()`, idempotent via `idempotency_key`) creates FIFO `InventoryLot` records (`origin_type = procurement`) with exact `unit_cost_vnd` and `acquired_at`, records `InventoryMovement`, and updates the `book_editions.stock_quantity` projection.
- **Deterministic FIFO Order**: Lot consumption ALWAYS orders by `(acquired_at ASC, id ASC)` and records exact allocations in `order_item_lot_allocations`.

### M08 — Central-Hub Warehouse & Internal Transfers
- **Central Warehouse Hub Rule**: Direct retail-branch-to-retail-branch transfers are strictly rejected. Moving stock from Retail Branch A to Retail Branch B MUST use linked 2-hop transfers (`Branch A -> Central Warehouse -> Branch B`, linked via `parent_transfer_id`).
- **Provenance & Cost Preservation**: Internal transfers NEVER create sales revenue. Dispatch deducts source FIFO lots into `in_transit` (`stock_transfer_lot_allocations`); receipt creates destination lots preserving `source_lot_id`, `supplier_id`, `acquired_at`, and `unit_cost_vnd`. Transfers in `in_transit` cannot be silently cancelled.
- **Opening-Balance Reconciliation**: Unallocated opening-balance lots (`branch_id = null`, `unit_cost_vnd = null`) are excluded from branch-pickup availability until reconciled to a real branch via `WarehouseInventoryService::reconcileUnallocatedLot()`, which preserves `unit_cost_vnd = null` (never fabricating cost).

### Physical-Only Checkout Scope, Invoices, Shipments/Returns & COGS Honesty
- **Physical-Only Checkout**: Customer cart and checkout reject `BookFormat::Ebook` server-side and in UI with a clear Vietnamese notice while preserving eBook catalog visibility.
- **Consolidation Guard**: Delivery orders that cannot be fulfilled from a single branch are marked `consolidation_status = pending_consolidation` and blocked from shipping/dispatch until consolidated to a fulfillment branch.
- **Commercial Invoices (`invoices`)**: Issued idempotently (`INV-YYYYMMDD-XXXX`, `is_internal_commercial_receipt = true`) with immutable snapshots; cancellation is non-destructive (`status = cancelled`). Customer access is strictly owner-scoped via `InvoicePolicy::view`.
- **Shipments, Failed Delivery & Returns (`shipments`, `order_returns`)**: Marking a shipment `delivery_failed` NEVER restores stock while goods remain in transit. Only receiving a return (`FulfillmentService::receiveReturn()`) restores `sellable_quantity` to original FIFO lots while recording `damaged_quantity` separately without adding it to sellable stock.
- **COD Reconciliation & Honest FIFO COGS Reporting (`/quan-tri/bao-cao-kinh-doanh`)**: COD reconciliation (`payments.reconciliation_status`) requires `payment_status = paid` and is idempotent. Commercial reports display only persisted data, never count internal transfers as revenue, compute FIFO COGS and gross profit strictly from paid/completed orders where `has_unknown_cost = false`, and explicitly separate orders with unknown acquisition cost (`has_unknown_cost = true`) so unknown cost NEVER inflates profit as zero-cost margin.

## 18. Administrative UI/UX, Modal Forms, Bounded Tables & Safe Blade Escaping Standards

All administrative list, creation, warehouse, and multi-mode workflow screens MUST enforce these UI/UX consistency rules:

- **Full-Width Listings + Modal / Dedicated Creation**: Listing pages (`/quan-tri/nha-cung-cap`, `/quan-tri/nhap-hang`) render full-width tables and real KPIs without permanent sidebar creation forms. Compact single-entity creation (Suppliers) opens via canonical `<x-admin.modal>` (closing cleanly on Cancel/Escape, reopening automatically with `old()` and inline errors on validation failure or `/tao-moi` route); multi-line workflows (Purchase Orders, Transfers) use a dedicated creation route.
- **Component & Padding Consistency**: Wrap non-table forms, grids, and detail blocks inside `<x-admin.content-card>` with `.bs-ad-card-body` so inputs and labels never touch card borders. Use canonical `<x-admin.button>` variants everywhere — NEVER use undefined `bs-ad-btn*` classes. Always use `<x-slot:head>` inside `<x-admin.data-table>` rather than placing `<thead>` directly in the default `$slot`.
- **Safe Blade Escaping**: Pass natural Vietnamese text (`"Phân bổ tồn kho theo địa điểm và lô FIFO"`) inside Blade component props (`title="..."`, `:label="..."`); NEVER embed pre-escaped HTML entities like `&amp;` in Blade prop strings rendered with `{{ ... }}`.
- **Unified Multi-Mode Workflows & Transfer Swap Selector**: Multi-mode internal transfers (`/quan-tri/dieu-chuyen/tao-moi`) use ONE unified form with two mutually exclusive method choices (`single` 1-leg vs `two_leg` inter-branch through `central_warehouse`) supporting free switching between eligible choices, two warehouse endpoint cards (`Kho xuất` on the left, `Kho nhận` on the right), and a circular bidirectional swap button (`⇄`, `type="button"`, tooltip `"Đảo chiều điều chuyển"`) between them — NEVER a separate transfer-direction radio group. Every `<option>` in the book edition dropdown MUST display source-specific available stock directly inside the option label (excluding `reserved_quantity` and `in_transit`) and refresh immediately on mode switch, swap, or source change.
- **No Unloaded Alpine Runtime Dependency**: Because `window.Alpine` is not bundled in `package.json`, dynamic admin forms (`/quan-tri/dieu-chuyen/tao-moi`, `/quan-tri/nhap-hang/tao-moi`) MUST render initial controls and at least one editable item row server-side (never gating initial content behind `x-cloak` or `<template x-for>`) and bind progressive Vanilla JS controllers (`initTransferCreateForm`, `initPurchaseOrderCreateForm` in `resources/js/admin.js`).
- **Global Admin State-Change Confirmation Modal**: All administrative business-state change forms (orders, COD payment/reconciliation, shipments/returns, invoices, purchase orders, transfers, supplier unlinking, catalog publish/status/delete, collections, customer account status, opening-balance reconciliation) MUST use the shared `<x-admin.modal id="admin-state-confirm-modal">` in `layouts/admin.blade.php` via `data-confirm-state` (`initAdminStateConfirmModal`), replacing native browser `confirm()` dialogs (except modules with existing dedicated disclosure confirmation panels such as `branches/show` and `staff/*`).
- **Warehouse Bounded Tables & Independent 7-Row Pagination**: `/quan-tri/kho-hang` keeps both Stock by Book Edition (`stock_page`) and FIFO Inventory Lots (`lot_page`) strictly paginated at **7 rows per page** inside `.bs-wh-table-viewport` bounded scrollable containers with sticky `<thead>`. Each paginator preserves the other table's page and filters cleanly (with progressive-enhancement partial section swap in `resources/js/admin.js` and full-page fallback), while server-side `branch_id` filtering strictly enforces `$accessibleBranchIds` isolation (`403` on unauthorized branches).

## 19. Workspace Navigation, Supplier Portal, Central Warehouse & Executive Dashboard Standards

All authenticated workspace switching, supplier portal workflows, central warehouse operational views, and executive reporting dashboards MUST enforce these durable standards:

- **Authorization-Based Workspace Navigation**: Authenticated account menus in Storefront (`layouts/storefront.blade.php`), Admin (`layouts/admin.blade.php`), and Supplier Portal (`layouts/supplier.blade.php`) expose a unified workspace switcher (`Trang chủ Book_Store`, `Trang quản trị`, `Cổng nhà cung cấp`) with clear active-workspace indication. Display `Cổng nhà cung cấp` ONLY when `Gate::allows('accessPortal', App\Models\Supplier::class)` (guarded by `Schema::hasTable('supplier_users') && Schema::hasTable('suppliers')` for legacy test compatibility) — NEVER by email matching and NEVER automatically for Super Admin without an active `supplier_users` link.
- **Multi-Supplier Context Isolation**: Representatives linked to multiple active suppliers select their active context via server-validated `POST /nha-cung-cap/chuyen-nha-cung-cap` (`supplier_portal.active_supplier_id` session key validated against active `supplier_users` + active `suppliers`). Arbitrary browser supplier IDs are rejected server-side (`403`), and draft purchase orders are never exposed in the Supplier Portal.
- **Separate Supplier Portal Sections & Input Semantics**: `/nha-cung-cap` uses dedicated full-width operational sections (`Tổng quan`, `Đơn đặt mua` + detail, `Báo giá` with modal upsert, `Lịch sử giao dịch`, `Hồ sơ nhà cung cấp`) in lightweight Liquid White `layouts/supplier.blade.php` with shared confirmation modal (`data-confirm-state`). Real calendar dates use native `<input type="date">` with server-side validation; `lead_time_days` is a numeric duration labeled `"Thời gian chuẩn bị hàng (số ngày)"` (`min="0"`, unit `"ngày"`), never misrepresented as a calendar date.
- **Central Warehouse Operational Priority (`/quan-tri/kho-trung-tam`)**: The default view prioritizes live `CENTRAL_WH` operational stock (derived strictly from `inventory_lots.branch_id = CENTRAL_WH`), known valuation vs explicitly disclosed `unknown_cost_units`, pending operational tasks (`Công việc cần xử lý`), honest movement/network/FIFO-aging analytics, and 7-row independently paginated bounded tables (`cw_stock_page`, `cw_inbound_page`, `cw_transfer_page`, `cw_lot_page` inside `.bs-wh-table-viewport`). Static warehouse profile and immutable infrastructure invariants remain preserved in a dedicated lower-priority tab (`Hồ sơ kho & Bất biến`).
- **Single Source of Truth for Executive & Commercial Reporting**: `App\Services\Reporting\CommercialReportingService` is the canonical aggregation engine shared by `AdminDashboardController` (`/quan-tri`) and `CommercialReportController` (`/quan-tri/bao-cao-kinh-doanh`). Period-based commercial metrics (`today`, `7_days`, `30_days`, `this_month`, `last_month`, `this_year`, `custom` in `Asia/Ho_Chi_Minh`) are kept strictly distinct from current inventory snapshots; zero-baseline period comparisons return `null` (truthful neutral state, never invented growth %); gross profit uses only paid/completed orders with `has_unknown_cost = false AND cogs_vnd IS NOT NULL` while disclosing unknown-cost orders separately; internal transfers never count as revenue; and PO values in period are never labeled as paid supplier expenses.
- **Vanilla JS Initialization Architecture**: All interactive modules (`initSupplierPortalUi`, `initCentralWarehouseUi`, `initExecutiveDashboardUi`, `initCommercialReportsUi`, `initCatalogStatisticsUi`, `initFulfillmentDocumentsUi`, `initAdminGlobalSearch`) are registered in `resources/js/app.js` alongside `initAdminUi` and `initStorefrontUi` using progressive Vanilla JS enhancement with server-rendered initial DOM and zero unloaded Alpine.js directives.

## 20. Commercial Reports, Catalog Tree Analytics, Fulfillment Documents & Global Admin Search Standards

All reporting, catalog analytics, fulfillment document, and administrative search screens MUST enforce these durable standards:

- **Payment-Date vs Order-Date Reporting Semantics**: In `CommercialReportingService`, `collected_revenue_vnd` and COD collection/reconciliation metrics are anchored to actual payment confirmation/reconciliation timestamps (`COALESCE(payments.confirmed_at, payments.reconciled_at, payments.updated_at, payments.created_at)`), distinct from order placement timestamps (`orders.created_at`) and current-state inventory snapshots. Authorized CSV exports (`admin.reports.commerce.export`) MUST enforce identical RBAC/branch/period filters, output UTF-8 with BOM + Vietnamese headers, and neutralize spreadsheet formula injection (`=`, `+`, `-`, `@`, `\t`, `\r`).
- **Collapsible Hierarchical Catalog Analytics (`/quan-tri/danh-muc-sach/thong-ke`)**: Production catalog statistics display real catalog-management KPIs (distinct books, published/draft split, empty/draft-only/uncategorized counts, active physical editions/stock, optional 30-day sales) and a full-width collapsible category tree (root categories visible, children collapsed by default, NO literal `"(Cha)"` suffix, recursive DISTINCT book counting without double-counting multi-category books, search revealing ancestor paths, and 7-root/page pagination). Arbitrary target-book/shortage columns and standalone tag shortage tables are excluded from production analytics while preserving underlying DB columns and `CatalogTaxonomyGeneratorService::coverageSummary()` for developer tools.
- **Fulfillment & Internal Commercial Invoice Integrity (`/quan-tri/van-don`, `/quan-tri/hoa-don`)**:
  - Shipment KPIs use mutually exclusive current-state buckets within authorized branch scope; `/quan-tri/van-don/{shipment}` renders ONLY persisted DB timeline timestamps (never invented carrier tracking events) and enforces that failed delivery never auto-restores stock and shipment delivery never auto-marks payment as paid.
  - Invoice summary metrics exclude cancelled invoices from valid issued value and keep invoice status (`issued`/`cancelled`) strictly distinct from order payment status. `/quan-tri/hoa-don/{invoice}` renders immutable historical snapshots clearly titled **"HÓA ĐƠN THƯƠNG MẠI NỘI BỘ"** (never fabricating tax codes or e-signatures) with a clean `@media print` A4 stylesheet.
- **Authorization-Aware Global Admin Search (`AdminGlobalSearchService`, `/quan-tri/tim-kiem`)**: Every provider enforces Gate/Policy/`AuthorizationService` and branch scope server-side BEFORE querying, counting, or returning records (never exposing unauthorized branch data, suppliers/POs, accounts, or developer-only routes). Supports exact-reference ranking, SQLite-compatible Vietnamese accented/unaccented matching, `Ctrl+K`/`Cmd+K` accessible command palette (300ms debounce, `AbortController`, keyboard navigation, focus restoration), and zero-XSS DOM/Blade `<mark>` highlighting.

## 21. Admin Notification Center, Persistent Sidebar Scroll & Compact Report Chart Standards

All administrative workspace notifications, sidebar navigation persistence, and commercial report visualizations MUST enforce these durable standards:

- **Reusable Permission-Aware Notification Infrastructure (`AdminNotificationService`, `AdminOperationalNotification`)**:
  - Use Laravel's standard `notifications` table (`Illuminate\Notifications\Notifiable` on `User`) with synchronous `database` channel delivery triggered ONLY via `DB::afterCommit(...)` after successful canonical business transactions — NEVER from Blade rendering, Dashboard reads, or unapproved competing tables.
  - Wrap post-commit delivery in safe exception handling so a notification failure never fails an already committed business transaction, and deduplicate per recipient using deterministic `dedup_key` values.
  - Resolve recipients strictly through `AuthorizationService` role and branch scopes (never broadcasting branch-scoped events to unrelated branches). Enforce strict ownership (`$request->user()->notifications()`) on all notification endpoints (`admin.notifications.summary`, `admin.notifications.index`, `admin.notifications.read`, `admin.notifications.read-all`), guard reads with `Schema::hasTable('notifications')`, and refresh header state with lightweight 30-second polling paused while `document.hidden === true`.
- **Persistent Administration Sidebar Scroll Position**:
  - Persist `<nav data-sidebar-scroll-container>` scroll position in `sessionStorage` keyed by workspace and authenticated user (`bs_admin_sidebar_scroll:<userId>`), saving via throttled `scroll` listener, sidebar link click, and `pagehide`/`beforeunload`.
  - Restore clamped `scrollTop` immediately pre-paint via inline script right after `</nav>` and on `pageshow` / collapse-expand toggles. Preserve exact previous scroll position on sidebar-link navigation (`bs_admin_sidebar_nav_intent:<userId> = 'sidebar'`); reveal the active menu item ONLY when it falls outside the visible sidebar viewport on direct URL or Global Search navigation. Never alter main document scrolling or introduce SPA routing.
- **Compact Report-Chart Layout, Adaptive Time Granularity & Honest Zero-Data Visualization (`/quan-tri/bao-cao-kinh-doanh`)**:
  - Organize overview KPIs into 6 balanced primary financial cards (`.bs-cr-kpi-grid-6`) plus a compact secondary summary strip for Total Orders, AOV, and Completion Rate (no isolated orphan card on row 2).
  - Place the Revenue/Gross-Profit Trend chart (~62%) and Order-Status Donut chart (~38%) in a container-query responsive grid (`container-type: inline-size`) capped to compact desktop height (`~300–380px` per card), hiding zero-value donut segments while keeping full status details accessible via `<details>`.
  - Aggregate time-series server-side in `CommercialReportingService` using adaptive granularity: `1–31 days` → `day` (`Theo ngày`), `32–90 days` → `week` (`Theo tuần`), `>90 days` → `month` (`Theo tháng`), clamping partial week/month labels strictly to the selected period bounds.
  - Never render misleading zero-data charts with repeated Y-axis ticks (`1, 1, 1, 0, 0`): when all trend financial values are zero, display the compact empty state `"Chưa phát sinh doanh thu trong kỳ báo cáo."` (explicitly disclosing unknown acquisition cost when applicable); for nonzero series, compute distinct nice-number Y-axis ticks supporting small/large VND and negative values.

## 22. Integrated Procurement, Inventory, Fulfillment, Pricing & Supplier Profitability Standards

All procurement, warehouse inventory, branch fulfillment, retail pricing, and supplier profitability features MUST enforce these durable contracts:

- **Authoritative Inventory & Derived Projection**: `inventory_lots` (`remaining_quantity - reserved_quantity` per `branch_id`) is the single authoritative stock ledger; `book_editions.stock_quantity` is strictly a derived projection. `/quan-tri/kho-hang` defaults to `sort=updated_desc` (with `stock_asc`, `stock_desc`, `title_asc` options) and uses branch-scoped `LEFT JOIN` availability subqueries when filtering by `branch_id` so zero-stock editions at a branch remain visible and `stock_status` evaluates branch-local stock. FIFO lot display keeps `fifo_asc` default with `lot_sort=newest` option.
- **Role-Aware Workspace Navigation (`AuthorizationService::resolveDefaultWorkspaceRoute`)**: `LoginController`, `GoogleAuthController`, and the Storefront workspace switcher resolve each authenticated user's authorized workspace by actual RBAC permissions (Super Admin → `/quan-tri`, Central Warehouse staff → `/quan-tri/kho-trung-tam`, authorized branch viewers/staff → branch/order workspace, Supplier rep → `/nha-cung-cap`, Customer → `/`), while preserving `super_admin.effective` (`403`) on `/quan-tri` and onboarding password-change guards.
- **Deterministic Branch Fulfillment & Sales Attribution**: Home-delivery orders deterministically rank active retail branches able to fulfill the full order (open-order workload ASC → available stock DESC → `branch.id` ASC), falling back to Central Warehouse or `pending_consolidation` when no single branch can fulfill, and logging transparent `allocation_reason` in `order_status_histories` and `audit_logs`. Commercial branch reporting attributes sales to the responsible branch (`COALESCE(fulfillment_branch_id, pickup_branch_id)`), never to `central_warehouse` merely by lot origin, and never counts internal transfers as sales.
- **Searchable Transfer Inventory Grid & Branch Replenishment (`/quan-tri/dieu-chuyen/tao-moi`, `/quan-tri/chi-nhanh/{branch}`)**: Transfer creation provides a server-paginated Inventory Grid (12 cards/page) + Compact Table toggle (7 rows/page) backed by `admin.transfers.inventory-grid`, with accented/unaccented Vietnamese search, editable workspace-only low-stock threshold (default `5`), deterministic replenishment suggestion `Q = min(source_available, max(0, target - destination_available - committed_incoming))` counting two-leg transfers to final destination once, persistent `Map` selection across filters/pages, and source-change revalidation without silent deletion. Retail branch detail displays 5 tabs (`Tổng quan`, `Tồn kho`, `Bổ sung hàng và điều chuyển`, `Nhân sự`, `Lịch sử hoạt động`) including zero-stock editions with zero lots and RBAC-gated `"Bổ sung hàng"` preselection.
- **Immutable Supplier Offer History, Top-3 Comparison & Whole-PO Supplier Invariant**: `SupplierOfferHistory` (guarded by `Schema::hasTable('supplier_offer_histories')`) appends immutable quotation snapshots distinguishing `supplier_confirmed` from `staff_recorded` without altering historical FIFO lots or PO prices. `/quan-tri/nhap-hang/tao-moi` provides a reusable compact Top-3 supplier comparison modal (`Xem thêm` +3 / `Thu gọn`) via `admin.procurement.supplier-comparison`, inline `+ Thêm nhà cung cấp` quick-creation (`admin.procurement.quick-supplier`) reusing `SupplierService::createSupplier()` without losing PO state or creating portal accounts, and confirmation-guarded whole-PO supplier switching (one PO = one supplier).
- **Independent Retail Pricing & Actual vs Estimated FIFO Supplier Profitability**: New supplier quotations and FIFO receipts NEVER automatically change `book_editions.price_vnd`. `ProcurementService::analyzeEditionPricing()` computes edition-level weighted-average, highest, latest, and next-FIFO costs with `ceil(reference_cost / (1 - target_margin_decimal))` recommendations; price updates require explicit authorized `PATCH admin.books.editions.price.update` with `AuditLog` and preserve historical orders/invoices. `CommercialReportingService::getSupplierProfitabilityReport()` strictly separates estimated quotation margins from actual realized FIFO gross profit using `order_item_lot_allocations` and deterministic Largest-Remainder integer VND discount allocation (excluding shipping, subtracting returns via `restored_quantity`, isolating unknown cost and unknown supplier).

## 23. Phase 1 Warehouse Location Isolation & Exceptional Stock Operations

All manual inventory operations on `/quan-tri/kho-hang` MUST enforce strict location isolation and structured business provenance:

- **Explicit Concrete Location Required**: Every stock mutation (`receive`, `bulk-receive`, `issue`, `adjust`) MUST target a concrete, active, authorized `branch_id` verified server-side against `AuthorizationService::accessibleCommerceBranchIds()`. `"Tất cả địa điểm"` is strictly a read-only aggregation scope and MUST NEVER silently default to `CENTRAL_WH`.
- **Warehouse-Scoped FIFO Deduction**: `OrderInventoryService::deductFifoFromEditionLots()` MUST filter strictly by `branch_id` and protect `reserved_quantity`; manual stock-out and negative count adjustments can never consume FIFO lots from another warehouse/branch.
- **Supplementary Stock-In vs Procurement**: Manual/bulk stock-in is labeled **"Nhập kho bổ sung"** and restricted to exceptional sources (`opening_balance`, `gift`) with explicit `cost_mode` (`known` integer VND `>= 0` vs `unknown` stored as `unit_cost_vnd = null`, NEVER coercing unknown cost to `0`), no fabricated supplier/PO/GR, and direct guidance to Procurement/Transfer workflows.
- **Non-Commercial Stock-Out ("Xuất kho khác")**: Restricted to structured non-commercial purposes (`damaged` requiring `reference_code`; `gift` / `internal_use` requiring `recipient`), strictly isolated to source warehouse FIFO lots, never generating customer orders, invoices, or commercial sales revenue.
- **Location-Specific Inventory Count Adjustment ("Điều chỉnh kiểm kê")**: Compares `counted_physical_quantity` against the selected branch's recorded physical on-hand stock (`SUM(remaining_quantity)`), rejects counts below `reserved_quantity`, skips zero-delta movements, records structured `branch_id` + `reference_type` on `inventory_movements`, and writes centralized `AuditLog`.
- **Controlled Exceptional Inventory Document Lifecycle (`InventoryDocument`, `InventoryDocumentService`)**:
  - Normal supplier purchasing uses ONE canonical workflow (`/quan-tri/nhap-hang/tao-moi` → `CENTRAL_WH` goods receipt); internal movements use transfer documents (`/quan-tri/dieu-chuyen/tao-moi`). All legacy direct stock-in/out/adjust modals and direct POST bypasses on `/quan-tri/kho-hang/{edition}/*` are retired when `inventory_documents` exists.
  - All exceptional inventory operations (`Phiếu nhập kho đặc biệt`, `Phiếu xuất kho khác`, `Phiếu điều chỉnh kiểm kê`) use one unified multi-line document form (`/quan-tri/chung-tu-kho/tao-moi`) with per-line known/unknown acquisition cost, explicit warehouse selection (`"Chưa chọn kho"` when unselected), and lifecycle `draft → pending_approval → approved → posted` (plus `rejected`/`cancelled`).
  - **Strict Maker-Checker & Exactly-Once Posting**: Document creators cannot approve or reject their own documents (no Super Admin self-approval bypass); inventory mutates ONLY on explicit `post` (`posting_idempotency_key`), revalidating stale counts, reservations, and branch-scoped FIFO lots atomically.














## 24. Phase 1 Finalization & Phase 2 Approved Engineering Lessons

The following durable rules are mandatory across all current and future Book_Store modules:

- **One Canonical Workflow per Business Operation**: Every business operation (procurement receipt, inter-branch transfer, exceptional warehouse document, supplier quotation, retail pricing adjustment) MUST have a single canonical service and workflow. Never maintain parallel legacy mutation paths or obsolete duplicate forms.
- **Shared Forms Across Multiple Entry Points**: When the same domain entity can be created or updated from multiple screens (e.g., supplier quotation on supplier detail and inside PO comparison), share a reusable Blade form partial with identical field names, validation contracts, provenance (`source_type`), history, and `AuditLog` behavior.
- **Frontend/Backend Validation Consistency**: HTML input constraints (`step`, `min`, `max`, `required`) MUST match backend FormRequest/controller validation rules (e.g., `step="1"` for integer VND retail prices such as `157143`).
- **Complete Entry-Point Inventory & Visible Navigation**: Every user-facing operational capability MUST expose clear, permission-aware Vietnamese entry points in all relevant contexts (listing, detail header, card/table rows) without hardcoded unauthorized breadcrumbs or empty sidebar group headings.
- **Fail-Closed Inventory Behavior**: Retired direct stock-mutation endpoints MUST always fail closed regardless of schema state, and exceptional stock mutations MUST require Maker-Checker approval (no self-approval even for Super Admin) and exactly-once posting.
- **Complete Multi-Lot FIFO Provenance**: Outgoing inventory documents consuming multiple FIFO lots MUST persist per-lot `InventoryMovement` records linked directly to the `InventoryDocument` (`reference_type = 'inventory_document'`, `reference_id = document.id`) alongside structured `consumed_lots` and `total_cost_vnd` in `AuditLog`, never relying solely on a single `inventory_lot_id` or aggregate cost.
- **Honest Verification Reporting**: Always distinguish explicitly between automated PHPUnit verification and actual live browser verification; report browser checks as `NOT VERIFIED` whenever Chrome DevTools / browser automation is unavailable.
