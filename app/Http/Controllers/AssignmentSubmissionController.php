<?php

namespace App\Http\Controllers;

use App\Support\SchoolModules;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AssignmentSubmissionController extends Controller
{
    public function store(Request $request, int $id)
    {
        $user = $request->user();
        abort_unless($user->role === 'student' && $user->student, 403);
        $request->validate(['pdf' => 'required|file|extensions:pdf|mimetypes:application/pdf|max:2048']);
        $bytes = $request->file('pdf')->get();
        if (!str_starts_with($bytes, '%PDF-') || !str_contains(substr($bytes, -1024), '%%EOF')) {
            throw ValidationException::withMessages(['pdf' => 'Choose a complete PDF document.']);
        }

        DB::transaction(function () use ($user, $id, $bytes) {
            $work = SchoolModules::query('assignments', $user)->lockForUpdate()->findOrFail($id);
            if ($work->deadline()->isPast()) {
                throw ValidationException::withMessages(['pdf' => 'The submission deadline has passed.']);
            }
            $student = $user->student->id;
            if ($work->team_size && !$work->participants()->where('student_id', $student)->whereNotNull('team')->exists()) {
                throw ValidationException::withMessages(['pdf' => 'Join a team before submitting your PDF.']);
            }
            // Keep the file and its access record together, including on replacement and deletion.
            $work->submissions()->updateOrCreate(['student_id' => $student], ['pdf' => base64_encode($bytes)]);
        });

        return redirect()->route('assignments.inbox')->withFragment('assignment-'.$id)
            ->with('joined', $id)->with('success', 'Your PDF was submitted.');
    }

    public function download(Request $request, int $id, int $submission)
    {
        $user = $request->user();
        abort_unless(in_array($user->role, ['teacher', 'student'], true), 403);
        $work = SchoolModules::query('assignments', $user)->findOrFail($id);
        $file = $work->submissions()
            ->when($user->role === 'student', fn ($query) => $query->where('student_id', $user->student?->id))
            ->findOrFail($submission);

        return response(base64_decode($file->pdf, true), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="assignment-'.$id.'-student-'.$file->student_id.'.pdf"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
