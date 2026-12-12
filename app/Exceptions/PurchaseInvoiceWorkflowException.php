<?php

namespace App\Exceptions;

use RuntimeException;

class PurchaseInvoiceWorkflowException extends RuntimeException
{
    public function __construct(
        private readonly string $messageAr,
        private readonly string $messageEn,
    ) {
        parent::__construct($messageEn);
    }

    public function forLocale(string $locale): string
    {
        return str_starts_with(strtolower($locale), 'ar') ? $this->messageAr : $this->messageEn;
    }
}
