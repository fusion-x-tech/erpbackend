<?php

namespace App\Http\Requests;

use App\Models\AutomotiveService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Schema;

class PurchaseInvoiceRequest extends FormRequest
{
    public function authorize()
    {
        return true;
    }

    public function rules()
    {
        return [
            'supplier_id' => 'required|exists:suppliers,id',
            'branch_id' => 'nullable|exists:branches,id',
            'warehouse_id' => 'nullable|exists:warehouses,id',
            'currency_id' => 'nullable|exists:currencies,id',
            'tax_id' => 'nullable|exists:taxes,id',
            'treasury_id' => 'nullable|exists:treasuries,id',

            'invoice_date' => [
                'required',
                'date',
                function ($attribute, $value, $fail) {
                    if ($this->due_date && strtotime($value) > strtotime($this->due_date)) {
                        $fail('تاريخ الفاتورة يجب أن يكون قبل أو يساوي تاريخ الاستحقاق.');
                    }
                },
            ],

            'due_date' => 'nullable|date|after_or_equal:invoice_date',

            'payment_method' => 'nullable|string|in:cash,credit,check',
            'note' => 'nullable|string',

            'paid_amount' => 'nullable|numeric|min:0',
            'idempotency_key' => 'nullable|uuid',

            'items' => 'required|array|min:1',

            // ✅ التحقق من أن المنتج مش خدمة (زي غسيل السيارة)
            'items.*.product_id' => [
                'nullable',
                'integer',
                function ($attribute, $value, $fail) {
                    if (!$value) return;
                    // نتحقق إن المنتج مش مرتبط بخدمة من نوع service
                    $isService = AutomotiveService::query()
                        ->where('product_id', $value)
                        ->where('item_type', 'service')
                        ->exists();

                    if ($isService) {
                        $arabic = str_starts_with(strtolower((string) $this->header('Accept-Language', 'en')), 'ar');
                        // نجيب اسم المنتج عشان الرسالة تكون أوضح
                        $productName = \App\Models\Product::query()
                            ->where('id', $value)
                            ->value('name');

                        $fail($arabic
                            ? ($productName ? "المنتج \"{$productName}\" خدمة ولا يمكن إضافته إلى فاتورة مشتريات." : 'لا يمكن إضافة خدمة إلى فاتورة مشتريات.')
                            : ($productName ? "Product \"{$productName}\" is a service and cannot be added to a purchase invoice." : 'Services cannot be added to a purchase invoice.'));
                    }
                },
            ],

            'items.*.quantity' => 'required|numeric|min:1',
            'items.*.price' => 'required|numeric|min:0',
            'items.*.discount' => 'nullable|numeric|min:0|max:100',
            'items.*.tax' => 'nullable|numeric|min:0',
            'items.*.unit_id' => 'nullable|exists:units,id',
            'items.*.unit_label' => 'nullable|string|max:60',
            'items.*.barcode' => 'nullable|string|max:100',
            'items.*.sku' => 'nullable|string|max:100',
            'items.*.new_product' => 'nullable|array',
            'items.*.new_product.approved' => 'nullable|boolean',
            'items.*.new_product.name' => 'nullable|string|max:255',
            'items.*.new_product.original_name' => 'nullable|string|max:255',
            'items.*.new_product.barcode' => 'nullable|string|max:100',
            'items.*.new_product.sku' => 'nullable|string|max:100',
            'items.*.new_product.unit' => 'nullable|string|max:60',
            'items.*.new_product.unit_id' => 'nullable|exists:units,id',
            'items.*.new_product.sale_price' => 'nullable|numeric|min:0',
            'items.*.new_product.category_id' => 'nullable|exists:categories,id',
            'items.*.new_product.create_unit' => 'nullable|boolean',
            'items.*.color_id' => 'nullable|exists:colors,id',
            // This installation stores color/size variants without a product_variants table.
            // Do not make validation query a table that is not part of the deployed schema.
            'items.*.product_variant_id' => [
                'nullable',
                'integer',
                ...(Schema::hasTable('product_variants') ? ['exists:product_variants,id'] : []),
            ],
            'items.*' => [function ($attribute, $value, $fail) {
                if (!is_array($value)) return;
                if (!empty($value['product_id'])) return;

                $identity = array_merge($value, $value['new_product'] ?? []);
                $existingProduct = app(\App\Services\PurchaseInvoiceProductService::class)->findExisting($identity);
                if ($existingProduct) return;

                $arabic = str_starts_with(strtolower((string) $this->header('Accept-Language', 'en')), 'ar');
                if (empty($value['new_product']['approved'])) {
                    $fail($arabic
                        ? 'لم يتم العثور على منتج مطابق. راجع الصنف ووافق على إنشاء منتج جديد.'
                        : 'No matching product was found. Review the line and approve creating a new product.');
                    return;
                }

                if (empty(trim((string) ($value['new_product']['name'] ?? '')))) {
                    $fail($arabic ? 'اسم المنتج الجديد مطلوب.' : 'The new product name is required.');
                }
            }],
        ];
    }

    public function messages()
    {
        $arabic = str_starts_with(strtolower((string) $this->header('Accept-Language', 'en')), 'ar');
        return [
            'due_date.after_or_equal' => $arabic ? 'تاريخ الاستحقاق يجب أن يكون بعد أو يساوي تاريخ الفاتورة.' : 'The due date must be on or after the invoice date.',
            'payment_method.in' => $arabic ? 'طريقة الدفع يجب أن تكون نقدًا أو آجلًا أو شيكًا.' : 'Payment method must be cash, credit, or check.',
            'items.*.discount.max' => $arabic ? 'نسبة الخصم لا تتجاوز 100%.' : 'Discount cannot exceed 100%.',
            'items.*.quantity.min' => $arabic ? 'الكمية يجب أن تكون 1 على الأقل.' : 'Quantity must be at least 1.',
            'items.*.unit_id.exists' => $arabic ? 'الوحدة المحددة غير موجودة. اترك الوحدة فارغة لاستخدام وحدة المنتج الأساسية.' : 'The selected unit does not exist. Leave it empty to use the product base unit.',
            'items.*.new_product.approved.accepted' => $arabic ? 'يجب الموافقة على إنشاء المنتج الجديد.' : 'Approval is required to create the new product.',
            'items.*.new_product.name.required_with' => $arabic ? 'اسم المنتج الجديد مطلوب.' : 'The new product name is required.',
            'items.*.new_product.unit_id.exists' => $arabic ? 'الوحدة المحددة غير موجودة.' : 'The selected unit does not exist.',
        ];
    }
}
