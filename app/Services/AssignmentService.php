<?php

namespace App\Services;

use App\Exceptions\InvalidAssignment;
use App\Models\Assignment;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * アサイン (常駐先) の登録・変更 (F-11)。契約情報のため変更は監査ログに残す
 * (ADR-0009: assignment.created / assignment.updated)。
 */
class AssignmentService
{
    /**
     * @param  array{user_id: int, client_name: string, starts_on: string, ends_on: string|null, settlement_min_hours: int|null, settlement_max_hours: int|null}  $attributes
     */
    public function create(User $admin, array $attributes): Assignment
    {
        $this->ensureSettlementRange($attributes);

        return DB::transaction(function () use ($admin, $attributes): Assignment {
            $assignment = $this->guardDomainRules(
                fn () => Assignment::query()->create($attributes),
            );

            $this->audit($admin, $assignment, 'assignment.created', null);

            return $assignment;
        });
    }

    /**
     * @param  array{client_name: string, ends_on: string|null, settlement_min_hours: int|null, settlement_max_hours: int|null}  $attributes
     */
    public function update(User $admin, Assignment $assignment, array $attributes): Assignment
    {
        $this->ensureSettlementRange($attributes);

        return DB::transaction(function () use ($admin, $assignment, $attributes): Assignment {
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
            throw str_contains($exception->getMessage(), 'overlaps')
                ? InvalidAssignment::overlap()
                : InvalidAssignment::periodInverted();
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
            'before' => $before,
            'after' => $assignment->only([
                'user_id', 'client_name', 'starts_on', 'ends_on',
                'settlement_min_hours', 'settlement_max_hours',
            ]),
        ]);
    }
}
