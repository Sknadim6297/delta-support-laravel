# Package ROI — Client Chart Audit (Phase 1)

**Date:** 2026-11-30  
**Scope:** Local codebase + local DB `delta_support_server` (production-shaped mirror)  
**Constraint:** Audit and plan only. No migrations, posting, authorization changes, commits, or production writes.

**Client-approved chart (source of truth for this audit):**

| Package | Price USDT | Months | Days | Total Return USDT | Display Daily ROI | Display Monthly ROI |
|---|---:|---:|---:|---:|---:|---:|
| Silver | 50 | 30 | 900 | 100 | 0.11 | 3.33 |
| Gold | 100 | 27 | 800 | 200 | 0.25 | 7.50 |
| Premium | 500 | 24 | 700 | 1000 | 1.43 | 42.85 |
| VIP | 1000 | 20 | 600 | 2000 | 3.33 | 100.00 |
| Diamond | 5000 | 19 | 570 | 10000 | 17.54 | 526.31 |

Package codes in system: Silver `DST-TOUR-001`, Gold `DST-ROI-002`, Premium `DST-TOUR-003`, VIP `DST-TOUR-004`, Diamond `DST-TOUR-005`. Tour-only `DST-RY-006` (Delta Share) is out of chart ROI scope.

---

## 1. Catalog packages (local)

| ID | Code | Name | Type | Price | Active | ROI eligible | Level eligible | income_source | Auto ROI |
|---:|---|---|---|---:|---|---|---|---|---|
| 3 | DST-TOUR-001 | SILVER PACKAGE | tour_roi | 50 | yes | yes | yes | **database** | ON |
| 2 | DST-ROI-002 | GOLD PACKAGE | tour_roi | 100 | yes | yes | yes | **legacy_config** | ON |
| 4 | DST-TOUR-003 | PREMIUM PACKAGE | tour_roi | 500 | yes | yes | yes | **legacy_config** | ON |
| 1 | DST-TOUR-004 | VIP PACKAGE | premium_tour_roi | 1000 | yes | yes | yes | **database** | ON |
| 5 | DST-TOUR-005 | DIAMOND PACKAGE | tour_roi | 5000 | yes | yes | yes | **database** | ON |
| 6 | DST-RY-006 | DELTA SHARE | tour | 50 | yes | **no** | yes | legacy_config | OFF |

Prices match the client chart for all five ROI packages.

---

## 2. Three conflicting definition layers

Displayed admin plan values, live accrual definitions, and the client chart are **not** the same system.

### 2.1 Live financial engine (`config/deltasupport.php` → `package_income.packages`)

| Code | roi_daily | roi_days | Product | Notes |
|---|---:|---:|---:|---|
| DST-ROI-002 | 0.2500 | 800 | 200.0000 | Matches client Gold |
| DST-TOUR-003 | **2.5000** | **1000** | **2500.0000** | **Conflicts** with client Premium (1.43 / 700 / 1000) |
| DEMO-COAST / DEMO-HILLS | mirrors Gold / Premium legacy | — | — | Demo only |

Silver, VIP, Diamond: **absent** from legacy config.

`definition_source_policy` = `legacy_config_preferred`.  
`PackageIncomeDefinitionResolver::forPackageCode` honors `packages.income_source`:

- `legacy_config` → config row wins (Gold, Premium).
- `database` → published plan with `accrual_authority=1` (Silver, VIP, Diamond).

### 2.2 Published `package_plan_versions` (admin / future-purchase UI)

| Code | Plan ID | Ver | roi_daily | roi_days | Product | accrual_authority | vs client |
|---|---:|---:|---:|---:|---:|---|---|
| DST-TOUR-001 | 14 | 3 | 0.1100 | 900 | 99.0000 | **1** | Daily/days match display; total product ≠ 100 |
| DST-ROI-002 | 6 | 1 | 0.2500 | 800 | 200.0000 | **0** | Matches chart; authority off (engine still uses legacy) |
| DST-TOUR-003 | 7 | 1 | **1.4200** | 700 | 994.0000 | **0** | Days match; daily **1.42** ≠ client **1.43**; engine ignores (legacy 2.5/1000) |
| DST-TOUR-004 | 8 | 1 | 3.3300 | 600 | 1998.0000 | **1** | Display match; product ≠ 2000 |
| DST-TOUR-005 | 12 | 3 | 17.5400 | 570 | 9997.8000 | **1** | Display match; product ≠ 10000 |
| DST-RY-006 | 15 | 6 | null | null | — | 0 | Tour only — correct |

Superseded versions exist for Silver (2), Diamond (2), Delta Share (5). Only one published plan per package.

### 2.3 Inactive `original_tour_plan` candidates (INR÷104 proposal)

`active=false`, `applies_to_new_purchases=false`. Not used by accrual.

| Code | Candidate daily | Days | ≠ client display |
|---|---:|---:|---|
| DST-TOUR-001 | 0.1058 | 900 | client 0.11 |
| DST-ROI-002 | 0.2404 | 800 | client 0.25 |
| DST-TOUR-003 | 1.3654 | 700 | client 1.43 |
| DST-TOUR-004 | 3.2019 | 600 | client 3.33 |
| DST-TOUR-005 | 16.8654 | 570 | client 17.54 |

**Finding:** The latest client chart is **not** the INR/104 candidate set. Display dailies match INR daily÷100 style (11→0.11, 142→1.42/1.43, 1754→17.54), while monthly/display figures are roundings of `total_return ÷ days` (see financial-impact report).

### 2.4 Resolver catalog output (authoritative for NEW snapshots when income_source allows)

| Code | Resolved | Source |
|---|---|---|
| DST-TOUR-001 | 0.1100 / 900 | database_plan_version #14 |
| DST-ROI-002 | 0.2500 / 800 + commission 0.24/400 | legacy_config |
| DST-TOUR-003 | **2.5000 / 1000** + commission 2.40/400 | legacy_config |
| DST-TOUR-004 | 3.3300 / 600 | database_plan_version #8 |
| DST-TOUR-005 | 17.5400 / 570 | database_plan_version #12 |
| DST-RY-006 | null | — |

---

## 3. Waiting period and income start

| Item | Value |
|---|---|
| Config `wait_days` | **10** |
| Timezone | Asia/Kolkata |
| Start rule (plans) | `approval_plus_wait_days` |
| End rule (plans) | `first_accrual_plus_duration_minus_one` |
| Client chart months | Display convention ≈ days/30 (30/27/24/20/19); **not** a separate monthly payment stream |

`PackageReturnDisplay::DAYS_PER_MONTH_DISPLAY = 30` — monthly UI = daily × 30.

---

## 4. ROI eligibility and financial posting authorization

| Control | Local value | Effect |
|---|---|---|
| `package_income.enabled` | **false** | Legacy accrue flag off |
| `tour_posting_authorized` | **false** | Tour posting not authorized |
| Auto ROI per package | ON for five ROI packages | Schedules eligibility only; does not by itself credit |
| Financial arm / daily posting | Separate FinancialControls path | Must not be assumed armed by this audit |
| Premium activation floor | `activation_required_packages` includes DST-TOUR-003 | Forward-only Tour activation date still required for Premium posting path |

Accrual uses `definitionForPurchase` (snapshot / plan version / legacy). Catalog mismatch does not rewrite historical entitlements.

---

## 5. Purchase counts (local mirror)

| Package | Approved | Pending | Rejected | With plan version | Without plan version |
|---|---:|---:|---:|---:|---:|
| Silver DST-TOUR-001 | 12 | 0 | 0 | 4 | 8 |
| Gold DST-ROI-002 | 40 | 0 | 0 | 0 | 40 |
| Premium DST-TOUR-003 | 3 | 0 | 0 | 0 | 3 |
| VIP DST-TOUR-004 | 4 | 0 | 0 | 0 | 4 |
| Diamond DST-TOUR-005 | 0 | 0 | 0 | — | — |
| Delta Share DST-RY-006 | 4 | 0 | 0 | 0 | 4 |

**Distinct members with ≥1 approved ROI-tier purchase:** **50**  
**Approved ROI-tier purchases:** **59**

---

## 6. Income snapshots (`package_income_terms`)

Schema stores daily ROI in `monthly_amount` and duration days in `duration_months` (legacy column names).

| Cohort | Count | ROI fields |
|---|---:|---|
| Empty stub terms (null ROI) | 23 | No entitlement from term; **blocks** legacy fallback when row exists (Gold 8 + Silver 7 + VIP 4 + Share 4) |
| Gold legacy / snapshot filled | 8 filled (+ 24 entitled via legacy with no term row) | 0.2500 / 800 |
| Silver purchase_plan_version snapshots | 4 filled (+ 1 approved with no term row) | 0.1100 / 900 (plan #14) |
| Premium | 0 term rows | All 3 resolve via legacy_config 2.5/1000 |
| Delta Share stubs | 4 | Tour only |

### Purchase entitlement matrix (`PackageIncomeDefinitionResolver::forPurchase`)

| Package | Entitlement | Count |
|---|---|---:|
| Gold | legacy_config 0.25/800 | 24 |
| Gold | purchase_snapshot 0.25/800 | 8 |
| Gold | **NULL** (empty term lock) | **8** |
| Silver | purchase_snapshot 0.11/900 | 4 |
| Silver | **NULL** (no snapshot / no plan / no legacy) | **8** |
| Premium | legacy_config **2.5/1000** | **3** |
| VIP | **NULL** | **4** |
| Diamond | — | 0 |

**Critical:** Eight Gold purchases have empty `package_income_terms` rows and therefore resolve to **null** (engine will not accrue), even though Gold legacy config exists. Eight Silver and four VIP approved purchases also have **no ROI entitlement**.

---

## 7. Actual ROI credited (`package_roi_accruals`)

| Package | Credits | Amount USDT | Purchases with ≥1 credit | Business date range |
|---|---:|---:|---:|---|
| Gold DST-ROI-002 | 269 | 67.2500 | 22 | 2026-11-11 → 2026-11-27 |
| Premium DST-TOUR-003 | 28 | 70.0000 | 2 | 2026-11-14 → 2026-11-27 |
| Silver / VIP / Diamond | 0 | 0 | 0 | — |

Premium credits are **2.5000/day** (legacy), not 1.43/day.

### Remaining liability under **current** entitled purchases only

| Metric | USDT |
|---|---:|
| Entitled max (fixed daily × days, no separate cap) | 14,296.0000 |
| Credited | 137.2500 |
| Remaining | **14,158.7500** |

Breakdown of entitled max: Gold 32×200 = **6,400**; Silver 4×99 = 396; Premium 3×2,500 = **7,500** (total 14,296).

---

## 8. Admin vs member UI vs engine

| Surface | Source | Premium shows | Silver/VIP/Diamond |
|---|---|---|---|
| Admin plan form | Published plan fields | 1.4200 / 700 | Chart-like display dailies |
| Admin index monthly/total | `PackageReturnDisplay` = daily×30 / daily×days | 42.6000 / 994.0000 | Product ≠ client total except Gold |
| Admin “effective income” | Resolver / policy | **2.5000 / 1000** | Database authorized plans |
| Member package show | `PackageIncomePolicy::definition` → resolver | **2.5000 / 1000** when configured | Shows engine definition when non-null; otherwise “no income stored” |
| Accrual engine | `definitionForPurchase` | Historical Premium = **2.5/1000** | Only when snapshot/plan/legacy exists |

**Verdict:** Admin configuration, member UI, and financial engine are **not consistently aligned** for Premium (and partially for Silver/VIP/Diamond totals). Gold daily/days align across layers.

---

## 9. What matches / incorrect / missing

### Matches
- Package prices (50 / 100 / 500 / 1000 / 5000).
- Gold live engine daily and days (0.25 / 800) and total product 200.
- Silver / VIP / Diamond **published** display dailies and day counts vs client display columns (except Premium daily 1.42 vs 1.43).
- Wait days = 10; timezone Asia/Kolkata.
- Delta Share has no daily ROI.
- Versioned plans for future purchases; snapshots immutable by model guards.

### Incorrect
- Premium **engine** still 2.5000 × 1000 (= 2500) vs client 1.43 × 700 (= display) / total 1000.
- Premium **published plan** 1.4200 (not 1.43) and `accrual_authority=0`; `income_source` still `legacy_config`.
- Admin/member total/monthly computed as daily×days / daily×30 → diverge from client Total Return / Monthly columns (Silver −1, Premium display +1 or plan −6, VIP −2, Diamond −2.2).
- Client “Months” 27/24 for Gold/Premium ≠ `totalMonthsDisplay` (26.66 / 23.33).

### Missing
- No stored `total_return_cap` / final-day adjustment in plan or accrual.
- No client-chart version code activated for future purchases.
- No ROI entitlement for 8 Silver + 4 VIP + 8 empty-term Gold approved purchases.
- Diamond has zero purchases (catalog only).
- Member cards rely on free-text `benefits` for marketing; structured ROI alert only when `incomeRule` non-null.
- Associate Commission engine remains separate and must stay inactive per standing rules.

---

## 10. Affected files (read-only inventory for later implementation)

| Area | Paths |
|---|---|
| Config | `config/deltasupport.php` (`package_income`, `original_tour_plan`) |
| Resolver / policy | `app/Services/PackageIncomeDefinitionResolver.php`, `PackageIncomePolicy.php` |
| Accrual | `app/Services/PackageIncomeAccrual.php`, `PackageIncomeTermRecorder.php` |
| Plans | `app/Models/PackagePlanVersion.php`, `app/Services/PackagePlanAdministration.php` |
| Display | `app/Support/PackageReturnDisplay.php`, admin/member package blades |
| Controllers | `app/Http/Controllers/Admin/PackageController.php`, `Member/CatalogController.php` |
| Tests | `ProductionPackageRoiPlanPrepTest`, `TourPackageIncomeTest`, `SimplePackageAutoRoiTest`, `SilverPackagePlanCorrectionTest`, `ProductionPackageIncomeTest` |

---

## 11. Probe artifacts (local, disposable)

- `storage/app/_package_roi_audit_probe.php`
- `storage/app/_package_roi_audit_probe2.php` / `_out.txt`
- `storage/app/_package_roi_audit_probe3.php` / `_out.txt`
- `storage/app/_package_roi_audit_probe4.php` / `_out.txt`

Do not deploy these probes. Delete after client review if desired.
