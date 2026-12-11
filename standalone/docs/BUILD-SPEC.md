# Softkom Operations — build specification
Status: approved to begin development; not released.
## Objectives
Standalone app at proposed app.softkomsolutions.com; WordPress remains marketing and lead acquisition. Initial single organization, tenant-aware design. No additional spend or production changes before validation.
## Architecture
React frontend, Django REST Framework backend, PostgreSQL production database, separate secrets and database. SQLite local development only. Use supported open-source dependencies. Confirm Truehost capacity and runtime compatibility before deployment. Same-origin session authentication with CSRF; no public registration granting privileged roles.
## Functional scope
Admin: CRM, pipeline, service catalogue, proposals, quotations, orders, payments, partner recruitment and vetting, matching, projects, QA, invoices, settlements, recurring contracts, tenders, notifications, reporting and audit.
Customer: own quotes, acceptance, invoices, payment references, projects, deliverables and support.
Partner: own assignments, milestones, submissions, earnings and settlement history; no access to other partners or customer financial terms.
## Commercial state machine
Lead -> qualified -> quote draft -> issued -> accepted -> funded -> allocated -> in progress -> QA -> delivered -> reconciled -> closed. Explicit cancellation and refund paths. No assignment before verified funding; no final settlement without accepted QA and reconciliation. Quote revisions invalidate earlier acceptance. Money stored as integer minor units with explicit currency and tax treatment. No assumed VAT registration. EFT manually reconciled initially; gateway only after credentials and approval. Audit every transition.
## Data and security
Organization, membership, customer, partner, lead, service, quote and lines, order, payment, assignment, milestone, deliverable, invoice, settlement, contract, tender, event and audit entities. Tenant-scoped queries and object authorization; deny by default. Private documents, size/type limits, malware screening before release. No secrets in source. Idempotency keys for imports and payments; transaction locks for financial transitions. POPIA-aware retention and access controls.
## Integration and migration
Inventory existing WordPress CPTs and metadata; map stable source IDs and preserve audit history. Read-only export first, dry-run import, compare counts and monetary totals, test duplicate prevention. Signed lead webhook with timestamp and replay protection; Calendly and email integrations using existing accounts. Keep WordPress operational until reconciled cutover; rollback via routing and database backups. Never migrate passwords directly.
## Delivery gates
1. Foundation: runnable app, database schema, auth, tenant boundaries, CI.
2. CRM/catalogue/quotes and customer portal.
3. Orders/funding/partner onboarding and project delivery/QA.
4. Finance, settlements, subscriptions, tender workflow and reporting.
5. Integration, migration rehearsal, security tests, mobile/accessibility checks.
6. Staging on existing infrastructure, backup/restore rehearsal, live role tests, approved cutover.
## Acceptance
Test cross-tenant denial, unauthorized access, duplicate lead/payment, quote revision, funding gate, QA gate, settlement arithmetic, refund, email delivery, migration reconciliation, mobile layout and rollback. Existing WordPress regression suite is a reference, not evidence of new app readiness. No release until all critical gates pass.
