# Client-Chart Level Income Correction — Completion Report

**Date:** 2026-11-30  
**Scope:** Safe local fix for post-activation Level Income regression (null `commission_pool` / `commission_days` on Gold/Premium chart plans).  
**Not done:** production DB writes, production plan authorization, historical snapshot rewrite, wallet credits, financial posting, commit, push, deploy.

---

## GO / NO-GO

| Decision | Verdict |
|---|---|
| Local code + migration + tests | **GO** |
| Deploy additive migration + app code (gate false) | **CONDITIONAL GO** after dual review — does **not** authorize correction |
| Authorize `level_income_correction_authorized` / run `financial:correct-client-chart-level-income-plans` | **NO-GO** until written approval |
| Apply purchase remediation (rewrite terms / backfill accruals) | **NO-GO** — preview only |
| Arm wallet posting / scheduler financial | **NO-GO** — intentionally untouched |

---

## 1. Defect (confirmed)

`ClientChartPlanActivation::planPayloadFromChart()` published exact-return ROI plans without `commission_pool` / `commission_days`. New Gold/Premium approvals snapshotted null Level Income fields. Accrual then failed `levelSourceEligible()` and skipped with “commission duration is not approved” (no legacy fallback).

Compounding: `definitionFromIncomeTerm()` always set `commission_days => null`, so even term rows with `commission_base` could not unlock Level Income.

---

## 2. Corrections implemented

### 2.1 Approved definitions restored on chart source

| Package | Code | Pool | Days | Level eligible |
|---|---|---|---|---|
| Gold | DST-ROI-002 | **0.2400** | **400** | yes |
| Premium | DST-TOUR-003 | **2.4000** | **400** | yes |
| Silver / VIP / Diamond | DST-TOUR-001/004/005 | null | null | **no** |

Source: `PackageExactReturn::clientChart()` + `approvedLevelCommission()`.

### 2.2 Activation payload

`planPayloadFromChart()` now always passes `commission_pool`, `commission_days`, and `level_commission_eligible` from the chart row (with approved fallback for Gold/Premium).

### 2.3 Snapshot + resolver

- Additive migration `2026_11_30_180000_add_package_income_term_commission_days.php` adds nullable `package_income_terms.commission_days`.
- `PackageIncomeTermRecorder` snapshots `commission_days` from the resolved plan/definition for **new** approvals only.
- `definitionFromIncomeTerm()` resolves:
  1. term `commission_days` snapshot when present  
  2. else linked immutable plan version `commission_days`  
  3. pool from term `commission_base`, else linked plan pool  
  Never invents from live catalog/legacy for history.

### 2.4 Future-only correction workflow (gated)

| Item | Value |
|---|---|
| Service | `ClientChartLevelIncomeCorrection` |
| Confirm | `correct-client-chart-level-income-plans` |
| Env gate | `DELTASUPPORT_CLIENT_CHART_LEVEL_INCOME_CORRECTION_AUTHORIZED` (default **false**) |
| Command | `financial:correct-client-chart-level-income-plans` (`--preview` default) |
| Preview remediation | `financial:preview-chart-level-income-remediation` |

Correction publishes **new** Gold/Premium plan versions copying active ROI exact-return + `wait_days=9`, then sets approved pools. Does not mutate prior plan rows or historical terms. Silver/VIP/Diamond hard-checked to stay Level-ineligible.

### 2.5 Read-only remediation audit

`remediationAudit()` lists affected post-activation Gold/Premium purchases with:

- purchase id / reference / member  
- missing term/plan commission fields  
- missed accrual dates (vs proposed 400-day window)  
- sample-day eligible beneficiaries + expected amounts  
- `remediation_applied: false`

Does not rewrite snapshots or credit wallets.

---

## 3. Preservation guarantees

| Surface | Status |
|---|---|
| Pre-activation historical purchases / valid snapshots | Untouched |
| Legacy config Gold 0.24×400 / Premium 2.4×400 | Intact |
| ROI wait: chart 9 / legacy config 10 | Intact |
| Referral unlock ladder | Untouched |
| `CommissionPlan::RATE_BY_LEVEL` | Untouched |
| Wallets / ledgers | Untouched by correction |
| Scheduler / posting gates | Untouched |
| Silver / VIP / Diamond Level eligibility | Remains false |

---

## 4. Test evidence

Focused (local):

- `ClientChartLevelIncomeCorrectionTest` — 6 tests  
- `ClientChartPackageRoiImplementationTest`  
- `TourPackageIncomeTest` / `ProductionPackageIncomeTest`  

**Focused batch: 25 passed (432 assertions).**

Coverage includes: new Gold/Premium approvals + snapshots; snapshot-first and linked-plan `commission_days`; Level-1 amount 0.0600 (Gold) / 0.6000 (Premium L1 math); 400-day window; ROI wait 9; historical gate refuse; idempotent accrual; wallet posting gates off; Silver/VIP/Diamond exclusion; remediation audit read-only.

Full suite: see terminal run result appended at completion.

---

## 5. Production impact audit (read-only)

### Affected going forward (until correction authorized)

- New Gold/Premium approvals against **current** defective active plans (null pools) remain Level-ineligible.
- After code deploy alone (gate false): **activation** of *new* chart environments would include pools; **existing** production active versions stay null until correction command runs.

### Affected already (post-activation purchases)

Run on production (read-only):

```bash
cd /home/wwwzeont/deltasupport.online
php artisan financial:preview-chart-level-income-remediation --json
```

Also inspect active plans:

```bash
php artisan tinker --execute="
echo Illuminate\Support\Facades\DB::table('package_plan_versions as ppv')
  ->join('packages as p','p.id','=','ppv.package_id')
  ->whereIn('p.code',['DST-ROI-002','DST-TOUR-003'])
  ->whereColumn('ppv.id','p.active_plan_version_id')
  ->get(['p.code','ppv.id','ppv.version_number','ppv.commission_pool','ppv.commission_days','ppv.wait_days','ppv.roi_daily','ppv.roi_days','ppv.accrual_authority'])
  ->toJson(JSON_PRETTY_PRINT);
"
```

---

## 6. Safe deployment plan

1. Backup production DB.  
2. Deploy code + run migration `2026_11_30_180000_add_package_income_term_commission_days` only.  
3. Keep `DELTASUPPORT_CLIENT_CHART_LEVEL_INCOME_CORRECTION_AUTHORIZED=false`.  
4. Keep `DELTASUPPORT_CLIENT_CHART_ACTIVATION_AUTHORIZED=false` (activation already done).  
5. Run read-only preview commands; capture affected purchase IDs.  
6. Dual-review correction preview JSON.  
7. **Only after written approval:** set correction gate true →  
   `php artisan financial:correct-client-chart-level-income-plans --confirm=correct-client-chart-level-income-plans` → set gate false again.  
8. Verify new Gold/Premium active plans show 0.2400/400 and 2.4000/400 with ROI + wait 9 unchanged.  
9. Purchase remediation remains a **separate** authorized change (immutable terms) — not in this release.

---

## 7. Remediation preview (not applied)

- Identify via `financial:preview-chart-level-income-remediation`.  
- Expected future remediation (requires separate design + approval): authorized snapshot repair and/or purchase re-link to corrected plan version, then controlled missed-date Level accrual with posting gates explicitly approved.  
- Must never rewrite pre-activation history or invent pools for Silver/VIP/Diamond.

---

## 8. Rollback plan

| Layer | Rollback |
|---|---|
| Code deploy only (gate false) | Redeploy previous release; migration column is nullable additive — safe to leave. |
| After correction command | Point `packages.active_plan_version_id` back to prior authorized plan IDs (recorded in AdminActivityLog `applied.before_plan_id`). Do **not** delete plan rows. Historical purchases keep original linked versions. |
| Accruals/wallets | None created by correction command; if a later remediation posted, reverse only with owner-authorized ledger procedure. |

---

## 9. Files changed (exact)

- `app/Support/PackageExactReturn.php`  
- `app/Services/ClientChartPlanActivation.php`  
- `app/Services/PackageIncomeDefinitionResolver.php`  
- `app/Services/PackageIncomeTermRecorder.php`  
- `app/Services/ClientChartLevelIncomeCorrection.php` (new)  
- `app/Models/PackageIncomeTerm.php`  
- `app/Console/Commands/CorrectClientChartLevelIncomePlans.php` (new)  
- `app/Console/Commands/PreviewClientChartLevelIncomeRemediation.php` (new)  
- `config/deltasupport.php`  
- `database/migrations/2026_11_30_180000_add_package_income_term_commission_days.php` (new)  
- `tests/Feature/ClientChartLevelIncomeCorrectionTest.php` (new)  
- `docs/theme-investigation/package-roi-level-income-correction-completion-report.md` (this file)

---

## 10. Explicit non-actions

No production mutation, no plan activation on production, no historical snapshot rewrite, no wallet credit, no financial posting, no commit, no push, no deploy in this pass.
