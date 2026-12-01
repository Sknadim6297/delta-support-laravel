# Historical Missing ROI Entitlement Remediation — Completion Report

**Date:** 2026-12-01  
**Scope:** Targeted remediation for production purchase IDs Silver 28,33–36,38,40,41; Gold 29–32,37,43,45,47; VIP 39,42,44,46. Tour-only 48–51 excluded.  
**Not done:** commit, push, deploy, production gate enablement, production entitlement apply, production missed-ROI posting.

---

## GO / NO-GO

| Decision | Verdict |
|---|---|
| Local code + migration + focused safety verification | **GO** |
| Commit/push verified remediation to `origin/main` | **GO** (gates remain false) |
| Deploy additive migration + app code (gates remain false) | **CONDITIONAL GO** after dual review — does **not** authorize correction or posting |
| Set `roi_entitlement_correction_authorized` / run entitlement command | **NO-GO** until written approval |
| Set `roi_missed_posting_authorized` / run posting command | **NO-GO** until separate written approval |
| Arm scheduler financial / Auto ROI changes | **NO-GO** — intentionally untouched |

---

## 1. Root cause

Empty `package_income_terms` stub rows (null `monthly_amount` / `duration_months`) **lock out** plan-version and legacy ROI fallback. Twenty approved Silver/Gold/VIP purchases therefore resolve to null ROI entitlement and never accrue, even when Gold legacy config exists.

Compounding defect restored in this work: `forPurchase()` must keep that empty-term lock; without it, Gold stubs incorrectly inherit legacy ROI and the audited null set collapses.

Tour-only / Delta Share IDs 48–51 are correctly null and remain excluded.

---

## 2. Exact-return terms (overlay payload)

| Package | Code | Daily | Days | Cap | Final day |
|---|---|---:|---:|---:|---:|
| Silver | DST-TOUR-001 | 0.1111 | 900 | 100.0000 | 0.1211 |
| Gold | DST-ROI-002 | 0.2500 | 800 | 200.0000 | 0.2500 |
| VIP | DST-TOUR-004 | 3.3333 | 600 | 2000.0000 | 3.3533 |

Rounding: `exact_cap_final_day` via `PackageExactReturn::amountForBusinessDate()`. Original first-accrual windows (term snapshot / wait) preserved.

---

## 3. Changes implemented

| Area | Detail |
|---|---|
| Migration | `2026_12_01_160000_create_package_roi_entitlement_corrections_table.php` (short MySQL indexes `proi_ent_corr_*`) |
| Model | `PackageRoiEntitlementCorrection` |
| Resolver | ROI overlay before Level Income overlay; empty-term lock restored; LI overlay does not clobber `roi_entitlement_corrected` source |
| Service | `PackageMissingRoiPurchaseRemediation` — preview / entitlement / posting |
| Config gates (default **false**) | `DELTASUPPORT_ROI_ENTITLEMENT_CORRECTION_AUTHORIZED`, `DELTASUPPORT_ROI_MISSED_POSTING_AUTHORIZED` |
| Safety | Cache lock, `lockForUpdate`, transactional rollback, entitlement wallet fingerprint check, posting spendable reconciliation, accrual idempotency keys `purchaseId\|date`, Unified Wallet (`working`) only |

Immutable `package_income_terms` are never rewritten. Existing Level Income overlays coexist (verified on Gold ID 29 pattern). Valid filled entitlements and Tour-only IDs are not overlaid.

---

## 4. Commands

```bash
# Read-only preview (purchase-wise missed dates/amounts/beneficiaries + aggregates)
php artisan financial:preview-missing-roi-purchase-remediation --as-of=YYYY-MM-DD

# Entitlement overlays only (gate + confirm). No wallet credits.
# DELTASUPPORT_ROI_ENTITLEMENT_CORRECTION_AUTHORIZED=true
php artisan financial:correct-missing-roi-purchase-entitlements --confirm=correct-missing-roi-purchase-entitlements

# Missed ROI posting to Unified Wallet (separate gate + confirm). Fail-closed if eligibility unclear.
# DELTASUPPORT_ROI_MISSED_POSTING_AUTHORIZED=true
php artisan financial:post-missing-roi-missed-accruals --as-of=YYYY-MM-DD --confirm=post-missing-roi-missed-accruals
```

Without `--confirm`, mutate commands emit preview only.

---

## 5. Tests run (local)

```text
PackageMissingRoiPurchaseRemediationTest — 8 passed
ClientChartLevelIncomePurchaseRemediationTest — 6 passed
PackagePurchaseRoiEntitlementAuditTest — 4 passed
```

Coverage includes: gates default false, read-only preview, entitlement idempotency + term preservation, Unified Wallet credit + reconcile, LI/ROI overlay coexistence, Tour-only + valid history untouched, transactional rollback, fail-closed without first accrual, exact final-day math, MySQL index name ≤64, empty-term legacy lock.

---

## 6. Recommended production sequence (after written approvals)

1. Deploy code + migration with both ROI gates **false**.
2. Archive `financial:preview-missing-roi-purchase-remediation --json`.
3. Authorize entitlement gate only → run correct command → re-audit entitlements (expect 20 overlays; 44 valid unchanged; 48–51 still null).
4. Separately authorize posting gate → run post command with explicit `--as-of` → reconcile wallets/ledger/accruals.
5. Leave Auto ROI / scheduler financial arming unchanged unless separately approved.

**Status:** Implementation complete locally. Production financial execution remains **NO-GO**.
