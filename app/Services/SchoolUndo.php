<?php

namespace App\Services;

use App\Http\Controllers\TeacherScoresController;
use App\Models\ClassGroup;
use App\Models\SchoolClass;
use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SchoolUndo
{
    private const KEYS = [
        'attendance_score_rules' => ['effective_month'], 'attendance_session_settings' => ['session'],
        'buildings' => ['code'], 'homeroom_assignment_history' => ['class_group_id', 'effective_month'],
        'teacher_profiles' => ['teacher_id'], 'timetable_class_resets' => ['batch'], 'tbl_customer' => ['cid'],
    ];

    public static function history(User $user)
    {
        return DB::table('school_undo_steps')->where('user_id', $user->id)->where('role', $user->role)->orderByDesc('id');
    }

    private function capture(int $id): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::selectOne("select set_config('school.undo_batch', ?, true)", [(string) $id]);
        } else {
            DB::table('school_undo_context')->insert(['batch' => $id]);
        }
    }

    private function finish(int $id): array
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::selectOne("select set_config('school.undo_batch', '', true)");
        } else {
            DB::table('school_undo_context')->delete();
        }
        $buffer = DB::table('school_undo_buffer')->where('batch', $id);
        $events = $buffer->orderBy('id')->get();
        $buffer->delete();
        $result = [];
        foreach ($events as $event) {
            $table = $event->entity;
            if (! in_array($table, UndoTables::EDITABLE, true)) {
                return [];
            }
            $before = json_decode($event->prior ?? 'null', true, 512, JSON_THROW_ON_ERROR);
            $after = json_decode($event->saved ?? 'null', true, 512, JSON_THROW_ON_ERROR);
            if ($before === $after) {
                continue;
            }
            if ($before && $after && array_diff_key($before, ['updated_at' => 1]) === array_diff_key($after, ['updated_at' => 1])) {
                continue;
            }
            if ($table === 'users') {
                if (! $before || ! $after) {
                    return [];
                }
                $keys = array_flip(['id', 'name', 'phone', 'gender', 'address', 'qualification', 'program', 'teacher_session_programs', 'teacher_planned_grades', 'secondary_teacher_qualifications', 'updated_at']);
                if (array_diff_key($before, $keys) !== array_diff_key($after, $keys)) {
                    return [];
                }
                $before = array_intersect_key($before, $keys);
                $after = array_intersect_key($after, $keys);
            }
            $result[] = [$table, $before, $after];
        }

        return $result;
    }

    public function record(User $user, string $label, callable $save)
    {
        return DB::transaction(function () use ($user, $label, $save) {
            $id = DB::table('school_undo_steps')->insertGetId([
                'user_id' => $user->id, 'role' => $user->role, 'label' => $label,
                'payload' => '', 'created_at' => now(),
            ]);
            $this->capture($id);
            $response = $save();
            $events = $this->finish($id);
            $step = DB::table('school_undo_steps')->where('id', $id);
            if (! $events || $response->getStatusCode() >= 400) {
                $step->delete();
            } else {
                $step->update(['payload' => Crypt::encrypt([
                    'events' => $events, 'scores' => request()->attributes->get('undo_scores'),
                ])]);
                $cutoff = self::history($user)->offset(49)->value('id');
                if ($cutoff) {
                    self::history($user)->where('id', '<', $cutoff)->delete();
                }
            }

            return $response;
        });
    }

    private function conflict(): never
    {
        throw ValidationException::withMessages(['undo' => 'Cannot undo safely because records or permissions have changed. Nothing was restored.']);
    }

    public function restore(User $user, int $id): void
    {
        DB::transaction(function () use ($user, $id) {
            $step = self::history($user)->lockForUpdate()->first();
            if (! $step || $step->id != $id) {
                $this->conflict();
            }
            $payload = Crypt::decrypt($step->payload);
            if (isset($payload['scores']) && ! app(TeacherScoresController::class)->canRestoreScores($user, $payload['scores'])) {
                $this->conflict();
            }
            $events = array_reverse($payload['events'] ?? $payload);
            $this->capture($id);
            $expected = [];
            foreach ($events as [$table,$before,$after]) {
                if (! in_array($table, UndoTables::EDITABLE, true)) {
                    $this->conflict();
                }
                if ($table === 'student_promotions' && $user->role === 'teacher') {
                    $decision = $after ?? $before;
                    $sources = $decision['source_classes'];
                    $classes = SchoolClass::whereIn('id', is_array($sources) ? $sources : json_decode($sources, true))
                        ->where('program', $decision['program'])
                        ->whereIn('class_group_id', ClassGroup::promotionGroupsFor($user)->select('id'))
                        ->whereHas('students', fn ($q) => $q->whereKey($decision['student_id'])->where('students.status', 'active'));
                    if (in_array($decision['program'], ClassGroup::CLASS_TEACHER_PROMOTIONS, true)) {
                        $classes->where('teacher_id', $user->id);
                    }
                    if (! $classes->exists()) {
                        $this->conflict();
                    }
                }
                $query = DB::table($table);
                if ($after) {
                    foreach (self::KEYS[$table] ?? ['id'] as $key) {
                        if (! isset($after[$key])) {
                            $this->conflict();
                        }
                        $query->where($key, $after[$key]);
                    }
                }
                $values = [];
                foreach ($before ?? [] as $key => $value) {
                    if ($after && array_key_exists($key, $after) && $after[$key] === $value) {
                        continue;
                    }
                    $values[$key] = is_array($value) ? json_encode($value, JSON_THROW_ON_ERROR) : $value;
                }
                if (! $after && $table === 'tbl_customer' && DB::getDriverName() === 'pgsql') {
                    DB::insert('insert into tbl_customer (cid,name) overriding system value values (?,?)', [$values['cid'], $values['name']]);
                } elseif (! $after) {
                    $query->insert($values);
                } elseif (! $before) {
                    $query->delete();
                } else {
                    $query->update($values);
                }
                $expected[] = [$table, $after, $before];
            }
            // The reverse writes must match exactly, including any FK cascades. Otherwise roll back everything.
            if ($this->finish($id) !== $expected) {
                $this->conflict();
            }
            DB::table('school_undo_steps')->where('id',$id)->delete();
        });
    }
}
