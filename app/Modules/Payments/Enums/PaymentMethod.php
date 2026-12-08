<?php

namespace App\Modules\Payments\Enums;

enum PaymentMethod: string
{
    case Gcash = 'GCASH';
    case Maya = 'MAYA';
    case CardVisa = 'CARD_VISA';
    case CardMastercard = 'CARD_MASTERCARD';
}
