<?php

namespace App\Support;

use App\Models\AgriContract;
use App\Models\AgriInstallmentPayment;
use RuntimeException;

class AgriPayment
{
    public const METHODS = ['cash', 'bank_transfer', 'wallet', 'instapay', 'cheque', 'card', 'deferred'];

    /** يتحقق من تفاصيل طريقة الدفع ويرجعها منظفة */
    public static function details(array $in, float $amount): array
    {
        $method = $in['method'] ?? 'cash';
        if (!in_array($method, self::METHODS, true)) {
            throw new RuntimeException('طريقة الدفع غير صحيحة');
        }
        if ($method === 'deferred') {
            if ($amount > 0) {
                throw new RuntimeException('الآجل لا يسجل معه مبلغ محصل');
            }
            return ['method' => 'deferred'];
        }
        if ($amount <= 0) {
            return [];
        }

        $clean = fn (string $k) => trim((string) ($in[$k] ?? '')) ?: null;
        $d = [
            'method' => $method,
            'receipt_number' => $clean('receipt_number'),
            'reference' => $clean('reference'),
            'bank_name' => $clean('bank_name'),
            'cheque_number' => $clean('cheque_number'),
            'cheque_date' => $clean('cheque_date'),
        ];

        if (!$d['receipt_number']) {
            throw new RuntimeException('رقم الإيصال مطلوب');
        }
        if (in_array($method, ['bank_transfer', 'wallet', 'instapay', 'card'], true) && !$d['reference']) {
            throw new RuntimeException('رقم العملية / المرجع مطلوب');
        }
        if ($method === 'cheque' && (!$d['cheque_number'] || !$d['cheque_date'] || !$d['bank_name'])) {
            throw new RuntimeException('رقم الشيك وتاريخه واسم البنك مطلوبين');
        }
        return $d;
    }

    public static function assertReceiptIsNew(?string $number): void
    {
        if (!$number) {
            return;
        }
        $used = AgriInstallmentPayment::where('receipt_number', $number)->exists()
            || AgriContract::where(fn ($q) => $q
                ->where('down_payment_info->receipt_number', $number)
                ->orWhere('services_payment_info->receipt_number', $number))->exists();
        if ($used) {
            throw new RuntimeException("رقم الإيصال {$number} مستخدم قبل كده");
        }
    }
}