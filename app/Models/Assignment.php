<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Database\Factories\AssignmentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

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

    protected static function booted(): void
    {
        // 期間の整合と重複禁止 (er-diagram.md)。DB の CHECK / EXCLUDE は
        // PostgreSQL のみのため、アプリ層の検証を正とする。
        static::saving(function (self $assignment): void {
            if ($assignment->ends_on !== null && $assignment->starts_on->gt($assignment->ends_on)) {
                throw new InvalidArgumentException('Assignment period is inverted (starts_on > ends_on).');
            }

            $overlaps = self::query()
                ->where('user_id', $assignment->user_id)
                ->when($assignment->exists, fn ($query) => $query->whereKeyNot($assignment->getKey()))
                ->where(function ($query) use ($assignment): void {
                    $query->whereNull('ends_on')->orWhere('ends_on', '>=', $assignment->starts_on);
                })
                ->when($assignment->ends_on !== null, function ($query) use ($assignment): void {
                    $query->where('starts_on', '<=', $assignment->ends_on);
                })
                ->exists();

            if ($overlaps) {
                throw new InvalidArgumentException('Assignment period overlaps an existing assignment.');
            }
        });
    }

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

    public function coversDate(CarbonInterface $date): bool
    {
        return $this->coversDay($date->toDateString());
    }

    /**
     * 期間の内外は Y-m-d の文字列で比較する。Carbon 同士の比較はタイムゾーン差で
     * 開始日当日が期間外になる (JST 0:00 < UTC 0:00) ため使わない。
     */
    public function coversDay(string $day): bool
    {
        return $day >= $this->starts_on->toDateString()
            && ($this->ends_on === null || $day <= $this->ends_on->toDateString());
    }

    /**
     * 対象月 (Y-m) と期間が 1 日でも重なるか。
     */
    public function overlapsMonth(string $yearMonth): bool
    {
        $monthStart = "{$yearMonth}-01";
        $monthEnd = CarbonImmutable::parse($monthStart)->endOfMonth()->toDateString();

        return $this->starts_on->toDateString() <= $monthEnd
            && ($this->ends_on === null || $this->ends_on->toDateString() >= $monthStart);
    }
}
