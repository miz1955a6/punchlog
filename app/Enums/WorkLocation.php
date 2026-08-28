<?php

namespace App\Enums;

enum WorkLocation: string
{
    case Office = 'office';
    case Client = 'client';
    case Remote = 'remote';

    /** 客先提出物・CSV 用の日本語表記 (画面側は workLocationLabels と対応) */
    public function label(): string
    {
        return match ($this) {
            self::Office => '社内',
            self::Client => '客先',
            self::Remote => '在宅',
        };
    }
}
