<?php

use App\Services\PunchService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

function jst(string $datetime): Carbon
{
    return Carbon::parse($datetime, 'Asia/Tokyo');
}

function punchService(): PunchService
{
    return app(PunchService::class);
}
