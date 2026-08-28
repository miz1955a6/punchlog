<?php

namespace App\Services;

use App\Enums\Role;
use App\Exceptions\InvalidUser;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * 社員アカウントの登録・変更・無効化 (F-09)。
 *
 * 権限構造の変更は監査ログに残す (ADR-0009)。「その承認はその時点で正当だったか」を
 * 事後検証できるようにするため、ロール変更と上長変更は別のアクションで記録する。
 */
class UserService
{
    /**
     * 初期パスワード。管理者に一度だけ提示し、保存も記録もしない。
     */
    public static function generatePassword(): string
    {
        return Str::password(16);
    }

    /**
     * @param  array{name: string, email: string, role: string, manager_id?: int|null, password: string}  $attributes
     */
    public function create(User $admin, array $attributes): User
    {
        return DB::transaction(function () use ($admin, $attributes): User {
            $user = $this->guardDomainRules(function () use ($attributes): User {
                $user = new User;
                $user->name = $attributes['name'];
                $user->email = $attributes['email'];
                $user->password = $attributes['password'];
                $user->role = Role::from($attributes['role']);
                $user->manager_id = $attributes['manager_id'] ?? null;
                // 管理者が発行したアカウントなので確認済みとして扱う
                $user->email_verified_at = now();
                $user->save();

                return $user;
            });

            $this->audit($admin, $user, 'user.created', null);

            return $user;
        });
    }

    /**
     * @param  array{name?: string, email?: string, role?: string, manager_id?: int|null}  $attributes
     */
    public function update(User $admin, User $user, array $attributes): User
    {
        return DB::transaction(function () use ($admin, $user, $attributes): User {
            $before = $this->snapshot($user);

            if (array_key_exists('role', $attributes)) {
                $this->ensureRoleChangeIsSafe($user, Role::from($attributes['role']));
            }

            $this->guardDomainRules(function () use ($user, $attributes): void {
                $user->name = $attributes['name'] ?? $user->name;
                $user->email = $attributes['email'] ?? $user->email;

                if (array_key_exists('role', $attributes)) {
                    $user->role = Role::from($attributes['role']);
                }

                if (array_key_exists('manager_id', $attributes)) {
                    $user->manager_id = $attributes['manager_id'];
                }

                $user->save();
            });

            $after = $this->snapshot($user);

            // ADR-0009: ロール変更と上長変更は独立したアクションとして記録する
            if ($before['role'] !== $after['role']) {
                $this->audit($admin, $user, 'user.role_changed', $before);
            }

            if ($before['manager_id'] !== $after['manager_id']) {
                $this->audit($admin, $user, 'user.manager_changed', $before);
            }

            if ($before['name'] !== $after['name'] || $before['email'] !== $after['email']) {
                $this->audit($admin, $user, 'user.updated', $before);
            }

            return $user;
        });
    }

    /**
     * 無効化 (ADR-0009)。ログイン手段を即時に失効させる。
     * 勤怠データは労基法109条の保存義務があるため残す。
     */
    public function deactivate(User $admin, User $user): void
    {
        if ($admin->id === $user->id) {
            throw InvalidUser::selfDeactivation();
        }

        // 「最後の管理者が消える」経路はロール変更だけ。無効化の実行者は必ず
        // 有効な管理者なので、自分自身を止めれば管理者は必ず1人以上残る
        DB::transaction(function () use ($admin, $user): void {
            $before = $this->snapshot($user);

            $user->deactivated_at = now();
            $user->remember_token = null;
            $user->save();

            // セッション・パスキーを消して、発行済みの認証手段を無効にする
            DB::table('sessions')->where('user_id', $user->id)->delete();
            DB::table('passkeys')->where('user_id', $user->id)->delete();

            $this->audit($admin, $user, 'user.deactivated', $before);
        });
    }

    public function reactivate(User $admin, User $user): void
    {
        DB::transaction(function () use ($admin, $user): void {
            $before = $this->snapshot($user);

            $user->deactivated_at = null;
            $user->save();

            $this->audit($admin, $user, 'user.reactivated', $before);
        });
    }

    /**
     * 無効化の前に管理者へ提示する注意点 (ADR-0009)。強行は妨げない。
     *
     * @return array{pendingCorrections: int, incompleteSessions: int, subordinates: int}
     */
    public function deactivationBlockers(User $user): array
    {
        return [
            'pendingCorrections' => $user->correctionRequests()->where('status', 'pending')->count(),
            'incompleteSessions' => $this->incompleteSessionCount($user),
            'subordinates' => $user->subordinates()->count(),
        ];
    }

    private function incompleteSessionCount(User $user): int
    {
        $days = $user->punches()
            ->select('work_date')
            ->groupBy('work_date')
            ->havingRaw(
                'SUM(CASE WHEN type = ? THEN 1 ELSE 0 END) > 0 AND SUM(CASE WHEN type = ? THEN 1 ELSE 0 END) = 0',
                ['clock_in', 'clock_out'],
            );

        // groupBy 付きクエリの count() は最初のグループの件数を返すため包む
        return DB::query()->fromSub($days->toBase(), 'incomplete_days')->count();
    }

    /**
     * 管理者を失う変更と、部下を持ったまま上長でなくなる変更を止める。
     */
    private function ensureRoleChangeIsSafe(User $user, Role $role): void
    {
        if ($user->role === $role) {
            return;
        }

        if ($user->isAdmin() && $role !== Role::Admin) {
            $this->ensureAnotherActiveAdminRemains($user);
        }

        // 上長でなくなると、部下の manager_id が「上長か管理者を指す」制約を破る
        if (! in_array($role, Role::managerCapable(), true) && $user->subordinates()->exists()) {
            throw InvalidUser::hasSubordinates();
        }
    }

    private function ensureAnotherActiveAdminRemains(User $user): void
    {
        $remaining = User::query()
            ->active()
            ->where('role', Role::Admin)
            ->whereKeyNot($user->id)
            ->exists();

        if (! $remaining) {
            throw InvalidUser::lastAdmin();
        }
    }

    /**
     * モデル層の整合検証 (User::booted) を reason 付き例外に変換する。
     *
     * @template T
     *
     * @param  callable(): T  $operation
     * @return T
     */
    private function guardDomainRules(callable $operation): mixed
    {
        try {
            return $operation();
        } catch (InvalidArgumentException $exception) {
            $message = $exception->getMessage();

            if (str_contains($message, 'own manager')) {
                throw InvalidUser::selfManager();
            }

            if (str_contains($message, 'manager or admin role')) {
                throw InvalidUser::managerRole();
            }

            if (str_contains($message, 'cycle')) {
                throw InvalidUser::managerCycle();
            }

            // 想定外の例外は握り潰さない
            throw $exception;
        }
    }

    /**
     * @return array{name: string, email: string, role: string, manager_id: int|null, deactivated_at: string|null}
     */
    private function snapshot(User $user): array
    {
        return [
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role->value,
            'manager_id' => $user->manager_id,
            'deactivated_at' => $user->deactivated_at?->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $before
     */
    private function audit(User $admin, User $user, string $action, ?array $before): void
    {
        AuditLog::query()->create([
            'actor_id' => $admin->id,
            'action' => $action,
            'auditable_type' => 'user',
            'auditable_id' => $user->id,
            'before' => $before,
            'after' => $this->snapshot($user),
        ]);
    }
}
