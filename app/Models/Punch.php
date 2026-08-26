<?php

namespace App\Models;

use App\Enums\PunchSource;
use App\Enums\PunchType;
use App\Enums\WorkLocation;
use Database\Factories\PunchFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * 打刻イベント。唯一の事実であり、勤怠はここからの導出値 (ADR-0003)。
 * punched_at は UTC 保存、work_date は JST 基準の勤務日 (ADR-0005)。
 *
 * @property int $id
 * @property int $user_id
 * @property PunchType $type
 * @property Carbon $punched_at
 * @property Carbon $work_date
 * @property PunchSource $source
 * @property WorkLocation $work_location
 * @property int|null $correction_request_id
 * @property Carbon|null $deleted_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['user_id', 'type', 'punched_at', 'work_date', 'source', 'work_location', 'correction_request_id'])]
class Punch extends Model
{
    /** @use HasFactory<PunchFactory> */
    use HasFactory, SoftDeletes;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => PunchType::class,
            'punched_at' => 'datetime',
            'work_date' => 'date',
            'source' => PunchSource::class,
            'work_location' => WorkLocation::class,
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<CorrectionRequest, $this> */
    public function correctionRequest(): BelongsTo
    {
        return $this->belongsTo(CorrectionRequest::class);
    }
}
