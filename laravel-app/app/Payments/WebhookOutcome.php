<?php

namespace App\Payments;

enum WebhookOutcome
{
    case Succeeded;
    case Failed;
    case Expired;
    case Refunded;
}
