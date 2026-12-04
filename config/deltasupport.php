<?php

$vipCommissionDays = 400;

return [
    'legacy_financial_actions' => filter_var(env('LEGACY_FINANCIAL_ACTIONS', false), FILTER_VALIDATE_BOOLEAN),
    'panel_theme' => 'v2',
    'sub_admin_nav_visible' => filter_var(env('DELTASUPPORT_SUB_ADMIN_NAV_VISIBLE', true), FILTER_VALIDATE_BOOLEAN),

    'financial_approved_database' => env('FINANCIAL_APPROVED_DATABASE', ''),
    'admin_bootstrap_database' => 'Delta_support_db',

    'report_timezone' => 'Asia/Kolkata',

    'report_pdf_row_limit' => 500,
    'package_income' => [
        'enabled' => false,
        'admin_root_id' => 'ST666666',
        'wait_days' => 10,
        'timezone' => 'Asia/Kolkata',
        'vip_commission_days' => $vipCommissionDays,
        'chunk_size' => 100,
        'schedule_time' => env('PACKAGE_INCOME_SCHEDULE_TIME', '00:10'),
        'business_date_lock_ttl_seconds' => (int) env('PACKAGE_INCOME_BUSINESS_DATE_LOCK_TTL', 3600),
        'activation_required_packages' => ['DST-TOUR-003'],
        'tour_posting_authorized' => filter_var(
            env('DELTASUPPORT_TOUR_INCOME_POSTING_AUTHORIZED', false),
            FILTER_VALIDATE_BOOLEAN
        ),
        'historical_recovery' => [
            'allowed_packages' => ['DST-ROI-002'],
            'max_days' => 90,
        ],
        'tour_recovery' => [
            'max_dates' => 7,
        ],
        'packages' => [
            'DST-ROI-002' => [
                'roi_daily' => '0.2500',
                'roi_days' => 800,
                'commission_pool' => '0.2400',
                'commission_days' => 400,
            ],
            'DST-TOUR-003' => [
                'roi_daily' => '2.5000',
                'roi_days' => 1000,
                'commission_pool' => '2.4000',
                'commission_days' => $vipCommissionDays,
            ],
            'DEMO-COAST' => [
                'roi_daily' => '0.2500',
                'roi_days' => 800,
                'commission_pool' => '0.2400',
                'commission_days' => 400,
            ],
            'DEMO-HILLS' => [
                'roi_daily' => '2.5000',
                'roi_days' => 1000,
                'commission_pool' => '2.4000',
                'commission_days' => $vipCommissionDays,
            ],
        ],
        /*
        | Definition source policy for PackageIncomeDefinitionResolver.
        | legacy_config_preferred: codes present in packages{} above stay authoritative
        | until packages.income_source is explicitly switched to database after approval.
        | Database versions never silently replace legacy GOLD/PREMIUM accrual terms.
        */
        'definition_source_policy' => 'legacy_config_preferred',
    ],

    /*
    | Associate Commission Structure (Silver/Gold/Premium/VIP, 20 ranks, 400 days).
    | Separate from Daily ROI. posting_enabled and snapshot_on_approval stay false
    | until written owner approval. Existing accrual continues to use commission_pool
    | × percentage for DST-ROI-002 / DST-TOUR-003.
    */
    /*
    | Isolated member preview (Login as Member).
    | Separate cookie from the primary web session so Admin and Member tabs
    | can run concurrently without Auth::login(member) on the admin guard.
    */
    'member_preview' => [
        'cookie' => env('MEMBER_PREVIEW_COOKIE', 'delta_support_member_preview'),
        'lifetime_minutes' => (int) env('MEMBER_PREVIEW_LIFETIME', 120),
    ],

    /*
    | Individual member payment stop/resume.
    | Admin may configure controls while financial_integration_authorized is false;
    | PackageIncomeAccrual ignores member blocks until that flag is explicitly true.
    | Does not invent an Agent role. Does not enable Associate Commission posting.
    */
    'member_payment_controls' => [
        'financial_integration_authorized' => filter_var(
            env('DELTASUPPORT_MEMBER_PAYMENT_CONTROLS_AUTHORIZED', false),
            FILTER_VALIDATE_BOOLEAN
        ),
    ],

    'associate_commission' => [
        'active_version' => env('DELTASUPPORT_ASSOCIATE_COMMISSION_VERSION', 'associate_v1'),
        'posting_enabled' => filter_var(env('DELTASUPPORT_ASSOCIATE_COMMISSION_POSTING', false), FILTER_VALIDATE_BOOLEAN),
        'snapshot_on_approval' => filter_var(env('DELTASUPPORT_ASSOCIATE_COMMISSION_SNAPSHOT', false), FILTER_VALIDATE_BOOLEAN),
        /*
        | Verified production package-code mapping for associate_v1:
        | SILVER DST-TOUR-001 (50), GOLD DST-ROI-002 (100),
        | PREMIUM DST-TOUR-003 (500), VIP DST-TOUR-004 (1000).
        | Associate mapping is independent of package_income ROI terms.
        | DST-TOUR-003 may still carry legacy ROI 2.5000/1000 in package_income;
        | that ROI is NOT moved to DST-TOUR-004 by this map.
        */
        'tier_package_codes' => [
            'silver' => env('DELTASUPPORT_ASSOC_CODE_SILVER', 'DST-TOUR-001'),
            'gold' => env('DELTASUPPORT_ASSOC_CODE_GOLD', 'DST-ROI-002'),
            'premium' => env('DELTASUPPORT_ASSOC_CODE_PREMIUM', 'DST-TOUR-003'),
            'vip' => env('DELTASUPPORT_ASSOC_CODE_VIP', 'DST-TOUR-004'),
        ],
    ],

    /*
    | ROI and Working debits can be posted only after a later approval.
    | WalletLedgerPoster refuses while this stays false, including from .env.
    */
    'wallet_ledger' => [
        'enabled' => false,
    ],

    /*
    | Spendable wallet consolidation moves the ROI column into the canonical
    | Working column once. Preview is always read-only. Execution stays off
    | until written approval. Activation Wallet is not included.
    */
    'wallet_unification' => [
        'consolidation_authorized' => filter_var(
            env('DELTASUPPORT_WALLET_CONSOLIDATION_AUTHORIZED', false),
            FILTER_VALIDATE_BOOLEAN
        ),
    ],

    /*
    | Targeted repair for historical Premium purchases whose package_id points at VIP.
    | Preview is always read-only. Correction stays off until written approval.
    | Does not enable VIP Level Income, Associate Commission, or wallet credits.
    | Missed Premium Level Income recovery posting stays off until its own written approval.
    */
    'premium_package_id_mismatch' => [
        'correction_authorized' => filter_var(
            env('DELTASUPPORT_PREMIUM_PACKAGE_ID_CORRECTION_AUTHORIZED', false),
            FILTER_VALIDATE_BOOLEAN
        ),
        'recovery_posting_authorized' => filter_var(
            env('DELTASUPPORT_PREMIUM_MISSED_LEVEL_INCOME_POSTING_AUTHORIZED', false),
            FILTER_VALIDATE_BOOLEAN
        ),
    ],

    /*
    | Explicit opt-in for wallet-funded package purchase debits.
    | Default false and independent of transfer/withdrawal settings.
    */
    'wallet_package_purchase' => [
        'enabled' => filter_var(env('DELTASUPPORT_WALLET_PACKAGE_PURCHASE_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    ],

    /*
    | Client chart exact-return schedule (PROPOSED for future purchases).
    | Does not replace package_income.packages. Does not flip income_source.
    | Does not credit wallets. Rounding + principal treatment remain pending
    | written confirmation before production plan authorization.
    | Historical Premium (legacy 2.5000 × 1000) stays in package_income.packages.
    */
    'client_chart_plan' => [
        'version_code' => 'client_chart_exact_return_v1',
        'status' => 'proposed',
        'active' => false,
        'applies_to_new_purchases' => false,
        /*
        | Explicit production gate for financial:activate-client-chart-plans.
        | Keep false until written rounding + principal + cutover approval.
        */
        'activation_authorized' => filter_var(
            env('DELTASUPPORT_CLIENT_CHART_ACTIVATION_AUTHORIZED', false),
            FILTER_VALIDATE_BOOLEAN
        ),
        /*
        | Gate for publishing corrected Gold/Premium Level Income plan versions
        | after chart activation omitted commission_pool/days. Keep false until
        | written approval. Does not rewrite historical snapshots or credit wallets.
        */
        'level_income_correction_authorized' => filter_var(
            env('DELTASUPPORT_CLIENT_CHART_LEVEL_INCOME_CORRECTION_AUTHORIZED', false),
            FILTER_VALIDATE_BOOLEAN
        ),
        /*
        | Separate gates for purchase remediation after chart Level Income omission.
        | Entitlement overlays do not rewrite immutable term rows or credit wallets.
        | Missed-income posting stays off until its own written approval.
        */
        'level_income_entitlement_correction_authorized' => filter_var(
            env('DELTASUPPORT_LEVEL_INCOME_ENTITLEMENT_CORRECTION_AUTHORIZED', false),
            FILTER_VALIDATE_BOOLEAN
        ),
        'level_income_missed_posting_authorized' => filter_var(
            env('DELTASUPPORT_LEVEL_INCOME_MISSED_POSTING_AUTHORIZED', false),
            FILTER_VALIDATE_BOOLEAN
        ),
        /*
        | Separate gates for the 20 historical missing-ROI purchase remediations.
        | Overlays do not rewrite immutable term rows. Missed ROI posting stays off
        | until its own written approval. Tour-only IDs 48–51 remain excluded.
        */
        'roi_entitlement_correction_authorized' => filter_var(
            env('DELTASUPPORT_ROI_ENTITLEMENT_CORRECTION_AUTHORIZED', false),
            FILTER_VALIDATE_BOOLEAN
        ),
        'roi_missed_posting_authorized' => filter_var(
            env('DELTASUPPORT_ROI_MISSED_POSTING_AUTHORIZED', false),
            FILTER_VALIDATE_BOOLEAN
        ),
        /*
        | Prospective daily ROI overlay for three historical 1000 USDT Premium purchases
        | (IDs 8, 12, 25): 2.5000 through 2026-12-02, 3.3333 from 2026-12-03.
        | Does not rewrite terms, convert package codes, post wallets, or backfill.
        | Keep false until written approval after read-only production preview.
        */
        'premium_1000_roi_prospective_correction_authorized' => filter_var(
            env('DELTASUPPORT_PREMIUM_1000_ROI_PROSPECTIVE_CORRECTION_AUTHORIZED', false),
            FILTER_VALIDATE_BOOLEAN
        ),
        /*
        | One-time Dec 2 difference credit (0.8333) for purchases 8/12/25 so that day's
        | effective ROI totals 3.3333 without rewriting the original 2.5000 accrual/ledger.
        | Keep false until written approval after read-only production preview.
        */
        'premium_1000_roi_dec2_difference_authorized' => filter_var(
            env('DELTASUPPORT_PREMIUM_1000_ROI_DEC2_DIFFERENCE_AUTHORIZED', false),
            FILTER_VALIDATE_BOOLEAN
        ),
        /*
        | Future-only seven-package Level Income plan versions (pool × 20-level %).
        | Does not enable Associate posting/snapshot. Share $10 uses day-index balanced
        | 4dp allocation (0.0250/day; exact level % over 400d). Keep false until approval.
        */
        'seven_package_level_income_authorized' => filter_var(
            env('DELTASUPPORT_SEVEN_PACKAGE_LEVEL_INCOME_AUTHORIZED', false),
            FILTER_VALIDATE_BOOLEAN
        ),
        /*
        | Client-confirmed ROI wait for FUTURE purchases under chart plans only.
        | Example: approved 1 Dec → first eligible ROI 10 Dec (approval + 9 days).
        | Does not change package_income.wait_days (legacy 10) used by historical
        | purchases without a plan/term wait snapshot.
        */
        'wait_days' => 9,
        'rounding_policy' => 'exact_cap_final_day',
        'notes' => 'Proposed initial configuration only — not a permanent hardcoded restriction. Admin may publish other authorized prices/ROI/caps via Package Management. Wait days for chart plans: 9 (legacy global wait remains 10). Accrual dailies: Silver 0.1111, Gold 0.2500, Premium 1.4286, VIP 3.3333, Diamond 17.5439. Display dailies remain marketing illustrations (0.11 / 0.25 / 1.43 / 3.33 / 17.54). Future Level Income (seven_package_level_income_v1): Silver 0.1200, Gold 0.2400, Premium NEW 1.2000, VIP 2.4000, Diamond 12.0000, Share50 0.1200, Share10 0.0250 day-index balanced 4dp ×400 (exact level %). Historical Premium legacy config remains 2.4000. Share maturity settlement remains unauthorized.',
    ],

    'global_level_income_recovery' => [
        'entitlement_correction_authorized' => filter_var(
            env('DELTASUPPORT_GLOBAL_LEVEL_INCOME_CORRECTION_AUTHORIZED', false),
            FILTER_VALIDATE_BOOLEAN
        ),
        'posting_authorized' => filter_var(
            env('DELTASUPPORT_GLOBAL_LEVEL_INCOME_RECOVERY_POSTING_AUTHORIZED', false),
            FILTER_VALIDATE_BOOLEAN
        ),
        'historical_wait_days' => 9,
        'commission_days' => 400,
    ],

    /*
    | Original Delta Support Tour & Travels package plan (PROPOSED / inactive).
    | Does not replace package_income.packages. Does not credit wallets.
    | Conversion basis INR 104 = 1 USDT is a proposed fixed business ratio,
    | not a live FX rate. Daily USDT rates stay unapproved until written decision.
    | New terms apply only to future purchases after explicit activation approval.
    */
    'original_tour_plan' => [
        'version_code' => 'original_tour_plan_v1',
        'status' => 'proposed',
        'active' => false,
        'applies_to_new_purchases' => false,
        /*
        | Candidate package_income rows for FUTURE purchases only.
        | Not merged into package_income.packages until written activation.
        | Historical approved purchases keep their existing snapshots/terms.
        */
        'candidate_package_income' => [
            'DST-TOUR-001' => [
                'roi_daily' => '0.1058',
                'roi_days' => 900,
                'commission_pool' => null,
                'commission_days' => null,
            ],
            'DST-ROI-002' => [
                'roi_daily' => '0.2404',
                'roi_days' => 800,
                'commission_pool' => '0.2400',
                'commission_days' => 400,
            ],
            'DST-TOUR-003' => [
                'roi_daily' => '1.3654',
                'roi_days' => 700,
                'commission_pool' => null,
                'commission_days' => null,
            ],
            'DST-TOUR-004' => [
                'roi_daily' => '3.2019',
                'roi_days' => 600,
                'commission_pool' => null,
                'commission_days' => null,
            ],
            'DST-TOUR-005' => [
                'roi_daily' => '16.8654',
                'roi_days' => 570,
                'commission_pool' => null,
                'commission_days' => null,
            ],
            // DST-RY-006 deliberately omitted: no daily ROI.
        ],
        'conversion' => [
            'basis_label' => 'Proposed fixed business ratio (not live FX)',
            'inr_per_usdt' => '104',
            'rounding_policy' => 'four_decimal_round_half_up_candidate',
            'notes' => 'Candidate rates below use 4dp round-half-up. Do not merge into package_income.packages until written approval. Final-day adjustments remain unapproved.',
        ],
        'packages' => [
            'SILVER' => [
                'proposed_package_code' => 'DST-TOUR-001',
                'existing_usdt_price' => '50.0000',
                'original_inr_price' => '5200',
                'original_inr_daily' => '11',
                'proposed_usdt_daily' => '0.1058',
                'roi_days' => 900,
                'has_daily_roi' => true,
                'tour' => [
                    'eligible_after_days' => 30,
                    'nights' => 1,
                    'days' => 2,
                    'adults' => 2,
                    'children' => 1,
                    'food_coupon_inr' => null,
                ],
            ],
            'GOLD' => [
                'proposed_package_code' => 'DST-ROI-002',
                'existing_usdt_price' => '100.0000',
                'original_inr_price' => '10400',
                'original_inr_daily' => '25',
                'proposed_usdt_daily' => '0.2404',
                'roi_days' => 800,
                'has_daily_roi' => true,
                'tour' => [
                    'eligible_after_days' => 30,
                    'nights' => 2,
                    'days' => 3,
                    'adults' => 2,
                    'children' => 1,
                    'food_coupon_inr' => null,
                ],
            ],
            'PREMIUM' => [
                'proposed_package_code' => 'DST-TOUR-003',
                'existing_usdt_price' => '500.0000',
                'original_inr_price' => '52000',
                'original_inr_daily' => '142',
                'proposed_usdt_daily' => '1.3654',
                'roi_days' => 700,
                'has_daily_roi' => true,
                'tour' => [
                    'eligible_after_days' => 30,
                    'nights' => 2,
                    'days' => 3,
                    'adults' => 2,
                    'children' => 1,
                    'food_coupon_inr' => null,
                ],
            ],
            'VIP' => [
                'proposed_package_code' => 'DST-TOUR-004',
                'existing_usdt_price' => '1000.0000',
                'original_inr_price' => '104000',
                'original_inr_daily' => '333',
                'proposed_usdt_daily' => '3.2019',
                'roi_days' => 600,
                'has_daily_roi' => true,
                'tour' => [
                    'eligible_after_days' => 30,
                    'nights' => 2,
                    'days' => 3,
                    'adults' => 2,
                    'children' => 1,
                    'food_coupon_inr' => '2000',
                ],
            ],
            'DIAMOND' => [
                'proposed_package_code' => 'DST-TOUR-005',
                'existing_usdt_price' => '5000.0000',
                'original_inr_price' => '520000',
                'original_inr_daily' => '1754',
                'proposed_usdt_daily' => '16.8654',
                'roi_days' => 570,
                'has_daily_roi' => true,
                'tour' => [
                    'eligible_after_days' => 30,
                    'nights' => 2,
                    'days' => 3,
                    'adults' => 2,
                    'children' => 1,
                    'food_coupon_inr' => '2000',
                ],
                'notes' => 'Production code DST-TOUR-005. Associate commission not configured for DIAMOND.',
            ],
            'DELTA_SHARE' => [
                'proposed_package_code' => 'DST-RY-006',
                'existing_usdt_price' => '50.0000',
                'original_inr_price' => '5200',
                'original_inr_daily' => null,
                'proposed_usdt_daily' => null,
                'roi_days' => null,
                'has_daily_roi' => false,
                'has_monthly_roi' => false,
                'tour' => [
                    'eligible_after_days' => 100,
                    'nights' => 1,
                    'days' => 2,
                    'adults' => 2,
                    'children' => 1,
                    'food_coupon_inr' => '1000',
                ],
                'chart_notes' => [
                    'Original chart mentions INR 25,000 withdrawal after 3 years.',
                    'Do not create a withdrawal obligation until USDT conversion, maturity, and funding policy are approved.',
                    'Keep roi_eligible=false and level_commission_eligible=false.',
                ],
            ],
            /*
            | Catalog identity DST-RY-007 (Delta Share $10). Tour Only — no daily/monthly ROI.
            | Chart associate total 10 USDT / 400 days is documentary only until rates, rounding,
            | and total-commission discrepancy are approved. Posting stays disabled.
            */
            'DELTA_SHARE_10' => [
                'proposed_package_code' => 'DST-RY-007',
                'existing_usdt_price' => '10.0000',
                'original_inr_price' => '1050',
                'original_inr_return' => '3000',
                'original_inr_daily' => null,
                'proposed_usdt_daily' => null,
                'roi_days' => null,
                'chart_max_days' => 1110,
                'has_daily_roi' => false,
                'has_monthly_roi' => false,
                'chart_total_return_usdt' => '30.0000',
                'chart_associate_commission_total_usdt' => '10.0000',
                'chart_associate_commission_days' => 400,
                'validity_duration' => 3,
                'validity_unit' => 'years',
                'tour' => [
                    'eligible_after_days' => null,
                    'nights' => null,
                    'days' => null,
                    'adults' => null,
                    'children' => null,
                    'food_coupon_inr' => null,
                ],
                'chart_notes' => [
                    'Client chart: price 10 USDT / ₹1,050; total return 30 USDT / ₹3,000; duration 3 years; days less than 1,111.',
                    'No daily ROI and no monthly ROI.',
                    'Chart-stated associate commission total 10 USDT over 400 days is not activated — rates, rounding, and discrepancy unresolved.',
                    'Do not post maturity/return settlement until USDT return handling is approved. Existing Share $50 maturity path remains unapproved.',
                    'Keep roi_eligible=false, level_commission_eligible=false, and Associate Commission posting disabled.',
                ],
            ],
        ],
    ],

    /*
    | Rewards campaign media (private local disk under rewards/).
    | Does not affect qualification or wallet posting.
    */
    'rewards' => [
        'image_max_kb' => (int) env('DELTASUPPORT_REWARDS_IMAGE_MAX_KB', 2048),
        'video_max_kb' => (int) env('DELTASUPPORT_REWARDS_VIDEO_MAX_KB', 204800), // 200 MB
        'video_mimes' => ['mp4', 'webm'],
        'video_mimetypes' => ['video/mp4', 'video/webm', 'application/mp4'],
    ],

    /*
    | Windows Plesk in-process scheduler (deltasupport:scheduler-tick).
    | Default mode is dry-run/verify. Financial Artisan jobs stay blocked until
    | allow_financial is explicitly enabled after written authorization.
    | recover is due at minute 25 Asia/Kolkata (UTC schedule listings may show :55).
    */
    'scheduler' => [
        'mode' => env('DELTASUPPORT_SCHEDULER_MODE', 'dry-run'),
        'allow_financial' => filter_var(env('DELTASUPPORT_SCHEDULER_ALLOW_FINANCIAL', false), FILTER_VALIDATE_BOOLEAN),
        // Relative to storage_path(). Readable in Plesk File Manager under storage/logs.
        'verification_log' => env('DELTASUPPORT_SCHEDULER_VERIFY_LOG', 'logs/scheduler-tick-verify.log'),
    ],
];


