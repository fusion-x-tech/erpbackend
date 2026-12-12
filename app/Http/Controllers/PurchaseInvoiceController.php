<?php

namespace App\Http\Controllers;

use App\Http\Requests\PurchaseInvoiceRequest;
use App\Exceptions\PurchaseInvoiceWorkflowException;
use App\Http\Resources\PurchaseInvoiceResource;
use App\Models\Admin;
use App\Models\Product;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseInvoiceItem;
use App\Models\PurchaseInvoicePayment;
use App\Models\Treasury;
use App\Models\TreasuryTransaction;
use App\Models\User;
use App\Services\SupplierInvoiceReader;
use App\Services\WorkflowPostingService;
use App\Services\InventoryMovementService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class PurchaseInvoiceController extends Controller
{


    public function readSupplierInvoice(Request $request, SupplierInvoiceReader $reader)
    {
        $arabic = str_starts_with(strtolower((string) $request->header('Accept-Language', 'en')), 'ar');
        $validated = $request->validate([
            'file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:10240'],
        ]);

        try {
            return response()->json([
                'result' => 'Success',
                'data' => $reader->read($validated['file']),
            ]);
        } catch (\Throwable $exception) {
            Log::warning('Supplier invoice reading failed', [
                'exception' => $exception::class,
                'message' => $exception->getMessage(),
            ]);

            return response()->json([
                'result' => 'Error',
                'message' => $arabic
                    ? 'تعذر قراءة الفاتورة. تأكد من وضوح الملف وإعداد خدمة الذكاء الاصطناعي ثم حاول مرة أخرى.'
                    : 'Could not read the invoice. Check the file clarity and AI service configuration, then try again.',
            ], 422);
        }
    }


    public function store(PurchaseInvoiceRequest $request, WorkflowPostingService $posting)
    {
        DB::beginTransaction();

        try {
            $idempotencyKey = (string) $request->input('idempotency_key');
            $existingInvoice = $idempotencyKey !== ''
                ? PurchaseInvoice::query()->where('idempotency_key', $idempotencyKey)->first()
                : null;
            if ($existingInvoice) {
                DB::rollBack();
                return $this->purchaseInvoiceCreatedResponse($existingInvoice, null);
            }

            // ============================================================
            // رقم الفاتورة (مع التأكد إنه مش مكرر)
            // ============================================================
            do {
                $invoiceNumber = 'PI-' . now()->format('Ymd') . '-' . rand(1000, 9999);
            } while (PurchaseInvoice::where('invoice_number', $invoiceNumber)->exists());

            // ============================================================
            // حساب المجاميع
            // ============================================================
            $subtotal      = 0;
            $discountTotal = 0;
            $taxTotal      = 0;

            foreach ($request->items as $item) {
                $lineSubtotal = $item['quantity'] * $item['price'];
                $lineDiscount = $lineSubtotal * (($item['discount'] ?? 0) / 100); // الخصم نسبة مئوية
                $lineTax      = $item['tax'] ?? 0;                                 // الضريبة مبلغ ثابت

                $subtotal      += $lineSubtotal;
                $discountTotal += $lineDiscount;
                $taxTotal      += $lineTax;
            }

            $subtotal      = round($subtotal, 2);
            $discountTotal = round($discountTotal, 2);
            $taxTotal      = round($taxTotal, 2);
            $total         = round($subtotal - $discountTotal + $taxTotal, 2);
            $paidAmount    = round((float) ($request->paid_amount ?? 0), 2);
            $remaining     = round($total - $paidAmount, 2);

            // ============================================================
            // فحوصات الدفع قبل ما نعمل أي حاجة
            // ============================================================
            $isCashPayment = $request->payment_method === 'cash' && $paidAmount > 0;

            if ($paidAmount > $total) {
                throw new \Exception('المبلغ المدفوع أكبر من إجمالي الفاتورة');
            }

            if ($isCashPayment && !$request->treasury_id) {
                // من غير الخزينة الفاتورة كانت بتتسجل "مدفوعة" بدون أي حركة خزينة
                throw new \Exception('يجب اختيار الخزينة عند الدفع النقدي');
            }

            // ============================================================
            // إنشاء الفاتورة
            // ============================================================
            $invoice = PurchaseInvoice::create([
                'invoice_number'   => $invoiceNumber,
                'idempotency_key'  => $idempotencyKey,
                'supplier_id'      => $request->supplier_id,
                'branch_id'        => $request->branch_id,
                'warehouse_id'     => $request->warehouse_id,
                'currency_id'      => $request->currency_id,
                'tax_id'           => $request->tax_id,
                'treasury_id'      => $request->treasury_id,
                'invoice_date'     => $request->invoice_date,
                'due_date'         => $request->due_date,
                'payment_method'   => $request->payment_method,
                'note'             => $request->note,
                'paid_amount'      => $paidAmount,
                'remaining_amount' => $remaining,
                'subtotal'         => $subtotal,
                'discount_total'   => $discountTotal,
                'tax_total'        => $taxTotal,
                'total_amount'     => $total,
            ]);

            // ============================================================
            // البنود + حركة المخزون + تثبيت تكلفة المنتج على سعر الشراء
            // ============================================================
            foreach ($request->items as $item) {
                $resolvedProduct = app(\App\Services\PurchaseInvoiceProductService::class)->resolve(
                    $item,
                    (int) $request->supplier_id,
                    $invoice,
                );
                $item['product_id'] = (int) $resolvedProduct['product']->id;
                $item['unit_id'] = $resolvedProduct['unit_id'];

                $lineSubtotal = $item['quantity'] * $item['price'];
                $lineDiscount = $lineSubtotal * (($item['discount'] ?? 0) / 100);
                $lineTax      = $item['tax'] ?? 0;
                $lineTotal    = $lineSubtotal - $lineDiscount + $lineTax;

                $productUnitId = null;
                if (!empty($item['unit_id'])) {
                    $productUnitId = DB::table('product_units')
                        ->where('product_id', $item['product_id'])
                        ->where('unit_id', $item['unit_id'])
                        ->value('id');

                    if (!$productUnitId) {
                        throw new \RuntimeException('الوحدة المحددة غير مهيأة لهذا المنتج. اترك الوحدة فارغة أو أضفها من إعدادات المنتج.');
                    }
                }

                PurchaseInvoiceItem::create([
                    'purchase_invoice_id' => $invoice->id,
                    'product_id'          => $item['product_id'],
                    'product_variant_id'  => $item['product_variant_id'] ?? null,
                    'size_id'             => $item['size_id'] ?? null,
                    'quantity'            => $item['quantity'],
                    'product_unit_id'     => $productUnitId,
                    'color_id'            => $item['color_id'] ?? null,
                    'price'               => $item['price'],
                    'discount'            => $item['discount'] ?? 0, // النسبة المئوية
                    'tax'                 => $item['tax'] ?? 0,
                    'total'               => $lineTotal,             // بعد الخصم والضريبة
                ]);

                $tenantId = auth()->user()?->tenant_id
                    ?: (app()->bound('currentTenantId') ? (int) app('currentTenantId') : null);

                app(InventoryMovementService::class)->apply([
                    'product_id'      => $item['product_id'],
                    'product_unit_id' => $productUnitId,
                    'size_id'         => $item['size_id'] ?? null,
                    'color_id'        => $item['color_id'] ?? null,
                    'branch_id'       => $request->branch_id,
                    'warehouse_id'    => $request->warehouse_id,
                    'movement_type'   => 'purchase',
                    'quantity_delta'  => $item['quantity'],
                    'unit_cost'       => $item['price'],
                    'reference_type'  => PurchaseInvoice::class,
                    'reference_id'    => $invoice->id,
                    'notes'           => "Purchase invoice {$invoice->invoice_number}",
                ], $tenantId ? (int) $tenantId : null);

                // Purchase invoices can receive stock into another branch of
                // the same tenant. Keep tenant isolation, but don't hide the
                // product solely because its branch differs from the actor's.
                $product = Product::query()
                    ->withoutGlobalScope('branch')
                    ->lockForUpdate()
                    ->find($item['product_id']);
                if ($product) {
                    $this->updateProductCostFromPurchase(
                        $product,
                        (float) $item['quantity'],
                        (float) $item['price'],
                        $invoice,
                        auth()->user(),
                    );
                }

                DB::table('product_warehouse')
                    ->where('product_id', $item['product_id'])
                    ->where('warehouse_id', $request->warehouse_id)
                    ->update([
                        'cost' => round((float) $item['price'], 2),
                        'updated_at' => now(),
                    ]);

                if ($productUnitId) {
                    DB::table('product_units')->where('id', $productUnitId)->update([
                        'cost_price' => round((float) $item['price'], 2),
                        'updated_at' => now(),
                    ]);
                }
            }

            // ============================================================
            // ✅ الخزينة: خصم الرصيد + تسجيل حركة الخزينة + دفعة الفاتورة
            // ============================================================
            $treasuryTransaction = null;

            if ($isCashPayment) {
                $treasury = Treasury::lockForUpdate()->find($request->treasury_id);

                if (!$treasury) {
                    throw new \Exception('الخزينة غير موجودة');
                }

                if ((float) $treasury->balance < $paidAmount) {
                    throw new \Exception('رصيد الخزنة غير كافي');
                }

                $balanceBefore = round((float) $treasury->balance, 2);
                $treasury->decrement('balance', $paidAmount);
                $balanceAfter = round($balanceBefore - $paidAmount, 2);

                $actor = auth()->user();

                $txData = [
                    'treasury_id'    => $treasury->id,
                    'reference_type' => PurchaseInvoice::class,
                    'reference_id'   => $invoice->id,
                    'type'           => 'out',
                    'amount'         => $paidAmount,
                    'description'    => "دفعة لفاتورة مشتريات رقم {$invoice->invoice_number}",
                    'created_by'     => $actor instanceof User ? $actor->id : null,
                ];

                // أعمدة اختيارية: بتتسجل بس لو موجودة فعلاً في جدول treasury_transactions
                $txTable  = (new TreasuryTransaction())->getTable();
                $optional = [
                    'balance_before'   => $balanceBefore,
                    'balance_after'    => $balanceAfter,
                    'branch_id'        => $request->branch_id,
                    'supplier_id'      => $request->supplier_id,
                    'payment_method'   => 'cash',
                    'transaction_date' => $request->invoice_date ?? now()->toDateString(),
                    'date'             => $request->invoice_date ?? now()->toDateString(),
                ];
                foreach ($optional as $column => $value) {
                    if (\Illuminate\Support\Facades\Schema::hasColumn($txTable, $column)) {
                        $txData[$column] = $value;
                    }
                }

                $treasuryTransaction = TreasuryTransaction::create($txData);

                $payment = PurchaseInvoicePayment::create([
                    'purchase_invoice_id' => $invoice->id,
                    'treasury_id'         => $treasury->id,
                    'amount'              => $paidAmount,
                    'payment_date'        => $request->invoice_date ?? now()->toDateString(),
                    'payment_method'      => 'cash',
                    'created_by'          => $actor?->id,
                    'created_by_type'     => $actor ? $actor::class : null,
                    'notes'               => 'دفعة عند إنشاء الفاتورة',
                ]);

                $posting->postPurchasePayment($invoice, $payment);
            }

            // ============================================================
            // القيد المحاسبي
            // ============================================================
            $journal = $posting->postPurchase($invoice);
            $invoice->update([
                'posting_journal_entry_id' => $journal?->id,
                'workflow_status'          => $journal ? 'posted' : 'pending_finance',
            ]);

            DB::commit();

            return $this->purchaseInvoiceCreatedResponse($invoice, $treasuryTransaction?->id);
        } catch (\Throwable $e) {
            DB::rollBack();

            $existingInvoice = $request->filled('idempotency_key')
                ? PurchaseInvoice::query()->where('idempotency_key', $request->input('idempotency_key'))->first()
                : null;
            if ($existingInvoice) {
                return $this->purchaseInvoiceCreatedResponse($existingInvoice, null);
            }

            Log::error('Purchase invoice creation failed', [
                'error' => $e->getMessage(),
                'file'  => $e->getFile(),
                'line'  => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]);

            $locale = (string) $request->header('Accept-Language', 'en');
            $message = $e instanceof PurchaseInvoiceWorkflowException
                ? $e->forLocale($locale)
                : (str_starts_with(strtolower($locale), 'ar')
                    ? 'تعذر حفظ فاتورة المشتريات. راجع البيانات وحاول مرة أخرى.'
                    : 'Could not save the purchase invoice. Review the data and try again.');

            return response()->json([
                'result'  => 'Error',
                'message' => $message,
                'error'   => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    private function purchaseInvoiceCreatedResponse(PurchaseInvoice $invoice, ?int $treasuryTransactionId)
    {
        return response()->json([
            'data' => new PurchaseInvoiceResource($invoice->load(
                'supplier', 'branch', 'warehouse', 'currency', 'tax', 'treasury',
                'items.product', 'items.unit', 'items.color', 'items.size',
            )),
            'treasury_transaction_id' => $treasuryTransactionId,
            'result' => 'Success',
            'message' => 'Purchase invoice created successfully',
            'status' => 200,
        ]);
    }

    // ========== show ==========
    public function show($id)
    {
        try {
            $invoice = PurchaseInvoice::with([
                'supplier',
                'branch',
                'warehouse',
                'currency',
                'tax',
                'treasury',
                'items.product',
                'items.unit',
                'items.color',
                'items.size',
                'payments.treasury',
            ])->findOrFail($id);

            return response()->json([
                'data' => new PurchaseInvoiceResource($invoice),
                'result' => 'Success',
                'message' => 'Purchase invoice fetched successfully',
                'status' => 200,
            ]);

        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json([
                'result' => 'Error',
                'message' => 'Purchase invoice not found',
                'status' => 404,
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'result' => 'Error',
                'message' => $e->getMessage(),
                'status' => 500,
            ]);
        }
    }

    // ========== index ==========
    public function index(Request $request)
    {
        try {
            $filters = $request->input('filters', []);
            $orderBy = $request->input('orderBy', 'id');
            $orderDir = $request->input('orderByDirection', 'desc');
            $perPage = $request->input('perPage', 10);
            $paginate = $request->boolean('paginate', true);

            $query = PurchaseInvoice::with([
                'supplier',
                'branch',
                'warehouse',
                'currency',
                'tax',
                'treasury',
                'items.product',
                'items.unit',
                'items.color',
                'items.size',
                'payments.treasury',
            ]);

            // تطبيق الفلاتر
            if (!empty($filters['invoice_number'])) {
                $query->where('invoice_number', 'like', '%' . $filters['invoice_number'] . '%');
            }

            if (!empty($filters['supplier_id'])) {
                $query->where('supplier_id', $filters['supplier_id']);
            }

            if (!empty($filters['branch_id'])) {
                $query->where('branch_id', $filters['branch_id']);
            }

            if (!empty($filters['warehouse_id'])) {
                $query->where('warehouse_id', $filters['warehouse_id']);
            }

            if (!empty($filters['treasury_id'])) {
                $query->where('treasury_id', $filters['treasury_id']);
            }

            if (!empty($filters['payment_method'])) {
                $query->where('payment_method', $filters['payment_method']);
            }

            if (!empty($filters['currency_id'])) {
                $query->where('currency_id', $filters['currency_id']);
            }

            if (!empty($filters['date_from'])) {
                $query->whereDate('invoice_date', '>=', $filters['date_from']);
            }

            if (!empty($filters['date_to'])) {
                $query->whereDate('invoice_date', '<=', $filters['date_to']);
            }

            // ================= SORT =================
            $query->orderBy($orderBy, $orderDir);

            // ================= PAGINATION =================
            if ($paginate) {
                $invoices = $query->paginate($perPage);

                return response()->json([
                    'data' => PurchaseInvoiceResource::collection($invoices->items()),
                    'links' => [
                        'first' => $invoices->url(1),
                        'last' => $invoices->url($invoices->lastPage()),
                        'prev' => $invoices->previousPageUrl(),
                        'next' => $invoices->nextPageUrl(),
                    ],
                    'meta' => [
                        'current_page' => $invoices->currentPage(),
                        'from' => $invoices->firstItem(),
                        'last_page' => $invoices->lastPage(),
                        'per_page' => $invoices->perPage(),
                        'total' => $invoices->total(),
                    ],
                    'result' => 'Success',
                    'message' => 'Purchase invoices fetched successfully',
                    'status' => 200,
                ]);
            }

            // ================= NON PAGINATED =================
            $invoices = $query->get();

            return response()->json([
                'data' => PurchaseInvoiceResource::collection($invoices),
                'result' => 'Success',
                'message' => 'Purchase invoices fetched successfully',
                'status' => 200,
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'result' => 'Error',
                'message' => $e->getMessage(),
                'status' => 500,
            ]);
        }
    }
    
    
    // ========== pay ==========
    public function pay(Request $request, PurchaseInvoice $invoice, WorkflowPostingService $posting)
    {
        $data = $request->validate([
            'amount' => 'required|numeric|min:0.01',
            'treasury_id' => 'required|exists:treasuries,id',
            'payment_date' => 'nullable|date',
            'payment_method' => 'nullable|string|max:40',
            'reference_number' => 'nullable|string|max:255',
            'notes' => 'nullable|string|max:2000',
        ]);

        DB::beginTransaction();
        try {
            $invoice = PurchaseInvoice::query()->lockForUpdate()->findOrFail($invoice->id);
            $amount = (float) $data['amount'];
            $remaining = (float) $invoice->remaining_amount;
            $newPaid = (float) $invoice->paid_amount + $amount;
            if ($amount > $remaining) {
                throw new \RuntimeException('Amount exceeds the remaining invoice value after returns');
            }
            $treasuryId = $data['treasury_id'];
            if (!$treasuryId) throw new \RuntimeException('Treasury is required for a purchase payment');
            $treasury = Treasury::lockForUpdate()->findOrFail($treasuryId);
            if ($treasury->balance < $amount) throw new \RuntimeException('رصيد الخزنة غير كافي');
            $treasury->decrement('balance', $amount);
            $paymentDate = !empty($data['payment_date']) ? $data['payment_date'] : now()->toDateString();
            $paymentMethod = $data['payment_method'] ?? 'cash';
            TreasuryTransaction::create(['treasury_id' => $treasury->id, 'reference_type' => PurchaseInvoice::class, 'reference_id' => $invoice->id, 'type' => 'out', 'amount' => $amount, 'description' => "دفعة سداد فاتورة مشتريات رقم {$invoice->invoice_number} بتاريخ {$paymentDate}", 'created_by' => auth()->user() instanceof User ? auth()->user()->id : null]);
            $actor = auth()->user();
            $payment = PurchaseInvoicePayment::create([
                'purchase_invoice_id' => $invoice->id,
                'treasury_id' => $treasury->id,
                'amount' => $amount,
                'payment_date' => $paymentDate,
                'payment_method' => $paymentMethod,
                'reference_number' => $data['reference_number'] ?? null,
                'created_by' => $actor instanceof User ? $actor->id : null,
                'created_by_type' => $actor ? $actor::class : null,
                'notes' => $data['notes'] ?? null,
            ]);
            $posting->postPurchasePayment($invoice, $payment);
            $invoice->update([
                'treasury_id' => $treasury->id,
                'paid_amount' => $newPaid,
                'remaining_amount' => max(0, (float) $invoice->total_amount - $newPaid - (float) $invoice->returned_amount),
            ]);
            DB::commit();
            $updatedInvoice = $invoice->fresh()->load(['supplier', 'branch', 'warehouse', 'currency', 'tax', 'treasury', 'items.product', 'items.unit', 'items.color', 'items.size', 'payments.treasury']);
            return response()->json([
                'message' => 'Payment updated successfully',
                'invoice' => new PurchaseInvoiceResource($updatedInvoice),
                'payment' => [
                    'id' => $payment->id,
                    'amount' => (float) $payment->amount,
                    'payment_date' => $payment->payment_date?->toDateString(),
                    'payment_method' => $payment->payment_method,
                    'reference_number' => $payment->reference_number,
                    'treasury_id' => $payment->treasury_id,
                    'journal_entry_id' => $payment->journal_entry_id,
                    'notes' => $payment->notes,
                ],
                'remaining' => (float) $updatedInvoice->remaining_amount,
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    // ========== update ==========
    public function update(PurchaseInvoiceRequest $request, $id, WorkflowPostingService $posting)
    {
        $actor = $request->user() ?: auth()->user();
        $role = $actor?->getAttribute('role');
        $roleName = is_object($role) ? (string) ($role->name ?? '') : (string) ($role ?? '');
        $isAdmin = $actor instanceof Admin
            || (bool) ($actor?->super_admin ?? false)
            || str_contains(strtolower(trim($roleName)), 'admin');
        abort_unless(
            $actor && ($isAdmin || (method_exists($actor, 'hasPermission') && $actor->hasPermission('purchases-invoices.update'))),
            403,
            'ليس لديك صلاحية تعديل فواتير المشتريات المرحّلة.'
        );

        DB::beginTransaction();

        try {
            // جلب الفاتورة القديمة
            $invoice = PurchaseInvoice::with('items')->findOrFail($id);
            if ($invoice->workflow_status === 'cancelled') {
                throw new \RuntimeException('لا يمكن تعديل فاتورة مشتريات ملغاة.');
            }

            // حفظ البيانات القديمة للمقارنة
            $oldPaidAmount = round((float) $invoice->paid_amount, 2);
            $oldTreasuryId = $invoice->treasury_id;
            $oldPaymentMethod = $invoice->payment_method;

            // ✅ حساب المجاميع الجديدة بشكل صحيح
            $subtotal = 0;
            $discountTotal = 0;
            $taxTotal = 0;

            foreach ($request->items as $item) {
                $lineSubtotal = $item['quantity'] * $item['price'];
                $lineDiscount = $lineSubtotal * (($item['discount'] ?? 0) / 100);
                $lineTax = $item['tax'] ?? 0;

                $subtotal += $lineSubtotal;
                $discountTotal += $lineDiscount;
                $taxTotal += $lineTax;
            }

            $total = $subtotal - $discountTotal + $taxTotal;
            $newPaidAmount = $request->payment_method === 'credit'
                ? 0.0
                : round((float) ($request->paid_amount ?? 0), 2);
            if ($newPaidAmount > $total) {
                throw new \RuntimeException('المبلغ المدفوع أكبر من إجمالي الفاتورة');
            }
            if ($request->payment_method === 'cash' && $newPaidAmount > 0 && !$request->treasury_id) {
                throw new \RuntimeException('يجب اختيار الخزينة عند الدفع النقدي');
            }
            $remaining = $total - $newPaidAmount;

            // 1️⃣ **عكس حركات المخزون القديمة**
            foreach ($invoice->items as $oldItem) {
                $product = Product::query()
                    ->withoutGlobalScope('branch')
                    ->lockForUpdate()
                    ->find($oldItem->product_id);
                if ($product) {
                    $product->decrement('stock', $oldItem->quantity);
                }

                DB::table('product_warehouse')
                    ->where('product_id', $oldItem->product_id)
                    ->where('warehouse_id', $invoice->warehouse_id)
                    ->decrement('stock', $oldItem->quantity);
            }

            // 2️⃣ **حذف الأصناف القديمة**
            PurchaseInvoiceItem::where('purchase_invoice_id', $invoice->id)->delete();

            // 3️⃣ **تحديث الفاتورة**
            $invoice->update([
                'supplier_id' => $request->supplier_id,
                'branch_id' => $request->branch_id,
                'warehouse_id' => $request->warehouse_id,
                'currency_id' => $request->currency_id,
                'tax_id' => $request->tax_id,
                'treasury_id' => $request->treasury_id,
                'invoice_date' => $request->invoice_date,
                'due_date' => $request->due_date,
                'payment_method' => $request->payment_method,
                'note' => $request->note,
                'paid_amount' => $newPaidAmount,
                'remaining_amount' => $remaining,
                'subtotal' => $subtotal,
                'discount_total' => $discountTotal,
                'tax_total' => $taxTotal,
                'total_amount' => $total,
            ]);

            // 4️⃣ **إضافة الأصناف الجديدة**
            foreach ($request->items as $item) {
                $lineSubtotal = $item['quantity'] * $item['price'];
                $lineDiscount = $lineSubtotal * (($item['discount'] ?? 0) / 100);
                $lineTax = $item['tax'] ?? 0;
                $lineTotal = $lineSubtotal - $lineDiscount + $lineTax;

                PurchaseInvoiceItem::create([
                    'purchase_invoice_id' => $invoice->id,
                    'product_id' => $item['product_id'],
                    // ❌ شيل product_variant_id
                    // 'product_variant_id' => $item['product_variant_id'] ?? null,
                    'quantity' => $item['quantity'],
                    'product_unit_id' => $item['unit_id'] ?? null,
                    'color_id' => $item['color_id'] ?? null,
                    'price' => $item['price'],
                    'discount' => $item['discount'] ?? 0,
                    'tax' => $item['tax'] ?? 0,
                    'total' => $lineTotal,
                ]);

                $product = Product::query()
                    ->withoutGlobalScope('branch')
                    ->lockForUpdate()
                    ->find($item['product_id']);
                if ($product) {
                    $this->updateProductCostFromPurchase(
                        $product,
                        (float) $item['quantity'],
                        (float) $item['price'],
                        $invoice,
                        $actor,
                    );
                    $product->increment('stock', $item['quantity']);
                }

                $pivot = DB::table('product_warehouse')
                    ->where('product_id', $item['product_id'])
                    ->where('warehouse_id', $request->warehouse_id)
                    ->first();

                if ($pivot) {
                    DB::table('product_warehouse')
                        ->where('product_id', $item['product_id'])
                        ->where('warehouse_id', $request->warehouse_id)
                        ->update([
                            'stock' => DB::raw('stock + ' . (float) $item['quantity']),
                            'cost' => round((float) $item['price'], 2),
                            'updated_at' => now(),
                        ]);
                } else {
                    DB::table('product_warehouse')->insert([
                        'product_id' => $item['product_id'],
                        'warehouse_id' => $request->warehouse_id,
                        'stock' => $item['quantity'],
                        'cost' => round((float) $item['price'], 2),
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }

            // 5️⃣ **معالجة الخزينة**
            $hasActivePayments = PurchaseInvoicePayment::query()
                ->where('purchase_invoice_id', $invoice->id)
                ->exists();
            $cashPaymentChanged = ($oldPaymentMethod === 'cash' ? $oldPaidAmount : 0.0)
                !== ($request->payment_method === 'cash' ? $newPaidAmount : 0.0)
                || (
                    ($oldPaymentMethod === 'cash' || $request->payment_method === 'cash')
                    && (int) $oldTreasuryId !== (int) $request->treasury_id
                )
                || ($request->payment_method === 'credit' && $hasActivePayments);

            if ($cashPaymentChanged) {
                $oldPayments = PurchaseInvoicePayment::query()
                    ->where('purchase_invoice_id', $invoice->id)
                    ->lockForUpdate()
                    ->get();
                foreach ($oldPayments as $oldPayment) {
                    $posting->reversePurchasePayment($invoice, $oldPayment);
                    $oldPayment->delete();
                }
            }

            TreasuryTransaction::where('reference_type', PurchaseInvoice::class)
                ->where('reference_id', $invoice->id)
                ->delete();

            if ($oldPaymentMethod === 'cash' && $oldPaidAmount > 0 && $oldTreasuryId) {
                $oldTreasury = Treasury::find($oldTreasuryId);
                if ($oldTreasury) {
                    $oldTreasury->increment('balance', $oldPaidAmount);
                }
            }

            if ($request->payment_method === 'cash' && $newPaidAmount > 0 && $request->treasury_id) {
                TreasuryTransaction::create([
                    'treasury_id' => $request->treasury_id,
                    'reference_type' => PurchaseInvoice::class,
                    'reference_id' => $invoice->id,
                    'type' => 'out',
                    'amount' => $newPaidAmount,
                    'description' => "تحديث فاتورة مشتريات رقم {$invoice->invoice_number}",
                    'created_at' => now(),
                ]);

                $treasury = Treasury::find($request->treasury_id);
                if ($treasury) {
                    $treasury->decrement('balance', $newPaidAmount);
                }
            }

            if ($cashPaymentChanged && $request->payment_method === 'cash' && $newPaidAmount > 0) {
                $actor = $request->user() ?: auth()->user();
                $payment = PurchaseInvoicePayment::create([
                    'purchase_invoice_id' => $invoice->id,
                    'treasury_id' => $request->treasury_id,
                    'amount' => $newPaidAmount,
                    'payment_date' => $request->invoice_date ?? now()->toDateString(),
                    'payment_method' => 'cash',
                    'created_by' => $actor instanceof User ? $actor->id : null,
                    'created_by_type' => $actor ? $actor::class : null,
                    'notes' => 'إعادة تسجيل الدفعة النقدية عند تعديل الفاتورة',
                ]);

                if (!$posting->postPurchasePayment($invoice, $payment)) {
                    throw new \RuntimeException('تعذر تسجيل دفعة فاتورة المشتريات في الحسابات والمصروفات.');
                }
            }

            $freshInvoice = $invoice->fresh()->load('items.product');
            $journal = $freshInvoice->workflow_status === 'posted'
                ? $posting->repostPurchase($freshInvoice)
                : $posting->postPurchase($freshInvoice);
            $invoice->update(['posting_journal_entry_id' => $journal?->id, 'workflow_status' => $journal ? 'posted' : 'pending_finance']);
            DB::commit();

            return response()->json([
                'data' => new PurchaseInvoiceResource(
                    $invoice->load(
                        'supplier',
                        'branch',
                        'warehouse',
                        'currency',
                        'tax',
                        'treasury',
                        'items.product',
                        'items.unit',
                        'items.color',
                        'items.size',
                    )
                ),
                'result' => 'Success',
                'message' => 'Purchase invoice updated successfully',
                'status' => 200,
            ]);

        } catch (\Exception $e) {
            DB::rollBack();

            Log::error('Purchase invoice update failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'invoice_id' => $id
            ]);

            return response()->json([
                'result' => 'Error',
                'message' => $e->getMessage() ?: 'فشل تحديث فاتورة المشتريات',
                'error' => $e->getMessage() ?: 'فشل تحديث فاتورة المشتريات'
            ], 500);
        }
    }

    private function updateProductCostFromPurchase(
        Product $product,
        float $quantity,
        float $purchaseCost,
        PurchaseInvoice $invoice,
        ?Model $actor,
    ): void {
        if ($quantity <= 0) {
            return;
        }

        $oldCost = (float) ($product->cost ?? 0);
        // The purchase invoice price is the source of truth. Do not calculate
        // a weighted average: changing 5 to 4 must make the product cost 4.
        $newCost = round($purchaseCost, 2);

        if (round($oldCost, 2) === $newCost) {
            return;
        }

        $product->update(['cost' => $newCost]);

        $activityLogger = activity()
            ->performedOn($product)
            ->withProperties([
                'old' => ['cost' => $oldCost],
                'attributes' => ['cost' => $newCost],
                'purchase_invoice' => [
                    'id' => $invoice->id,
                    'invoice_number' => $invoice->invoice_number,
                ],
            ]);

        if ($actor) {
            $activityLogger->causedBy($actor);
        }

        $activity = $activityLogger->log('تغيير تكلفة المنتج من فاتورة مشتريات');

        app(\App\Services\SystemNotificationService::class)->productCostChanged(
            $product,
            $invoice,
            $oldCost,
            $newCost,
            $actor,
            (string) ($activity?->id ?? Str::uuid()),
        );
    }

}
