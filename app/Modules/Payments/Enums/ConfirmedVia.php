<?php

namespace App\Modules\Payments\Enums;

/** How the server learned the gateway's answer. There is deliberately no CLIENT. */
enum ConfirmedVia: string
{
    case Webhook = 'WEBHOOK';
    case ServerVerify = 'SERVER_VERIFY';
    case Reconciliation = 'RECONCILIATION';
}
