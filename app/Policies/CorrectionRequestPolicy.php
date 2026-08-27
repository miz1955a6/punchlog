<?php

namespace App\Policies;

use App\Models\CorrectionRequest;
use App\Models\User;

class CorrectionRequestPolicy
{
    public function view(User $user, CorrectionRequest $request): bool
    {
        return $user->id === $request->user_id || $this->review($user, $request);
    }

    /**
     * 承認・差戻し。承認者は申請者の直属上長または管理者 (ADR-0009)。
     * 自分自身の申請は管理者でも承認できない (自己承認の禁止)。
     */
    public function review(User $user, CorrectionRequest $request): bool
    {
        if ($user->id === $request->user_id) {
            return false;
        }

        return $user->isAdmin()
            || ($user->isManager() && $request->requester()->manager_id === $user->id);
    }
}
