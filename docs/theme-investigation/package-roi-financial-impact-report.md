# Package ROI — Financial Impact & Rounding Report (Phases 3–4)

**Date:** 2026-11-30  
**Constraint:** Analysis only. No rounding policy selected or activated. No historical recalculation.

---

## 1. What “Total Return” and “Monthly ROI” mean

| Question | Finding |
|---|---|
| Does Total Return include principal? | **Marketing total = 2 × package price** (100, 200, 1000, 2000, 10000). The accrual engine does **not** repay principal as a separate ledger line; it only posts flat daily ROI credits. If Approach 2 is adopted, cumulative ROI credits alone equal the chart Total Return. |
| Is Monthly ROI a separate payment? | **No.** It is a **30-day illustration** (`PackageReturnDisplay::DAYS_PER_MONTH_DISPLAY = 30` → monthly display = daily × 30). Client “Months” columns (30/27/24/20/19) are days÷30 style labels, not calendar-month installments. |
| Does the engine enforce a hard return cap today? | **No.** Cap is implicitly `roi_daily × roi_days` via day-count window + accrual row count. There is no separate `total_return_cap` column and **no final-day adjustment**. |

---

## 2. Display daily vs exact total ÷ days

Client display dailies are **rounded presentation**, not always exact `total ÷ days`:

| Package | Total ÷ Days (exact) | Client display daily | Display × Days | Client Total | Gap (Total − display×days) |
|---|---:|---:|---:|---:|---:|
| Silver | 0.1111… | 0.11 | 99.00 | 100 | **+1.00** (display underpays if used raw) |
| Gold | 0.2500 | 0.25 | 200.00 | 200 | **0** |
| Premium | 1.4285… | 1.43 | 1001.00 | 1000 | **−1.00** (display overpays if used raw) |
| VIP | 3.3333… | 3.33 | 1998.00 | 2000 | **+2.00** |
| Diamond | 17.5438… | 17.54 | 9997.80 | 10000 | **+2.20** |

Client monthly figures match `round((total÷days)×30, 2)` (e.g. Premium 42.85), **not** always `display_daily × 30` (Premium would be 42.90).

Local published Premium plan uses **1.4200** (not 1.43) → product 994 (−6 vs 1000).

---

## 3. Approach 1 — Fixed daily ROI exactly as client display

**Rule:** Store and accrue the chart display daily at 4dp every day for `roi_days` days. No final-day tweak.

| Package | Daily | Days | Engine total | Client Total | Per-purchase gap |
|---|---:|---:|---:|---:|---:|
| Silver | 0.1100 | 900 | 99.0000 | 100 | −1.00 to member |
| Gold | 0.2500 | 800 | 200.0000 | 200 | 0 |
| Premium | 1.4300 | 700 | 1001.0000 | 1000 | **+1.00 over client** |
| VIP | 3.3300 | 600 | 1998.0000 | 2000 | −2.00 to member |
| Diamond | 17.5400 | 570 | 9997.8000 | 10000 | −2.20 to member |

**Pros:** Matches what members see as “Daily ROI”; trivial engine change (already flat daily).  
**Cons:** Marketed Total Return is wrong for 4 of 5 packages; Premium slightly over-credits; no hard cap field.  
**Net per one-of-each future set:** engine sum = 99 + 200 + 1001 + 1998 + 9997.80 = **13,295.80** vs client sum **13,300.00** (−4.20 overall: Silver/VIP/Diamond underpay more than Premium overpays).

**Current local Silver/VIP/Diamond plans already follow Approach 1 display dailies** (0.11 / 3.33 / 17.54).

---

## 4. Approach 2 — High-precision total ÷ duration + deterministic final-day adjustment

**Rule:** Round `total_return ÷ roi_days` half-up to 4dp for days 1…N−1; final day = `total_return − (N−1)×rounded_daily` so cumulative equals the chart Total Return exactly.

| Package | Exact daily | Round-4 daily | Days 1…N−1 sum | Final day | Cumulative |
|---|---:|---:|---:|---:|---:|
| Silver | 0.111111111111 | 0.1111 | 99.8790 | **0.1211** | 100.0000 |
| Gold | 0.250000000000 | 0.2500 | 199.7500 | 0.2500 | 200.0000 |
| Premium | 1.428571428571 | 1.4286 | 998.5914 | **1.4086** | 1000.0000 |
| VIP | 3.333333333333 | 3.3333 | 1996.6467 | **3.3533** | 2000.0000 |
| Diamond | 17.543859649122 | 17.5439 | 9982.4791 | **17.5209** | 10000.0000 |

**Note:** Without final-day adjustment, round-4×days alone still misses the cap slightly (Silver −0.01, Premium +0.02, VIP −0.02, Diamond +0.023). Final-day adjustment is required for exact caps.

**Pros:** Honors marketed Total Return; deterministic; auditable.  
**Cons:** Display daily on cards may differ from posted daily (e.g. show 0.11 but pay 0.1111 / final 0.1211); requires accrual + plan schema support (`total_return_cap`, final-day flag); needs client UX wording approval.

**If fixed round-4 daily is used WITHOUT final-day adjustment**, Premium would overshoot by 0.02 and Diamond by 0.023 per purchase.

---

## 5. Comparison to live Premium legacy

| Scenario | Daily | Days | Total liability / purchase |
|---|---:|---:|---:|
| Live legacy (current engine) | 2.5000 | 1000 | **2500.0000** |
| Approach 1 client display | 1.4300 | 700 | 1001.0000 |
| Approach 2 exact cap | ~1.4286 + final | 700 | **1000.0000** |
| Published unused plan | 1.4200 | 700 | 994.0000 |
| Inactive INR÷104 candidate | 1.3654 | 700 | 955.7800 |

**Per existing Premium purchase, legacy exceeds client chart total by 1,500 USDT** (2500 − 1000). Across 3 approved Premium purchases: **+4,500 USDT** vs chart if legacy terms are kept for life of those purchases.

Already credited on Premium (local): 70.0000 @ 2.5000/day (28 rows, 2 purchases).

---

## 6. Existing purchase protection (Phase 4)

### Hard rules already in code (must preserve)

- `PackageIncomeTerm` is immutable (update/delete throw).
- `forPurchase` never falls back to a later catalog for empty-term rows (locks null ROI).
- Historical Gold/Premium without terms can still resolve via legacy config only when **no** empty term row exists.
- Plan publish/authorize paths are designed for **future** approvals.
- Standing project constraints: do not reverse/duplicate wallet credits; do not change Option B Level Unlock; do not activate Associate Commission; do not change Delta Share / Tour Only eligibility; no automatic financial posting authorization.

### Local entitled vs null cohorts

| Package | Approved | Entitled | Null entitlement | Entitled max liability |
|---|---:|---:|---:|---:|
| Silver | 12 | 4 | 8 | 396.0000 |
| Gold | 40 | 32 | 8 | 6,400.0000 |
| Premium | 3 | 3 | 0 | **7,500.0000** |
| VIP | 4 | 0 | 4 | 0 |
| Diamond | 0 | 0 | 0 | 0 |
| **Total** | **59** | **39** | **20** | **14,296.0000** |

Credited: **137.2500**. Remaining under current entitlements: **14,158.7500**.

Distinct members with ≥1 approved ROI-tier purchase: **50**.

### Scenario A — Future purchases only (recommended default)

| Item | Impact |
|---|---|
| Existing entitled liability | Unchanged at **14,296** max / **14,158.75** remaining |
| Empty-term null purchases (20) | Stay without ROI unless client separately authorizes remediation |
| Future unit liability | Approach 1 ≈ 13,295.80 per one-of-each set; Approach 2 = **13,300.00** exact |
| Premium future cutover | Requires leaving `legacy_config` for DST-TOUR-003 → published authorized plan; Tour activation guard still hard-codes 2.5/1000 today |
| Historical Premium | Keep 2.5×1000 for life (already partially credited) |

### Scenario B — Prospective transition of existing purchases to new chart

**Not recommended without explicit written client authorization.** Would require either:

1. New income terms (model currently forbids updates), or  
2. Linked plan-version rewrites / special migration, plus policy for already-credited Premium days at 2.50.

| If existing Premium 3 purchases switched to Approach 2 | Max liability drops 7,500 → 3,000 (−4,500) but conflicts with credits already posted at 2.50 |
|---|---|
| If null Silver/VIP were backfilled to Approach 1 | +8×99 + 4×1998 = **+8,784** new liability |
| If null Silver/VIP backfilled to Approach 2 | +8×100 + 4×2000 = **+8,800** |
| If null Gold empty-terms remapped to legacy 0.25/800 | +8×200 = **+1,600** |

Any backfill is a **separate client decision** and is out of scope for “future-only chart cutover.”

### Scenario C — Theoretical max if all 59 ROI purchases accrued under *current catalog rates* ignoring empty-term locks

Silver 12×99 + Gold 40×200 + Premium 3×2500 + VIP 4×1998 = **24,680 USDT** (not the entitled figure; empty-term locks prevent this today).

---

## 7. Principal / commission notes (unchanged by this audit)

- Gold and Premium legacy still carry **commission_pool** (0.24/400 and 2.40/400) for Level Income path — separate from daily ROI.
- Client chart rows do not redefine commission pools; do not alter Level Income percentages in this cutover.
- Associate Commission engine must remain inactive.

---

## 8. Required client decisions (do not silently choose)

1. **Rounding policy:** Approach 1 (fixed display daily) vs Approach 2 (exact Total Return + final-day adjustment).  
2. **Premium cutover:** Keep historical 2.5×1000 forever; authorize new plan (1.43/700 or exact 1000/700) for **future** approvals only.  
3. **Published Premium daily:** 1.43 vs current unused 1.42.  
4. **Display copy:** Should member UI show display daily (0.11) or accrual daily (0.1111) when Approach 2 is chosen?  
5. **Empty-term remediation:** Leave 20 null-entitlement purchases closed, or authorize a separate remediation (creates new liability).  
6. **Historical Premium purchase price:** Catalog is 500; three approved purchases snapshotted at **1000** under old name — confirm price policy for future vs history.  
7. **Commission pools** on future Premium/Gold plans after leaving legacy_config.  
8. **Tour posting authorization** remains false until written approval after plan terms are settled.

---

## 9. Recommendation posture (no silent selection)

**Safe default for implementation planning:**  
- **Scenario A (future-only)** for all financial terms.  
- Present Approach 1 and Approach 2 side-by-side to the client; **do not merge either into live accrual** until written approval.  
- Prefer Approach 2 if the client’s binding promise is Total Return; prefer Approach 1 if the binding promise is the printed Daily ROI and Total Return is illustrative.  
- Keep Premium legacy credits and remaining 2.5×1000 windows intact for existing entitled Premium purchases.
