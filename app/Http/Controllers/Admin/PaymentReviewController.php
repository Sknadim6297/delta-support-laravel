<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\PackagePurchase;
use App\Models\PaymentSetting;
use App\Models\User;
use App\Services\PackagePurchaseService;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class PaymentReviewController extends Controller
{
    public function purchases(Request $request): View
    {
        $purchases = PackagePurchase::query()
            ->with(['invoice', 'member', 'walletReservation'])
            ->when($request->filled('q'), function ($query) use ($request): void {
                $term = '%' . trim((string) $request->query('q')) . '%';
                $query->where(function ($inner) use ($term): void {
                    $inner->where('member_id', 'like', $term)
                        ->orWhere('payment_reference', 'like', $term)
                        ->orWhere('reference', 'like', $term)
                        ->orWhere('package_name', 'like', $term);
                });
            })
            ->latest('submitted_at')
            ->paginate(20)
            ->withQueryString();
        $status = 'all';

        return view('admin.payments.index', compact('purchases', 'status'));
    }

    public function index(Request $request): View
    {
        $status = $request->query('status', PackagePurchase::PENDING);
        abort_unless(in_array($status, [PackagePurchase::PENDING, PackagePurchase::APPROVED, PackagePurchase::REJECTED], true), 404);

        $purchases = PackagePurchase::query()
            ->with(['invoice', 'member', 'walletReservation'])
            ->where('status', $status)
            ->where(function ($query): void {
                app(\App\Services\LocalTestMarker::class)->excludePurchases($query);
            })
            ->when($request->filled('q'), function ($query) use ($request): void {
                $term = '%' . trim((string) $request->query('q')) . '%';
                $query->where(function ($inner) use ($term): void {
                    $inner->where('member_id', 'like', $term)
                        ->orWhere('payment_reference', 'like', $term)
                        ->orWhere('reference', 'like', $term);
                });
            })
            ->latest('submitted_at')
            ->paginate(20)
            ->withQueryString();

        return view('admin.payments.index', compact('purchases', 'status'));
    }

    public function settings(): View
    {
        return view('admin.payments.settings', ['settings' => PaymentSetting::current()]);
    }

    public function updateSettings(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'currency_label' => ['nullable', 'string', 'max:40'],
            'network' => ['nullable', 'string', 'max:80'],
            'receiving_address' => ['nullable', 'string', 'max:255'],
            'instructions' => ['nullable', 'string', 'max:5000'],
            'qr_image' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'is_enabled' => ['nullable', 'boolean'],
        ]);

        $settings = PaymentSetting::current();
        $settings->fill([
            'currency_label' => $data['currency_label'] ?? null,
            'network' => $data['network'] ?? null,
            'receiving_address' => $data['receiving_address'] ?? null,
            'instructions' => $data['instructions'] ?? null,
            'reference_pattern' => null,
            'is_enabled' => false,
        ]);

        foreach (['receiving_address', 'instructions'] as $field) {
            if (PaymentSetting::containsSecret((string) $settings->{$field})) {
                throw ValidationException::withMessages([
                    $field => 'Do not store a private key or seed phrase.',
                ]);
            }
        }

        $previousQr = $settings->qr_image_path;
        $uploadedQr = null;
        if ($request->hasFile('qr_image')) {
            $uploadedQr = $request->file('qr_image')->store('payment-qr', 'local');
            $settings->qr_image_path = $uploadedQr;
        }

        if ($request->boolean('is_enabled')) {
            $errors = $settings->enablementErrors();
            if ($errors !== []) {
                if ($uploadedQr) {
                    Storage::disk('local')->delete($uploadedQr);
                }
                throw ValidationException::withMessages($errors);
            }
            $settings->is_enabled = true;
        }

        $settings->save();
        if ($uploadedQr && $previousQr && $previousQr !== $uploadedQr) {
            Storage::disk('local')->delete($previousQr);
        }

        return redirect()->route('admin.payments.settings')->with('success', 'Payment settings saved. Members are not approved automatically.');
    }

    public function show(PackagePurchase $purchase): View
    {
        $purchase->load(['member', 'invoice', 'walletReservation']);

        return view('admin.payments.show', [
            'purchase' => $purchase,
            'reviewer' => $purchase->reviewed_by ? User::query()->find($purchase->reviewed_by) : null,
        ]);
    }

    public function qr()
    {
        $settings = PaymentSetting::current();
        abort_unless($settings->qr_image_path && Storage::disk('local')->exists($settings->qr_image_path), 404);

        return response()->file(Storage::disk('local')->path($settings->qr_image_path));
    }

    public function approve(Request $request, PackagePurchase $purchase, PackagePurchaseService $purchases): RedirectResponse
    {
        try {
            $invoice = $purchases->approve($purchase, $request->user());
        } catch (QueryException $exception) {
            report($exception);

            return back()->withErrors([
                'purchase' => 'Payment approval could not be completed. Please try again or contact support.',
            ]);
        }

        return redirect()->route('admin.invoices.show', $invoice)->with('success', 'Payment approved and invoice ' . $invoice->invoice_number . ' created.');
    }

    public function reject(Request $request, PackagePurchase $purchase, PackagePurchaseService $purchases): RedirectResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
        ]);
        $purchases->reject($purchase, $request->user(), $data['reason']);

        return redirect()->route('admin.payments.index', ['status' => PackagePurchase::REJECTED])->with('success', 'Payment rejected.');
    }
}
