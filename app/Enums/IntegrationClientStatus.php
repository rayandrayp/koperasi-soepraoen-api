<?php

namespace App\Enums;

/**
 * Status klien integrasi (PUSKOPAD). `revoked` menolak semua akses; tokennya dihapus saat dicabut.
 */
enum IntegrationClientStatus: string
{
    case Active = 'active';
    case Revoked = 'revoked';
}
