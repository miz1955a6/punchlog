<?php

namespace App\Services;

use App\Exceptions\InvalidAssignment;
use App\Models\Assignment;
use App\Models\AuditLog;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * アサイン (常駐先) の登録・変更 (F-11)。契約情報のため変更は監査ログに残す
 * (ADR-0009: assignment.created / assignment.updated)。
 */
class AssignmentService
{
    /**
     * 任意項目は FormRequest の validated() から欠落しうるため optional キーで受ける。
     *
     * @param  array{user_id: int, client_name: string, starts_on: string, ends_on?: string|null, settlement_min_hours?: int|null, settlement_max_hours?: int|null}  $attributes
     */
    public function create(User $admin, array $attributes): Assignment
    {
        $this->ensureSettlementRange($attributes);

        return DB::transaction(function () use ($admin, $attributes): Assignment {
            $this->lockAssignmentsOf($attributes['user_id']);

            $assignment = $this->guardDomainRules(
                fn () => Assignment::query()->create($attributes),
            );

            $this->audit($admin, $assignment, 'assignment.created', null);

            return $assignment;
        });
    }

    /**
     * @param  array{client_name: string, ends_on?: string|null, settlement_min_hours?: int|null, settlement_max_hours?: int|null}  $attributes
     */
    public function update(User $admin, Assignment $assignment, array $attributes): Assignment
    {
        // 部分更新では送られてこなかった側に既存値が残る。マージ後の値で検証しないと
        // 「下限だけ引き上げて上限を超える」変更が素通りする。
        $this->ensureSettlementRange([
            'settlement_min_hours' => array_key_exists('settlement_min_hours', $attributes)
                ? $attributes['settlement_min_hours']
                : $assignment->settlement_min_hours,
            'settlement_max_hours' => array_key_exists('settlement_max_hours', $attributes)
                ? $attributes['settlement_max_hours']
                : $assignment->settlement_max_hours,
        ]);

        return DB::transaction(function () use ($admin, $assignment, $attributes): Assignment {
            $this->lockAssignmentsOf($assignment->user_id);

            $before = $assignment->only(array_keys($attributes));

            $this->guardDomainRules(function () use ($assignment, $attributes): Assignment {
                $assignment->update($attributes);

                return $assignment;
            });

            $this->audit($admin, $assignment, 'assignment.updated', $before);

            return $assignment;
        });
    }

    /**
     * 勤務表エクスポートの記録 (F-08 / ADR-0009: work_report.exported)。
     */
    public function auditWorkReportExport(User $admin, Assignment $assignment, string $yearMonth, int $rowCount): void
    {
        AuditLog::query()->create([
            'actor_id' => $admin->id,
            'action' => 'work_report.exported',
            'auditable_type' => 'assignment',
            'auditable_id' => $assignment->id,
            'after' => ['year_month' => $yearMonth, 'rows' => $rowCount],
        ]);
    }

    /**
     * 期間重複の検証は SELECT → 判定 → INSERT で、DB の EXCLUDE 制約は
     * PostgreSQL にしかない。同じ社員へのアサインを同時に登録すると両方通るため、
     * 社員行をロックして 1 社員あたりの書き込みを直列化する。
     */
    private function lockAssignmentsOf(int $userId): void
    {
        User::query()->whereKey($userId)->lockForUpdate()->first();
    }

    /**
     * モデル層の期間検証 (Assignment::booted) を reason 付き例外に変換する。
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
            // Assignment::booted が投げる 2 種だけを画面向けに変換する。
            // 無関係な InvalidArgumentException まで期間逆転として握り潰さない。
            if (str_contains($exception->getMessage(), 'overlaps')) {
                throw InvalidAssignment::overlap();
            }

            if (str_contains($exception->getMessage(), 'inverted')) {
                throw InvalidAssignment::periodInverted();
            }

            throw $exception;
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function ensureSettlementRange(array $attributes): void
    {
        $min = $attributes['settlement_min_hours'] ?? null;
        $max = $attributes['settlement_max_hours'] ?? null;

        if ($min !== null && $max !== null && $min > $max) {
            throw InvalidAssignment::settlementRangeInverted();
        }
    }

    /**
     * @param  array<string, mixed>|null  $before
     */
    private function audit(User $admin, Assignment $assignment, string $action, ?array $before): void
    {
        AuditLog::query()->create([
            'actor_id' => $admin->id,
            'action' => $action,
            'auditable_type' => 'assignment',
            'auditable_id' => $assignment->id,
            'before' => $before === null ? null : $this->normalizeDates($before),
            'after' => $this->normalizeDates($assignment->only([
                'user_id', 'client_name', 'starts_on', 'ends_on',
                'settlement_min_hours', 'settlement_max_hours',
            ])),
        ]);
    }

    /**
     * 日付カラムを Y-m-d に正規化する。Carbon のまま JSON 化すると
     * 時刻とタイムゾーン付きになり、before/after の差分比較がぶれる。
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function normalizeDates(array $values): array
    {
        return array_map(
            fn (mixed $value) => $value instanceof CarbonInterface ? $value->toDateString() : $value,
            $values,
        );
    }
}
