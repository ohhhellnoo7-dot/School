<?php

namespace App\Services;

use App\Models\FeePayment;
use App\Models\User;
use Illuminate\Support\Collection;

class TuitionPaymentNotices
{
    public function __construct(private TuitionPaymentCoverage $coverage) {}

    public function forUser(User $user, bool $includeRecentPayments = true): Collection
    {
        $students = match ($user->role) {
            'student' => $user->student(),
            'parent' => $user->children(),
            default => null,
        };
        if ($students === null) {
            return collect();
        }

        $now = now()->toImmutable();
        $today = $now->startOfDay();
        $children = $students->where('status', 'active')
            ->where(fn ($query) => $query->whereNull('enrollment_date')->orWhereDate('enrollment_date', '<=', $today))
            ->with('studyClasses')->get();
        if ($children->isEmpty()) {
            return collect();
        }

        $current = $this->coverage->forChildren($children, $today);
        $recentPayments = $includeRecentPayments ? FeePayment::whereHas('fee', fn ($query) => $query->whereIn('student_id', $children->modelKeys()))
            ->where('created_at', '>', $now->subHours(24))->where('created_at', '<=', $now)
            ->latest('created_at')->latest('id')->get()->unique('fee_id')->keyBy('fee_id') : collect();
        $recentFeeIds = $current->flatMap(fn ($programs) => $programs->filter()->flatMap(fn ($window) => $window['feeIds']))
            ->unique()->intersect($recentPayments->keys())->all();

        // Recover the due window that a recently completed renewal replaced.
        $previous = $recentFeeIds
            ? $this->coverage->forChildren($children, $today, $recentFeeIds)
            : collect();

        return $children->toBase()->flatMap(function ($child) use ($current, $previous, $recentPayments, $today) {
            return $child->studyClasses->pluck('program')->filter()->unique()->flatMap(function ($program) use ($child, $current, $previous, $recentPayments, $today) {
                $window = $current[$child->id]->get($program);
                if (! $window) {
                    return [];
                }

                $notices = [];
                $prior = $previous->get($child->id)?->get($program);
                $payment = $recentPayments->first(fn (FeePayment $payment) => in_array($payment->fee_id, $window['feeIds'])
                    && $prior && $prior['end']->lte($payment->created_at->copy()->startOfDay())
                    && $window['end']->gt($prior['end']));
                if ($payment) {
                    $notices[] = ['child' => $child, 'program' => $program, 'due' => $window['end'], 'payment' => $payment];
                }
                if ($window['end']->lte($today)) {
                    $notices[] = ['child' => $child, 'program' => $program, 'due' => $window['end'], 'payment' => null];
                }

                return $notices;
            });
        });
    }
}
