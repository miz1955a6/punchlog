<?php

namespace App\Models;

use App\Enums\CorrectionRequestStatus;
use Database\Factories\CorrectionRequestFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * 打刻の修正申請。承認時の反映は「全置換+楽観ロック」(state-machines.md)。
 *
 * @property int $id
 * @property int $user_id
 * @property Carbon $work_date
 * @property array<int, array{type: string, punched_at: string, work_location: string}> $before_punches
 * @property array<int, array{type: string, punched_at: string, work_location: string}> $after_punches
 * @property string $reason
 * @property CorrectionRequestStatus $status
 * @property int|null $reviewed_by
 * @property Carbon|null $reviewed_at
 * @property string|null $review_comment
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['user_id', 'work_date', 'before_punches', 'after_punches', 'reason', 'status', 'reviewed_by', 'reviewed_at', 'review_comment'])]
class CorrectionRequest extends Model
{
    /** @use HasFactory<CorrectionRequestFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'work_date' => 'date',
            'before_punches' => 'array',
            'after_punches' => 'array',
            'status' => CorrectionRequestStatus::class,
            'reviewed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * 申請者。FK (RESTRICT) により必ず存在するため非 null で返す。
     */
    public function requester(): User
    {
        return $this->user ?? throw (new ModelNotFoundException)->setModel(User::class, [$this->user_id]);
    }

    /** @return BelongsTo<User, $this> */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /** @return HasMany<Punch, $this> */
    public function punches(): HasMany
    {
        return $this->hasMany(Punch::class);
    }
}
