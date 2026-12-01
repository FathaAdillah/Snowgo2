<?php

namespace App\Modules\Administration;

enum PaymentMode: string
{
    case Manual = 'manual';
    case RajaOngkir = 'rajaongkir';
}
