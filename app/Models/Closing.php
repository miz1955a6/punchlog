<?php

namespace App\Models;

use Database\Factories\ClosingFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * 月次締め。1行/月で最新状態のみ保持し、履歴は監査ログが持つ (er-diagram.md)。
 * 「締め済み」= レコードが存在し reopened_at が closed_at より新しくないこと。
 *
 * @property int $id
 * @property string $year_month
 * @property Carbon $closed_at
 * @property int $closed_by
 * @property Carbon|null $reopened_at
 * @property int|null $reopened_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['year_month', 'closed_at', 'closed_by', 'reopened_at', 'reopened_by'])]
class Closing extends Model
{
    /** @use HasFactory<ClosingFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'closed_at' => 'datetime',
            'reopened_at' => 'datetime',
        ];
    }

    public static function isMonthClosed(string $yearMonth): bool
    {
        $closing = self::query()->where('year_month', $yearMonth)->first();

        return $closing !== null && $closing->isClosed();
    }

    public function isClosed(): bool
    {
        // 同一秒での「解除→再締め」は後勝ち(締め済み)として扱う。
        return $this->reopened_at === null || $this->reopened_at->lte($this->closed_at);
    }

    /** @return BelongsTo<User, $this> */
    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    /** @return BelongsTo<User, $this> */
    public function reopenedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reopened_by');
    }
}
