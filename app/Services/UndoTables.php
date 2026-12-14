<?php

namespace App\Services;

class UndoTables
{
    public const EDITABLE = [
        'announcements', 'assignments', 'attendance_score_rules', 'attendance_scores',
        'attendance_session_settings', 'attendances', 'buildings', 'class_attendances',
        'class_groups', 'class_sessions', 'classroom_bookings', 'classrooms',
        'curriculum_profiles', 'curriculum_requirements', 'english_activity_scores',
        'evening_study_periods', 'examinations', 'grades', 'homeroom_assignment_history',
        'lesson_room_corrections', 'programs', 'schedule_catalog_subjects',
        'schedule_follow_changes', 'schedules', 'school_classes', 'school_days_off',
        'school_holiday_settings', 'school_locations', 'student_class_enrollments',
        'student_excuses', 'student_promotions', 'students', 'subjects', 'tbl_customer',
        'teacher_attendances', 'teacher_availability', 'teacher_break_plans', 'teacher_breaks',
        'teacher_excuses', 'teacher_management_settings', 'teacher_profiles',
        'teacher_qualifications', 'teacher_session_attendances', 'teacher_staffing_settings',
        'teacher_subjects', 'teacher_working_periods', 'temporary_class_studies',
        'timetable_class_resets', 'timetable_reset_settings', 'users',
    ];

    // Mixed operations involving payments, credentials or external effects cannot be partially restored.
    public const BLOCKED = [
        'bulk_payment_allocations', 'bulk_payment_runs', 'employee_salary_attendances',
        'employee_salary_payments', 'employee_salary_profiles', 'fee_payments', 'fee_structures',
        'fees', 'finance_audits', 'finance_locks', 'financial_adjustments', 'invoice_items',
        'invoice_periods', 'parent_payment_reminders', 'school_expenses', 'school_location_check_ins',
        'teacher_advance_requests', 'teacher_session_stops', 'teacher_weekday_salary_settings',
        'teacher_weekend_salary_settings', 'jobs', 'password_reset_tokens', 'announcement_reads',
    ];
}
