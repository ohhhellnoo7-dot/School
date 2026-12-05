<?php

namespace App\Http\Controllers;

use App\Models\Announcement;
use App\Models\SchoolClass;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

class ClassAnnouncementController extends Controller
{
    public function create(Request $request, ?int $schoolClass = null)
    {
        $teachingClasses = $this->teachingClasses($request->user());
        if ($schoolClass !== null) {
            $selectedClass = $teachingClasses->with('classGroup')->findOrFail($schoolClass);

            return view($request->ajax() ? 'school.class-announcements._form' : 'school.class-announcements.create', compact('selectedClass'));
        }

        $classes = $teachingClasses->with('classGroup')->orderBy('name')->orderBy('section')->get();

        return view($request->ajax() ? 'school.class-announcements._classes' : 'school.class-announcements.create', compact('classes'));
    }

    public function store(Request $request, int $schoolClass)
    {
        $class = $this->teachingClasses($request->user())->findOrFail($schoolClass);
        $data = $request->validate(['body' => ['required', 'string', 'max:5000']]);

        Announcement::create([
            'school_class_id' => $class->id,
            'created_by' => $request->user()->id,
            'title' => __('Class announcement'),
            'body' => $data['body'],
            'audience' => 'student',
            'published_at' => today(),
        ]);

        return redirect()->route('dashboard')->with('success', __('Class announcement posted.'));
    }

    private function teachingClasses(User $teacher): Builder
    {
        return SchoolClass::where(fn (Builder $classes) => $classes
            ->where('teacher_id', $teacher->id)
            ->orWhereHas('subjects', fn (Builder $subjects) => $subjects->where('teacher_id', $teacher->id))
            ->orWhereIn('school_classes.id', SchoolClass::scheduledForTeacher($teacher)->select('school_classes.id')));
    }
}
