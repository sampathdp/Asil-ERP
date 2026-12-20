<?php

namespace App\Modules\Sales\Enums;

enum PaymentTerms: string
{
    case Cash = 'cash';
    case Credit = 'credit';

    public function label(): string
    {
        return ucfirst($this->value);
    }
}
