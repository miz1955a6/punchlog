<?php

namespace App\Models;

use App\Enums\Role;
use Carbon\CarbonInterface;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use InvalidArgumentException;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property CarbonInterface|null $email_verified_at
 * @property string $password
 * @property Role $role
 * @property int|null $manager_id
 * @property CarbonInterface|null $deactivated_at
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property CarbonInterface|null $two_factor_confirmed_at
 * @property string|null $remember_token
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 */
#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token', 'manager_id', 'deactivated_at'])]
class User extends Authenticatable implements PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable;

    protected static function booted(): void
    {
        // 上長設定の整合 (ADR-0009)。SQLite では DB CHECK を張れないため
        // アプリ層を正とする: 自己参照禁止・循環禁止・指定先ロール制約。
        static::saving(function (self $user): void {
            if ($user->manager_id === null || ! $user->isDirty('manager_id')) {
                return;
            }

            if ($user->manager_id === $user->id) {
                throw new InvalidArgumentException('A user cannot be their own manager.');
            }

            $manager = self::query()->findOrFail($user->manager_id);

            if (! in_array($manager->role, Role::managerCapable(), true)) {
                throw new InvalidArgumentException('A manager must have the manager or admin role.');
            }

            // 訪問済みを持たないと、自分を含まない循環が既にある場合に
            // 無限ループしてクエリを撃ち続ける
            $visited = [$user->id => true, $manager->id => true];
            $current = $manager;

            while ($current->manager_id !== null) {
                if ($current->manager_id === $user->id) {
                    throw new InvalidArgumentException('Manager assignment would create a cycle.');
                }

                if (isset($visited[$current->manager_id])) {
                    throw new InvalidArgumentException('Manager assignment would create a cycle.');
                }

                $visited[$current->manager_id] = true;
                $current = self::query()->findOrFail($current->manager_id);
            }
        });
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => Role::class,
            'deactivated_at' => 'datetime',
            'two_factor_confirmed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function manager(): BelongsTo
    {
        return $this->belongsTo(self::class, 'manager_id');
    }

    /** @return HasMany<User, $this> */
    public function subordinates(): HasMany
    {
        return $this->hasMany(self::class, 'manager_id');
    }

    /** @return HasMany<Punch, $this> */
    public function punches(): HasMany
    {
        return $this->hasMany(Punch::class);
    }

    /** @return HasMany<CorrectionRequest, $this> */
    public function correctionRequests(): HasMany
    {
        return $this->hasMany(CorrectionRequest::class);
    }

    /** @return HasMany<Assignment, $this> */
    public function assignments(): HasMany
    {
        return $this->hasMany(Assignment::class);
    }

    /** @param Builder<User> $query */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('deactivated_at');
    }

    /**
     * F-02 の閲覧境界で絞る。本人 + 直属の部下、管理者は全員 (ADR-0009)。
     * 1件ごとの判定は UserPolicy::viewAttendance が持ち、両者は同じ集合を表す。
     *
     * 本人を含めるのは、アラート (F-10) が「本人と上長に一覧表示する」ため。
     * 除くと上長は自分の打刻漏れだけ見えない。
     *
     * @param  Builder<User>  $query
     */
    public function scopeVisibleTo(Builder $query, User $viewer): void
    {
        $query->when(
            ! $viewer->isAdmin(),
            fn (Builder $visible) => $visible->where(
                fn (Builder $scope) => $scope
                    ->where('manager_id', $viewer->id)
                    ->orWhereKey($viewer->id),
            ),
        );
    }

    public function isAdmin(): bool
    {
        return $this->role === Role::Admin;
    }

    public function isManager(): bool
    {
        return $this->role === Role::Manager;
    }

    public function isActive(): bool
    {
        return $this->deactivated_at === null;
    }

    /**
     * 「部下」は manager_id が直接自分を指すユーザーのみ (ADR-0009)。
     */
    public function isManagerOf(User $user): bool
    {
        return $user->manager_id !== null && $user->manager_id === $this->id;
    }
}
