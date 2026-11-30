# Package ROI — Safe Implementation Plan (Phase 5)

**Date:** 2026-11-30  
**Status:** Plan only. **Do not implement, migrate, authorize posting, or deploy** until client decisions in the financial-impact report are recorded in writing.

---

## 1. Goal

Align **future** package purchases with the client-approved chart for Silver / Gold / Premium / VIP / Diamond, while:

- Preserving all existing approved purchase snapshots and legacy Premium 2.5×1000 entitlements.
- Keeping UI, catalog plans, and accrual engine consistent under the chosen rounding policy.
- Enforcing duration and return caps without duplicate credits or historical backfill.
- Avoiding regressions to Level Income, wallets, withdrawals, Tour Only / Delta Share, Associate Commission, or Option B Level Unlock.

---

## 2. Preconditions (client decisions)

Block implementation until written answers exist for:

1. Rounding: **Approach 1** (fixed display daily) vs **Approach 2** (exact total + final-day).  
2. Premium future terms (daily/days/total) and confirmation that historical Premium stays on 2.5×1000.  
3. Whether empty-term null entitlements (20 purchases) stay closed.  
4. Commission pool values for any package leaving `legacy_config`.  
5. Member-facing copy for daily vs monthly vs total return.  
6. Explicit “no posting authorization” until after cutover verification.

---

## 3. Target future plan matrix (pending rounding choice)

### If Approach 1 approved

| Package | Code | Price | Daily | Days | Engine total | Monthly UI (×30) |
|---|---|---:|---:|---:|---:|---:|
| Silver | DST-TOUR-001 | 50 | 0.1100 | 900 | 99.0000 | 3.3000 |
| Gold | DST-ROI-002 | 100 | 0.2500 | 800 | 200.0000 | 7.5000 |
| Premium | DST-TOUR-003 | 500 | 1.4300 | 700 | 1001.0000 | 42.9000 |
| VIP | DST-TOUR-004 | 1000 | 3.3300 | 600 | 1998.0000 | 99.9000 |
| Diamond | DST-TOUR-005 | 5000 | 17.5400 | 570 | 9997.8000 | 526.2000 |

Disclose Total Return marketing vs engine product gaps to client before go-live.

### If Approach 2 approved

| Package | Code | Price | Accrual daily (4dp) | Days | Final day | Cap |
|---|---|---:|---:|---:|---:|---:|
| Silver | DST-TOUR-001 | 50 | 0.1111 | 900 | 0.1211 | 100 |
| Gold | DST-ROI-002 | 100 | 0.2500 | 800 | 0.2500 | 200 |
| Premium | DST-TOUR-003 | 500 | 1.4286 | 700 | 1.4086 | 1000 |
| VIP | DST-TOUR-004 | 1000 | 3.3333 | 600 | 3.3533 | 2000 |
| Diamond | DST-TOUR-005 | 5000 | 17.5439 | 570 | 17.5209 | 10000 |

Store `total_return_cap` on plan versions; accrual uses final-day remainder. Display layer may still show client display dailies/monthlies as marketing fields if approved.

---

## 4. Versioned cutover design (future purchases only)

1. **Publish new `package_plan_versions`** for each affected package (immutable new version; do not edit historical versions).  
2. Set `accrual_authority=1` only after admin authorize workflow (`PackagePlanAdministration::authorizeAccrualPlan`).  
3. Switch `packages.income_source` to `database` **only** when the new version is the intended accrual source.  
   - Critical for Premium: today `legacy_config` forces 2.5×1000 regardless of published 1.42/700 plan.  
4. New approvals call `PackageIncomeTermRecorder` → snapshot new terms.  
5. Existing `package_income_terms` rows remain untouched.  
6. Do **not** merge `original_tour_plan` INR÷104 candidates (0.1058 / 0.2404 / 1.3654 / …) — those are a different proposal than the latest client chart.

### Premium-specific exit from legacy

| Step | Action |
|---|---|
| A | Publish authorized Premium plan matching chosen Approach 1 or 2 |
| B | Flip `DST-TOUR-003.income_source` → `database` after authority |
| C | Update `TourPackageIncomeActivation` hard assert (today requires 2.5000/1000/2.4000/400) |
| D | Update `FinancialActivationGuard` Premium asserts similarly (or gate legacy-only when income_source still legacy) |
| E | Leave existing Premium purchases on legacy resolution (no term row → legacy; do not insert empty terms) |
| F | Keep `tour_posting_authorized=false` until separate posting approval |
| G | Decide commission_pool for future Premium (legacy 2.40/400 vs chart-silent) |

Gold may remain on `legacy_config` if rates stay 0.25/800, or move to database for consistency.

---

## 5. Required code / config fixes

| Priority | Area | Files | Change |
|---|---|---|---|
| P0 | Premium legacy conflict | `config/deltasupport.php` | Document chart; keep legacy map until DB cutover; do not silent-replace |
| P0 | Tour activation guard | `app/Services/TourPackageIncomeActivation.php` | Stop hard-failing non-2.5/1000 once new Premium plan authorized; validate against active authorized version |
| P0 | Financial guard | `app/Services/FinancialActivationGuard.php` | Same — legacy asserts only while income_source=legacy_config |
| P0 | Accrual final-day (Approach 2 only) | `app/Services/PackageIncomeAccrual.php`, `PackagePlanVersion`, migrations for `total_return_cap` / policy flag | Post remainder on last day; never exceed cap; idempotent keys unchanged |
| P1 | Plan admin | `app/Services/PackagePlanAdministration.php`, Admin package form | Accept chart fields; show engine vs marketing totals; prevent unauthorized publish from going live |
| P1 | Display consistency | `app/Support/PackageReturnDisplay.php`, admin/member blades | Single source for daily/monthly/total; optional marketing vs accrual dual fields |
| P1 | Member UI | `resources/views/member/packages/explore.blade.php`, `show.blade.php` | Show structured ROI consistent with authorized definition |
| P1 | Admin UI | `resources/views/admin/packages/*` | Effective income vs published plan clearly labeled (Premium case) |
| P2 | Diagnosis | `ProductionPackageRoiDiagnosis.php`, `OriginalTourPlanComparison.php` | Distinguish client chart vs INR candidate vs legacy |
| P2 | Docs / comments | `config/deltasupport.php` header comments | Stop implying Premium chart is 2.5/1000 after cutover |
| — | Do not touch | Level Unlock Option B, Associate Commission, Delta Share ROI, wallet withdrawal rules, `RoiGenerationService` (legacy investments) | Regression guard |

---

## 6. Safety invariants (tests must prove)

1. Existing purchase snapshots unchanged after publishing new versions.  
2. Empty-term purchases remain null (no silent catalog inheritance).  
3. Historical Premium continues at 2.5×1000 until natural window end.  
4. New approvals after cutover snapshot the new plan only.  
5. Daily accrual idempotent (`idempotency_key` / business date).  
6. Duration window = first accrual + days − 1; no restart on Tour activation.  
7. Approach 2: cumulative credits == `total_return_cap`; never exceed.  
8. Approach 1: each day posts exact display daily; count stops at `roi_days`.  
9. Auto ROI OFF or financial flags OFF ⇒ no wallet credit.  
10. Scheduler compatibility: `financial:daily` / package income commands respect arm + Tour auth + Auto ROI.  
11. Delta Share / Tour Only remain without daily ROI.  
12. Level Income / commission percentages unchanged.  
13. No historical backfill command introduced as a side effect.  
14. No duplicate ROI credits on re-run.

---

## 7. Automated test plan (to add after approval)

| Test file (proposed) | Coverage |
|---|---|
| `tests/Feature/ClientChartPackagePlanFutureOnlyTest.php` | All five packages: publish + authorize + new purchase snapshots match chosen approach |
| Extend `PackageAutoRoiAuthorizationAndHistoricalProtectionTest` | Historical Premium 2.5/1000 + empty-term locks survive chart publish |
| Extend `PackageIncomeAccrualTest` | Idempotent daily credit; expiry after N days; Approach 2 final-day remainder |
| Extend `SilverPackagePlanCorrectionTest` / VIP / Diamond | Catalog correction does not rewrite old terms |
| Extend `TourPackageForwardOnlyActivationTest` | Activation floor + new Premium terms without rewriting history |
| Extend `ProductionPackageRoiPlanPrepTest` | Client chart ≠ INR candidates; Premium legacy still documented until cutover |
| Rounding unit tests | Exact math tables from financial-impact report |
| Scheduler / `PackageAutoRoiProductionCompatibilityTest` | Flags off ⇒ no credit; flags on ⇒ one credit per business date |

Do not mark tests green by enabling production posting env flags.

---

## 8. Deployment steps (after code + client approval)

1. Deploy code that supports versioned plans + (if Approach 2) final-day accrual — **posting still off**.  
2. On production, run read-only comparison commands from `package-roi-production-comparison.md` and archive output.  
3. Admin: publish new plan versions with approved numbers; **do not** authorize accrual until dual-control review.  
4. Authorize accrual plans; switch Premium `income_source` to database when ready.  
5. Smoke: create **test** purchase in non-prod (or tightly controlled staging) — verify snapshot.  
6. Verify existing Premium / Gold entitlements unchanged via resolver dump.  
7. Only then consider separate written approval for Tour posting / financial arm — **out of scope of chart cutover alone**.  
8. Monitor first N business dates of new-plan accruals; no backfill.

### Explicitly forbidden during cutover

```text
php artisan migrate --force          # unless additive approved migration for total_return_cap
UPDATE package_income_terms ...
UPDATE package_roi_accruals ...
php artisan financial:daily ...      # until posting approved
php artisan financial:recover-* ...
Enabling DELTASUPPORT_ASSOCIATE_COMMISSION_POSTING
Changing Option B Level Unlock settings
```

---

## 9. Affected file checklist (implementation inventory)

```
config/deltasupport.php
app/Services/PackageIncomeAccrual.php
app/Services/PackageIncomeDefinitionResolver.php
app/Services/PackageIncomePolicy.php
app/Services/PackageIncomeTermRecorder.php
app/Services/PackagePlanAdministration.php
app/Services/TourPackageIncomeActivation.php
app/Services/FinancialActivationGuard.php
app/Services/ProductionPackageRoiDiagnosis.php
app/Services/OriginalTourPlanComparison.php
app/Models/PackagePlanVersion.php
app/Models/Package.php
app/Support/PackageReturnDisplay.php
app/Http/Controllers/Admin/PackageController.php
resources/views/admin/packages/form.blade.php
resources/views/admin/packages/index.blade.php
resources/views/admin/packages/show.blade.php
resources/views/member/packages/explore.blade.php
resources/views/member/packages/show.blade.php
database/migrations/* (only if Approach 2 needs total_return_cap / rounding_policy columns)
tests/Feature/*Package*Roi*.php and related accrual tests
docs/theme-investigation/package-roi-*.md (update after cutover)
```

---

## 10. Exit criteria

- Production comparison table filled with live results.  
- Client decisions recorded.  
- Future purchases on all five packages match approved policy.  
- Existing entitled liability and credits unchanged by cutover.  
- Admin effective income, member UI, and accrual definitions agree for new plans.  
- Automated tests covering §6 green in CI.  
- Financial posting still require separate explicit authorization.
