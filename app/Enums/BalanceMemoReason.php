<?php

namespace App\Enums;

enum BalanceMemoReason: string
{
    case Opening = 'opening';
    case YearRollover = 'year_rollover';
    case AccountTransfer = 'account_transfer';
    // حركة بدون درج: خدمة أو منتج بين الطرفين بتغيّر الرصيد بس (قرار 1/12/2026)
    case NoDrawer = 'no_drawer';

    public function label(): string
    {
        return match ($this) {
            self::Opening => 'رصيد افتتاحي',
            self::YearRollover => 'ترحيل سنة',
            self::AccountTransfer => 'ترحيل من حساب',
            self::NoDrawer => 'بدون درج',
        };
    }
}
