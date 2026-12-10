<?php

namespace App\Enums;

enum Role: string
{
    case Admin = 'admin';
    case Kasir = 'kasir';
    case Anggota = 'anggota';
}
