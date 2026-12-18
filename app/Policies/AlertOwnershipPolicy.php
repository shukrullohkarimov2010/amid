<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\AlertEvent;
use App\Models\AlertRule;
use App\Models\ScheduledReport;
use App\Models\ScheduledReportRun;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Правила, события, отчёты и их запуски видит и меняет только владелец; чужое — 404.
 *
 * Правило проверяется и отчёт строится по правам владельца, поэтому чужому человеку (в том числе администратору)
 * они не открываются: через них можно было бы читать данные под чужой областью доступа.
 */
final class AlertOwnershipPolicy
{
    public function manage(User $user, AlertRule|AlertEvent|ScheduledReport|ScheduledReportRun $subject): Response
    {
        return $this->ownerId($subject) === (int) $user->getKey() ? Response::allow() : Response::denyAsNotFound();
    }

    private function ownerId(AlertRule|AlertEvent|ScheduledReport|ScheduledReportRun $subject): int
    {
        return match (true) {
            $subject instanceof AlertRule, $subject instanceof ScheduledReport => (int) $subject->user_id,
            $subject instanceof AlertEvent => (int) ($subject->rule?->user_id ?? 0),
            default => (int) ($subject->report?->user_id ?? 0),
        };
    }
}
