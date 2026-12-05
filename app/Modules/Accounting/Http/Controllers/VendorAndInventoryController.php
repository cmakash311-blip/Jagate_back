<?php

namespace App\Modules\Accounting\Http\Controllers;

use App\Core\Support\ApiResponse;
use App\Core\Support\IndianFormats;
use App\Core\Support\Money;
use App\Http\Controllers\Controller;
use App\Modules\Accounting\Models\Asset;
use App\Modules\Accounting\Models\InventoryItem;
use App\Modules\Accounting\Models\PurchaseOrder;
use App\Modules\Accounting\Models\StockTransaction;
use App\Modules\Accounting\Models\Vendor;
use App\Modules\Platform\Models\Society;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class VendorAndInventoryController extends Controller
{
    public function vendors(Request $request): JsonResponse
    {
        $query = Vendor::query()->orderBy('name');
        if ($request->filled('category')) {
            $query->where('category', (string) $request->input('category'));
        }
        return ApiResponse::success(['vendors' => $query->get()]);
    }

    public function storeVendor(Request $request): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $validated = $request->validate([
            'vendor_code' => [
                'required',
                'string',
                'max:30',
                Rule::unique('vendors', 'vendor_code')->where('society_id', $society->id),
            ],
            'name' => ['required', 'string', 'max:150'],
            'contact_person' => ['nullable', 'string', 'max:120'],
            'phone' => ['required', 'regex:'.IndianFormats::MOBILE_REGEX],
            'email' => ['nullable', 'email', 'max:150'],
            'category' => ['required', Rule::in(['maintenance', 'housekeeping', 'security', 'electrical', 'plumbing', 'gardening', 'elevator_amc', 'diesel', 'general'])],
            'pan_number' => ['nullable', 'regex:'.IndianFormats::PAN_REGEX],
            'gstin' => ['nullable', 'regex:'.IndianFormats::GST_REGEX],
            'tds_rate_bps' => ['nullable', 'integer', 'min:0', 'max:2000'],
            'bank_account_last4' => ['nullable', 'digits:4'],
            'bank_ifsc' => ['nullable', 'string', 'max:15'],
        ]);

        $vendor = Vendor::create([
            'society_id' => $society->id,
            'vendor_code' => strtoupper(trim($validated['vendor_code'])),
            'name' => trim($validated['name']),
            'contact_person' => $validated['contact_person'] ?? null,
            'phone' => IndianFormats::normalizeMobile($validated['phone']),
            'email' => $validated['email'] ?? null,
            'category' => $validated['category'],
            'pan_number' => isset($validated['pan_number']) ? strtoupper($validated['pan_number']) : null,
            'gstin' => isset($validated['gstin']) ? strtoupper($validated['gstin']) : null,
            'tds_rate_bps' => (int) ($validated['tds_rate_bps'] ?? 0),
            'bank_account_last4' => $validated['bank_account_last4'] ?? null,
            'bank_ifsc' => isset($validated['bank_ifsc']) ? strtoupper($validated['bank_ifsc']) : null,
            'is_active' => true,
        ]);

        return ApiResponse::created($vendor, 'Vendor registered.');
    }

    public function purchaseOrders(): JsonResponse
    {
        return ApiResponse::success([
            'purchase_orders' => PurchaseOrder::query()->with('vendor:id,vendor_code,name')->orderByDesc('id')->get(),
        ]);
    }

    public function storePurchaseOrder(Request $request): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $validated = $request->validate([
            'vendor_id' => ['required', 'integer', Rule::exists('vendors', 'id')->where('society_id', $society->id)],
            'order_date' => ['required', 'date_format:Y-m-d'],
            'expected_date' => ['nullable', 'date_format:Y-m-d'],
            'subtotal' => ['required', 'numeric', 'gt:0', 'max:100000000'],
            'gst_rate_bps' => ['nullable', 'integer', 'min:0', 'max:2800'],
            'notes' => ['nullable', 'string', 'max:400'],
        ]);

        $subtotalPaise = Money::toPaise((string) $validated['subtotal']);
        $gstPaise = Money::calculateTaxPaise($subtotalPaise, (int) ($validated['gst_rate_bps'] ?? 0));
        $seq = PurchaseOrder::query()->count() + 1;

        $po = PurchaseOrder::create([
            'society_id' => $society->id,
            'vendor_id' => $validated['vendor_id'],
            'po_number' => sprintf('PO-%s-%05d', strtoupper($society->code), $seq),
            'order_date' => $validated['order_date'],
            'expected_date' => $validated['expected_date'] ?? null,
            'subtotal_paise' => $subtotalPaise,
            'gst_paise' => $gstPaise,
            'total_paise' => $subtotalPaise + $gstPaise,
            'status' => 'issued',
            'notes' => $validated['notes'] ?? null,
            'created_by_user_id' => $request->user()?->id,
        ]);

        return ApiResponse::created($po->load('vendor:id,vendor_code,name'), 'Purchase order issued.');
    }

    public function receiveGrn(PurchaseOrder $purchaseOrder): JsonResponse
    {
        if ($purchaseOrder->status === 'received') {
            return ApiResponse::error('Purchase order GRN already recorded.', 422, 'ALREADY_RECEIVED');
        }
        if ($purchaseOrder->status === 'cancelled') {
            return ApiResponse::error('Cannot receive cancelled purchase order.', 422, 'ORDER_CANCELLED');
        }

        $purchaseOrder->update([
            'status' => 'received',
            'grn_received_at' => now(),
        ]);

        return ApiResponse::success($purchaseOrder->fresh('vendor:id,vendor_code,name'), 'GRN recorded.');
    }

    public function inventoryItems(): JsonResponse
    {
        return ApiResponse::success([
            'items' => InventoryItem::query()->orderBy('name')->get(),
        ]);
    }

    public function storeInventoryItem(Request $request): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $validated = $request->validate([
            'sku' => [
                'required',
                'string',
                'max:40',
                Rule::unique('inventory_items', 'sku')->where('society_id', $society->id),
            ],
            'name' => ['required', 'string', 'max:150'],
            'category' => ['required', Rule::in(['electrical', 'plumbing', 'housekeeping', 'diesel', 'hardware', 'stationery', 'other'])],
            'unit' => ['sometimes', 'string', 'max:20'],
            'current_qty' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'reorder_level' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'unit_cost' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'location' => ['nullable', 'string', 'max:120'],
        ]);

        $item = InventoryItem::create([
            'society_id' => $society->id,
            'sku' => strtoupper(trim($validated['sku'])),
            'name' => trim($validated['name']),
            'category' => $validated['category'],
            'unit' => $validated['unit'] ?? 'pcs',
            'current_qty' => (int) ($validated['current_qty'] ?? 0),
            'reorder_level' => (int) ($validated['reorder_level'] ?? 5),
            'unit_cost_paise' => Money::toPaise((string) ($validated['unit_cost'] ?? '0')),
            'location' => $validated['location'] ?? null,
        ]);

        return ApiResponse::created($item, 'Inventory item added.');
    }

    public function recordStockTransaction(Request $request, InventoryItem $item): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $validated = $request->validate([
            'txn_type' => ['required', Rule::in(['in', 'out'])],
            'qty' => ['required', 'integer', 'min:1', 'max:100000'],
            'unit_cost' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'reference_note' => ['nullable', 'string', 'max:300'],
        ]);

        $result = DB::transaction(function () use ($request, $society, $item, $validated): JsonResponse|array {
            $locked = InventoryItem::query()->lockForUpdate()->findOrFail($item->id);
            $qty = (int) $validated['qty'];

            if ($validated['txn_type'] === 'out' && $locked->current_qty < $qty) {
                return ApiResponse::error('Insufficient inventory stock for issue.', 422, 'INSUFFICIENT_STOCK');
            }

            $newQty = $validated['txn_type'] === 'in'
                ? $locked->current_qty + $qty
                : $locked->current_qty - $qty;

            $unitCostPaise = isset($validated['unit_cost'])
                ? Money::toPaise((string) $validated['unit_cost'])
                : $locked->unit_cost_paise;

            $txn = StockTransaction::create([
                'society_id' => $society->id,
                'inventory_item_id' => $locked->id,
                'txn_type' => $validated['txn_type'],
                'qty' => $qty,
                'unit_cost_paise' => $unitCostPaise,
                'reference_note' => $validated['reference_note'] ?? null,
                'performed_by_user_id' => $request->user()?->id,
                'txn_date' => now()->toDateString(),
            ]);

            $locked->update(['current_qty' => $newQty, 'unit_cost_paise' => $unitCostPaise]);

            return ['item' => $locked->fresh(), 'transaction' => $txn];
        });

        if ($result instanceof JsonResponse) {
            return $result;
        }

        return ApiResponse::created($result, 'Stock transaction recorded.');
    }

    public function assets(): JsonResponse
    {
        return ApiResponse::success([
            'assets' => Asset::query()->with('vendor:id,vendor_code,name')->orderBy('asset_code')->get(),
        ]);
    }

    public function storeAsset(Request $request): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $validated = $request->validate([
            'vendor_id' => ['nullable', 'integer', Rule::exists('vendors', 'id')->where('society_id', $society->id)],
            'asset_code' => [
                'required',
                'string',
                'max:40',
                Rule::unique('assets', 'asset_code')->where('society_id', $society->id),
            ],
            'name' => ['required', 'string', 'max:150'],
            'category' => ['required', Rule::in(['lift', 'generator', 'cctv', 'pump', 'solar', 'gym_equipment', 'fire_safety', 'other'])],
            'location' => ['nullable', 'string', 'max:120'],
            'purchase_date' => ['nullable', 'date_format:Y-m-d'],
            'purchase_cost' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
            'warranty_until' => ['nullable', 'date_format:Y-m-d'],
            'amc_valid_until' => ['nullable', 'date_format:Y-m-d'],
            'amc_amount' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
            'next_service_date' => ['nullable', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:400'],
        ]);

        $asset = Asset::create([
            'society_id' => $society->id,
            'vendor_id' => $validated['vendor_id'] ?? null,
            'asset_code' => strtoupper(trim($validated['asset_code'])),
            'name' => trim($validated['name']),
            'category' => $validated['category'],
            'location' => $validated['location'] ?? null,
            'purchase_date' => $validated['purchase_date'] ?? null,
            'purchase_cost_paise' => Money::toPaise((string) ($validated['purchase_cost'] ?? '0')),
            'warranty_until' => $validated['warranty_until'] ?? null,
            'amc_valid_until' => $validated['amc_valid_until'] ?? null,
            'amc_amount_paise' => Money::toPaise((string) ($validated['amc_amount'] ?? '0')),
            'next_service_date' => $validated['next_service_date'] ?? null,
            'status' => 'operational',
            'notes' => $validated['notes'] ?? null,
        ]);

        return ApiResponse::created($asset->load('vendor:id,vendor_code,name'), 'Asset registered.');
    }

    public function updateAsset(Request $request, Asset $asset): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['sometimes', Rule::in(['operational', 'under_maintenance', 'retired'])],
            'amc_valid_until' => ['nullable', 'date_format:Y-m-d'],
            'next_service_date' => ['nullable', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:400'],
        ]);

        $asset->update($validated);

        return ApiResponse::success($asset->fresh('vendor:id,vendor_code,name'), 'Asset updated.');
    }
}
