<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class StudentWorkspace
{
    public function handle(Request $request, Closure $next)
    {
        if ($request->user()->role !== 'student') {
            return $next($request);
        }

        $route = $request->route()->getName();
        if ($route === 'modules.index' && $request->route('module') === 'assignments') {
            return redirect()->route('assignments.inbox');
        }
        $section = match ($route) {
            'students.index', 'students.show' => 'record',
            'finance.index' => 'fees',
            'class-groups.index' => 'classes',
            'modules.index' => match ($request->route('module')) {
                'classes', 'subjects' => 'classes',
                'schedules' => 'timetable',
                'attendance' => 'attendance',
                'examinations', 'grades' => 'coursework',
                'announcements' => 'announcements',
                'fees' => 'fees',
                default => null,
            },
            default => null,
        };

        if ($section !== null) {
            if ($route === 'students.show') {
                Gate::authorize('view', $request->route('student'));
            }

            return redirect()->route('dashboard', ['section' => $section]);
        }

        abort_unless(in_array($route, [
            'assignments.submit', 'assignments.download', 'assignments.unsubmit',
            'assignments.inbox', 'assignments.status', 'assignments.read', 'assignments.join', 'assignments.leave',
            'online-exams.take', 'online-exams.submit', 'online-exams.source',
            'undo.latest', 'undo.restore',
            'dashboard', 'dashboard.data', 'profile.edit', 'profile.update', 'profile.photo', 'profile.photo.destroy', 'logout',
            'students.photo', 'users.photo', 'classmates.photo', 'students.study-sessions.store',
            'timetables.index', 'timetables.data', 'classes.timetable',
            'school-profile.logo',
            'fees.qr', 'fees.pay', 'fees.checkout', 'fees.status',
            'finance.invoice', 'finance.receipt',
            'school.days-off.announcements', 'school.tuition.announcements',
        ], true), 403);

        return $next($request);
    }
}
