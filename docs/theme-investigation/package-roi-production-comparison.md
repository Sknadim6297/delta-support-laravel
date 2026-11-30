# Package ROI — Production Comparison (Phase 2)

**Date:** 2026-11-30  
**Production project:** `/home/wwwzeont/deltasupport.online`  
**Production database:** `wwwzeont_Delta_support_db`  
**Mode:** Strictly **read-only** inspection commands. Do not migrate, post income, arm financial controls, or UPDATE/DELETE.

Local audit DB `delta_support_server` appears production-shaped (same purchase references and accrual windows). **Treat the table below as local-mirror findings until production commands confirm.**

---

## 1. Comparison table (local mirror vs client chart)

| Package | Client Price | Current Price | Client Daily ROI | Actual Daily ROI (engine) | Client Days | Actual Days (engine) | Client Total Return | Actual Total Return (engine product) | Approved Purchases | Status |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---|
| Silver | 50 | 50 | 0.11 | **0.1100** (DB plan #14 catalog) / **null** for 8 hist. | 900 | 900 (when entitled) | 100 | 99.0000 product (no cap) | 12 | **PARTIAL** — catalog≈display; 8 purchases no entitlement; total≠100 |
| Gold | 100 | 100 | 0.25 | **0.2500** legacy | 800 | 800 | 200 | 200.0000 | 40 | **MATCH** engine daily/days/total; 8 empty-term locks |
| Premium | 500 | 500 | 1.43 | **2.5000** legacy | 700 | **1000** | 1000 | **2500.0000** | 3 | **CONFLICT** — classic 2.5×1000 still live |
| VIP | 1000 | 1000 | 3.33 | **3.3300** catalog / **null** hist. | 600 | 600 (catalog) | 2000 | 1998.0000 product | 4 | **PARTIAL** — catalog≈display; 0 entitled purchases; total≠2000 |
| Diamond | 5000 | 5000 | 17.54 | **17.5400** catalog | 570 | 570 | 10000 | 9997.8000 product | 0 | **CATALOG ONLY** — no purchases; total≠10000 |

### Published plan overlay (not always engine)

| Package | Published daily / days | accrual_authority | income_source |
|---|---|---|---|
| Silver | 0.1100 / 900 | 1 | database |
| Gold | 0.2500 / 800 | 0 | legacy_config |
| Premium | **1.4200** / 700 | 0 | legacy_config ← engine still 2.5/1000 |
| VIP | 3.3300 / 600 | 1 | database |
| Diamond | 17.5400 / 570 | 1 | database |

---

## 2. Premium 2.5000 × 1000 investigation

| Layer | Value | Active for accrual? |
|---|---|---|
| Client chart | 1.43 display / 700 days / 1000 total | Target for future policy (unapproved for cutover) |
| `config/... package_income.packages.DST-TOUR-003` | **2.5000 / 1000** + commission 2.4000/400 | **Yes** while `income_source=legacy_config` |
| Published plan version 1 | 1.4200 / 700 | **No** (`accrual_authority=0`, source not database) |
| `original_tour_plan` candidate | 1.3654 / 700 | **No** (`active=false`) |
| Accruals observed | 28 credits @ 2.50 → 70.0000 across 2 purchases | Confirms live legacy rate |

Config comment still documents Premium as “2.5000 USDT daily for 1000 days”. That documentation matches the **live engine**, not the latest client chart.

---

## 3. Read-only production probe commands

Run from an authorized SSH session. Prefer `SELECT` / `grep` / `php artisan` dry diagnostics only.

### 3.1 Confirm app path and DB name

```bash
cd /home/wwwzeont/deltasupport.online
pwd
php -r 'require "vendor/autoload.php"; $app=require "bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); echo DB::connection()->getDatabaseName(), PHP_EOL;'
```

Expect: `wwwzeont_Delta_support_db` (or document any alias). Abort write work if the name differs from the approved financial database policy.

### 3.2 Packages + income_source

```bash
cd /home/wwwzeont/deltasupport.online
php artisan tinker --execute="
echo App\Models\Package::query()->orderBy('id')->get(['id','code','name','price_usd','package_type','is_active','roi_eligible','income_source','auto_roi_enabled','active_plan_version_id'])->toJson(JSON_PRETTY_PRINT);
"
```

### 3.3 Published plans

```bash
php artisan tinker --execute="
echo Illuminate\Support\Facades\DB::table('package_plan_versions as ppv')
  ->join('packages as p','p.id','=','ppv.package_id')
  ->where('ppv.status','published')
  ->orderBy('p.id')
  ->get(['p.code','ppv.id','ppv.version_number','ppv.roi_daily','ppv.roi_days','ppv.accrual_authority','ppv.has_daily_roi','ppv.wait_days'])
  ->toJson(JSON_PRETTY_PRINT);
"
```

### 3.4 Legacy config vs candidates (deployed source)

```bash
grep -n "DST-TOUR-003\|DST-ROI-002\|roi_daily\|definition_source_policy\|original_tour_plan" config/deltasupport.php | head -n 80
php -r 'require "vendor/autoload.php"; $app=require "bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
foreach (["DST-TOUR-001","DST-ROI-002","DST-TOUR-003","DST-TOUR-004","DST-TOUR-005"] as $c) {
  echo $c, " => ", json_encode(app(App\Services\PackageIncomeDefinitionResolver::class)->forPackageCode($c)), PHP_EOL;
}'
```

### 3.5 Purchase counts and accruals

```bash
php artisan tinker --execute="
echo Illuminate\Support\Facades\DB::table('package_purchases')
  ->selectRaw('package_code, status, count(*) c')
  ->groupBy('package_code','status')->orderBy('package_code')->get()->toJson();
echo PHP_EOL;
echo Illuminate\Support\Facades\DB::table('package_roi_accruals as pra')
  ->join('package_purchases as pp','pp.id','=','pra.package_purchase_id')
  ->selectRaw('pp.package_code, count(*) credits, sum(pra.amount) total, count(distinct pra.package_purchase_id) purchases')
  ->groupBy('pp.package_code')->get()->toJson();
"
```

### 3.6 Premium conflict proof (amounts)

```bash
php artisan tinker --execute="
\$rows = Illuminate\Support\Facades\DB::table('package_roi_accruals as pra')
  ->join('package_purchases as pp','pp.id','=','pra.package_purchase_id')
  ->where('pp.package_code','DST-TOUR-003')
  ->selectRaw('pra.amount, count(*) c')
  ->groupBy('pra.amount')->get();
echo \$rows->toJson(JSON_PRETTY_PRINT);
"
```

Expect amount `2.5000` if production matches the local mirror.

### 3.7 Empty-term lock count (Gold)

```bash
php artisan tinker --execute="
\$n = Illuminate\Support\Facades\DB::table('package_income_terms as pit')
  ->join('package_purchases as pp','pp.id','=','pit.package_purchase_id')
  ->where('pp.package_code','DST-ROI-002')
  ->where('pp.status','approved')
  ->whereNull('pit.monthly_amount')
  ->count();
echo 'gold_empty_terms='.$n.PHP_EOL;
"
```

### 3.8 Deployed code revision (read-only)

```bash
cd /home/wwwzeont/deltasupport.online
git rev-parse HEAD
git log -1 --oneline
git status --porcelain | head
```

### 3.9 Built-in read-only artisan diagnostics

```bash
php artisan financial:diagnose-production-packages
php artisan financial:diagnose-production-packages --json
php artisan financial:status
php artisan financial:eligibility
```

### 3.10 Explicitly forbidden on production for this phase

```text
# DO NOT RUN
php artisan migrate
php artisan package-income:accrue ...
php artisan financial:daily ...
php artisan financial:recover-historical ...
php artisan financial:recover-tour ...
Any UPDATE/DELETE/INSERT on package_*, wallet_*, package_roi_accruals
```

---

## 4. Production confirmation checklist

After running §3, fill:

| Check | Expected if same as local mirror | Production result |
|---|---|---|
| DB name | wwwzeont_Delta_support_db | _TBD_ |
| Premium resolver | 2.5000 / 1000 legacy_config | _TBD_ |
| Premium published plan | 1.42 / 700, authority 0 | _TBD_ |
| Premium accrual amounts | 2.5000 | _TBD_ |
| Gold resolver | 0.2500 / 800 | _TBD_ |
| Silver catalog | 0.1100 / 900 database | _TBD_ |
| Approved counts | 12/40/3/4/0 | _TBD_ |
| Empty Gold terms | 8 | _TBD_ |

Until production cells are filled, deployment decisions must not assume parity beyond the local mirror evidence already documented.
