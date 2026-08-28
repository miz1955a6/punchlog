<?php

namespace App\Services;

use App\Enums\CorrectionRequestStatus;
use App\Enums\PunchType;
use App\Enums\Role;
use App\Exceptions\InvalidUser;
use App\Models\AuditLog;
use App\Models\CorrectionRequest;
use App\Models\Punch;
use App\Models\User;
use Illuminate\Database\Query\Builder;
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

        DB::transaction(function () use ($admin, $user): void {
            // 対象行をロックしてから状態を読み直す。二重送信や、管理者2人が
            // 同時に互いを無効化する競合で管理者が0人になるのを防ぐ
            $user = User::query()->lockForUpdate()->findOrFail($user->id);

            // 無効化済みなら何もしない。上書きすると退職日にあたる
            // deactivated_at が失われ、監査ログにも重複した行が残る
            if (! $user->isActive()) {
                return;
            }

            if ($user->isAdmin()) {
                $this->ensureAnotherActiveAdminRemains($user);
            }

            $before = $this->snapshot($user);

            $user->deactivated_at = now();
            $user->save();

            $this->revokeCredentials($user);
            $this->audit($admin, $user, 'user.deactivated', $before);
        });
    }

    public function reactivate(User $admin, User $user): void
    {
        DB::transaction(function () use ($admin, $user): void {
            $user = User::query()->lockForUpdate()->findOrFail($user->id);

            if ($user->isActive()) {
                return;
            }

            $before = $this->snapshot($user);

            $user->deactivated_at = null;
            $user->save();

            $this->audit($admin, $user, 'user.reactivated', $before);
        });
    }

    /**
     * 初期パスワードの再発行。本人がログインできなくなったときの管理者操作。
     *
     * 発行したパスワードは監査ログに残さないが、操作自体は必ず残す。
     * 記録しないと「管理者がパスワードを付け替えて本人になりすまし、
     * 自分の申請を承認して元に戻す」経路が追跡不能になる (ADR-0009)。
     */
    public function resetPassword(User $admin, User $user, string $password): void
    {
        DB::transaction(function () use ($admin, $user, $password): void {
            $before = $this->snapshot($user);

            $user->password = $password;
            $user->save();

            // 旧パスワードの持ち主 (乗っ取り犯を含む) を締め出す。
            // 発行済みのセッション・パスキーが残っていると再発行の意味がない
            $this->revokeCredentials($user);
            $this->audit($admin, $user, 'user.password_reset', $before);
        });
    }

    /**
     * 発行済みの認証手段をすべて失効させる。
     */
    private function revokeCredentials(User $user): void
    {
        $user->remember_token = null;
        $user->save();

        DB::table('sessions')->where('user_id', $user->id)->delete();
        DB::table('passkeys')->where('user_id', $user->id)->delete();
    }

    /**
     * 無効化の前に管理者へ提示する注意点 (ADR-0009)。強行は妨げない。
     *
     * 一覧のためにユーザーごとへ問い合わせると 3×人数 のクエリになるので、
     * 集約クエリ3本で全員分をまとめて取る。
     *
     * @return array<int, array{pendingCorrections: int, incompleteSessions: int, subordinates: int}>
     */
    public function deactivationBlockers(): array
    {
        // count(*) は必ず別名を付ける。別名なしだと結果列の名前が方言で変わり
        // (SQLite は "count(*)"、PostgreSQL は "count")、pluck が値を拾えない
        $pending = $this->countByUser(
            CorrectionRequest::query()
                ->where('status', CorrectionRequestStatus::Pending)
                ->selectRaw('user_id, count(*) as aggregate')
                ->groupBy('user_id')
                ->toBase()
        );

        $subordinates = $this->countByUser(
            User::query()
                ->whereNotNull('manager_id')
                ->selectRaw('manager_id as user_id, count(*) as aggregate')
                ->groupBy('manager_id')
                ->toBase()
        );

        $incompleteDays = Punch::query()
            ->select('user_id', 'work_date')
            ->groupBy('user_id', 'work_date')
            ->havingRaw(
                'SUM(CASE WHEN type = ? THEN 1 ELSE 0 END) > 0 AND SUM(CASE WHEN type = ? THEN 1 ELSE 0 END) = 0',
                [PunchType::ClockIn->value, PunchType::ClockOut->value],
            );

        $incomplete = $this->countByUser(
            DB::query()
                ->fromSub($incompleteDays->toBase(), 'incomplete_days')
                ->selectRaw('user_id, count(*) as aggregate')
                ->groupBy('user_id')
        );

        $userIds = User::query()->pluck('id');

        return $userIds
            ->mapWithKeys(fn (int $id) => [$id => [
                'pendingCorrections' => $pending[$id] ?? 0,
                'incompleteSessions' => $incomplete[$id] ?? 0,
                'subordinates' => $subordinates[$id] ?? 0,
            ]])
            ->all();
    }

    /**
     * user_id => 件数 の配列にする。ドライバによって bigint が文字列で
     * 返るため、キーも値も明示的に int にする。
     *
     * @param  Builder  $query
     * @return array<int, int>
     */
    private function countByUser($query): array
    {
        $counts = [];

        foreach ($query->get() as $row) {
            $counts[(int) $row->user_id] = (int) $row->aggregate;
        }

        return $counts;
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
