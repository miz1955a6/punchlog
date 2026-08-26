<?php

namespace App\Models;

use Database\Factories\AssignmentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * 常駐先へのアサイン。punches からの FK は張らず、勤務日と期間の突合で
 * 導出する (ADR-0007)。期間の重複は禁止。
 *
 * @property int $id
 * @property int $user_id
 * @property string $client_name
 * @property Carbon $starts_on
 * @property Carbon|null $ends_on
 * @property int|null $settlement_min_hours
 * @property int|null $settlement_max_hours
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['user_id', 'client_name', 'starts_on', 'ends_on', 'settlement_min_hours', 'settlement_max_hours'])]
class Assignment extends Model
{
    /** @use HasFactory<AssignmentFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'starts_on' => 'date',
            'ends_on' => 'date',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function coversDate(Carbon $date): bool
    {
        return $date->gte($this->starts_on)
            && ($this->ends_on === null || $date->lte($this->ends_on));
    }
}
