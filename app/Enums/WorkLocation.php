<?php

namespace App\Enums;

enum WorkLocation: string
{
    case Office = 'office';
    case Client = 'client';
    case Remote = 'remote';
}
