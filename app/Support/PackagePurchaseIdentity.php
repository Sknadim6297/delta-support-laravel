<?php

namespace App\Support;

use App\Models\Package;
use App\Models\PackagePurchase;
use Illuminate\Validation\ValidationException;

/**
 * Keeps package_purchases.package_id aligned with package_code.
 * Does not change financial rates or enable VIP Level Income.
 */
final class PackagePurchaseIdentity
{
    public static function assertMatches(?int $packageId, ?string $packageCode, ?string $attribute = 'package_id'): void
    {
        if ($packageId === null || $packageCode === null || trim($packageCode) === '') {
            return;
        }

        $package = Package::query()->whereKey($packageId)->first();
        if ($package === null) {
            throw ValidationException::withMessages([
                $attribute => 'The selected package does not exist.',
            ]);
        }

        if ((string) $package->code !== (string) $packageCode) {
            throw ValidationException::withMessages([
                $attribute => 'package_id must reference the catalog row for package_code '.$packageCode
                    .' (found '.$package->code.').',
            ]);
        }
    }

    public static function assertPurchase(PackagePurchase $purchase): void
    {
        self::assertMatches(
            $purchase->package_id !== null ? (int) $purchase->package_id : null,
            $purchase->package_code !== null ? (string) $purchase->package_code : null
        );
    }
}
