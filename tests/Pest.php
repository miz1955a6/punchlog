<?php

use App\Enums\PunchType;
use App\Models\Punch;
use App\Models\User;
use App\Services\PunchService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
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

/**
 * 1勤務日分の打刻を作成する。時刻が直前の時刻より前なら翌日として扱う(日跨ぎ)。
 *
 * @param  array<int, array{0: string, 1: string}>  $breaks
 */
function punchDay(User $user, string $date, string $in, ?string $out, array $breaks = [], string $location = 'office'): void
{
    $cursor = jst("{$date} {$in}");
    $make = function (PunchType $type, string $time) use ($user, $date, $location, &$cursor): void {
        $at = jst("{$date} {$time}");
        while ($at->lt($cursor)) {
            $at = $at->addDay();
        }
        $cursor = $at->copy();
        Punch::factory()->for($user)->type($type)->at($at->utc())
            ->create(['work_date' => $date, 'work_location' => $location]);
    };

    $make(PunchType::ClockIn, $in);
    foreach ($breaks as [$start, $end]) {
        $make(PunchType::BreakStart, $start);
        $make(PunchType::BreakEnd, $end);
    }
    if ($out !== null) {
        $make(PunchType::ClockOut, $out);
    }
}

/**
 * クエリ本数を数える。例外時もログを必ず止める (止めないと後続のテストに漏れる)。
 */
function countQueries(callable $operation): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        $operation();

        return count(DB::getQueryLog());
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }
}
