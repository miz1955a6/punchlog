<?php

namespace App\Policies;

use App\Models\User;

class UserPolicy
{
    /**
     * 他人の勤怠を閲覧できるか (F-02 の閲覧境界)。
     *
     * 「部下」は manager_id が直接自分を指すユーザーのみで、部下の部下は含まない。
     * 判定は「現在の manager_id」で全期間に対して行う (ADR-0009)。
     * 一覧側の同じ規則は User::scopeVisibleTo が持つ。
     */
    public function viewAttendance(User $viewer, User $target): bool
    {
        return $viewer->id === $target->id
            || $viewer->isAdmin()
            || $viewer->isManagerOf($target);
    }
}
