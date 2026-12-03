# INHALIQ Production Analytics & Conversion Tracking Activation Runbook

## 1. Architecture Ownership & Provider Gate
The storefront supports two backend providers controlled by `BACKEND_PROVIDER` / `NEXT_PUBLIC_BACKEND_PROVIDER`:

- **`original` (This Laravel Backend):** Owns storefront catalog, `/api/orders`, `/api/leads/capture`, `/api/telemetry/pageview`, `/api/integrations/tracking`, payment transitions (`Order::recalculatePaymentStatus()`), refunds (`RefundAdjustmentService`), and server-side conversion dispatches (`ConversionDispatcherService`).
- **`senior` (`SENIOR_API_BASE_URL` external host):** Owns storefront `/checkout/order-save`, `/checkout/lead`, `/order/{id}`, and `/init-settings`. While `SeniorApiAdapter` forwards attribution, click IDs, consent flags, and lead fields, **the external Senior API host is outside this repository**—it does not run this repo's `ConversionDispatcherService` or `TelemetryController` unless ported on that server, or the storefront is configured with `NEXT_PUBLIC_BACKEND_PROVIDER="original"`.

Admin Backoffice (`/admin/*`), Order Management, Refunds, and Conversion Diagnostics always target `NEXT_PUBLIC_API_URL` (this Laravel backend).

---

## 2. Individual Review of Pending Migrations on Production (`ecommerce`)

Never run `php artisan migrate --force` blindly before backing up `ecommerce` and reviewing all 13 currently pending migrations:

| Batch / Scope | Migration File | Purpose & Impact |
| :--- | :--- | :--- |
| Phase 5 P2P | `2026_12_01_100001_phase5_1_p2p_foundation_hardening_and_coa` | P2P supplier COA & foundation hardening |
| Phase 5 P2P | `2026_12_01_200001_create_supplier_invoices_tables` | Supplier invoice & matching tables |
| Phase 5 P2P | `2026_12_01_300001_upgrade_supplier_payments_and_allocations` | Supplier payments & bill allocations |
| Phase 5 P2P | `2026_12_01_400001_create_purchase_returns_and_supplier_adjustments_tables` | Purchase returns & supplier adjustments |
| Phase 6 ERP | `2026_12_02_100001_phase6_1_fiscal_period_governance` | Fiscal period governance controls |
| Phase 6 ERP | `2026_12_02_200001_phase6_4_expense_coa_and_bank_attribution` | Expense COA & bank attribution columns |
| Phase 6 ERP | `2026_12_02_300001_phase6_2_bank_reconciliation_and_control_center` | Bank reconciliation & control tables |
| Phase 6 ERP | `2026_12_02_400001_create_stocktake_and_inventory_adjustment_tables` | Physical stocktake & inventory adjustment tables |
| Analytics A2 | `2026_12_03_000001_phase_a2_expand_orders_and_sessions_attribution` | Nullable first/last-touch & click IDs on `orders` / `traffic_sessions` |
| Analytics A2 | `2026_12_03_000002_phase_a2_add_attribution_to_leads_table` | Nullable attribution columns on `leads` |
| Analytics A3 | `2026_12_03_000003_phase_a3_add_device_and_ga_fields_to_orders_and_sessions` | Nullable `device_type`, `os`, `browser`, `ga_client_id`, `ga_session_id` |
| Analytics A4 | `2026_12_03_000004_phase_a4_add_consent_flags_to_orders_table` | Nullable `analytics_consent`, `marketing_consent`, `fbp` on `orders` |
| Analytics A4 | `2026_12_03_000005_phase_a4_create_conversion_dispatches_table` | Persistent `conversion_dispatches` idempotency & recovery ledger |

Verify database backup before running targeted `--path=...` or gated release migrations.

---

## 3. Queue Worker & Scheduler Deployment

Because `QUEUE_CONNECTION=database` is active, production **must** run:
1. **Queue Worker:**
   `php artisan queue:work database --queue=tracking,default --tries=4 --backoff=30,120,600 --sleep=3 --timeout=30 --max-time=3600`
2. **Scheduler:**
   `php artisan schedule:work` (or system cron `* * * * * cd /path/to/backend && php artisan schedule:run >> /dev/null 2>&1`), which executes `analytics:retry-conversions` every 5 minutes to recover stale `pending` (>2m) or retryable `failed` rows.

Templates provided:
- `backend/Procfile` (Railway / PaaS separate Web, Worker, Scheduler processes)
- `backend/deploy/supervisor-analytics.conf` (Ubuntu/Debian Supervisor group)

Note: Keep `backend/nixpacks.toml` strictly for the web process and deploy dedicated worker & scheduler services in Railway/Supervisor pointing to `backend/Procfile` commands.

---

## 4. Production Activation Checklist

1. **TLS / CA Verification:** Confirm `php -r "echo openssl_get_cert_locations()['default_cert_file'];"` points to a valid CA bundle so outbound HTTPS calls to `https://www.google-analytics.com` and `https://graph.facebook.com` succeed without SSL errors.
2. **Environment Variables:** Verify `APP_ENV=production`, `QUEUE_CONNECTION=database`, `META_GRAPH_API_VERSION=v26.0`, `ANALYTICS_QUEUE_NAME=tracking`, `ANALYTICS_MAX_ATTEMPTS=4`, and `NEXT_PUBLIC_BACKEND_PROVIDER` / `NEXT_PUBLIC_API_URL`.
3. **Database Backup & Migrations:** Take snapshot of `ecommerce`, then apply reviewed migrations.
4. **Start Worker + Scheduler:** Confirm active `inhaliq-tracking-worker` and `inhaliq-scheduler` heartbeat.
5. **Test-Mode Verification:**
   - **GA4:** Configure `measurement_id` + `api_secret`, set `is_test_mode=true` and `settings.debug_mode=true`, click **Verify** in Admin → Integrations (confirm `/debug/mp/collect` returns zero `validationMessages`). Enable **Avoid Double GA4 Tagging** if GTM already triggers a GA4 tag.
   - **Meta Pixel / CAPI:** Configure `pixel_id`, `access_token`, and temporary `test_event_code`, set `is_test_mode=true`, click **Verify**, and confirm event receipt in Meta Events Manager **Test Events**.
6. **Live Switch-Over:** Place one internal consented test order (pending COD `OrderPlaced` → collect payment `Purchase` → partial refund), confirm deduplication in GA4 Realtime & Meta Test Events, clear `test_event_code`, turn off `is_test_mode` and `debug_mode`, and monitor **Admin → Integrations → Server-Side Conversion Diagnostics**.
