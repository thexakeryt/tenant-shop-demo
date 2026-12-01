<?php

declare(strict_types=1);

namespace App\Domain;

enum ShopStatus: string
{
    case Pending = 'pending';
    case Provisioning = 'provisioning';
    case Ready = 'ready';
    case Failed = 'failed';
}
