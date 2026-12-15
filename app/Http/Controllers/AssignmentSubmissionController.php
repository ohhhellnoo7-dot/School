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
        $request->validate(['file' => 'required|file|max:2048']);
        $upload = $request->file('file');
        $filename = preg_replace('/[\p{Cc}\p{Cf}]/u', '', $upload->getClientOriginalName());
        $filename = mb_substr(trim($filename ?? ''), -255) ?: 'submission';
        $bytes = $upload->get();

        DB::transaction(function () use ($user, $id, $bytes, $filename) {
            $work = SchoolModules::query('assignments', $user)->lockForUpdate()->findOrFail($id);
            if ($work->deadline()->isPast()) {
                throw ValidationException::withMessages(['file' => 'The submission deadline has passed.']);
            }
            $student = $user->student->id;
            if ($work->team_size && !$work->participants()->where('student_id', $student)->whereNotNull('team')->exists()) {
                throw ValidationException::withMessages(['file' => 'Join a team before submitting your file.']);
            }
            // Keep the file and its access record together, including on replacement and deletion.
            $work->submissions()->updateOrCreate(['student_id' => $student], ['pdf' => base64_encode($bytes), 'filename' => $filename]);
        });

        return redirect()->route('assignments.inbox')->withFragment('assignment-'.$id)
            ->with('joined', $id)->with('success', 'Your file was submitted.');
    }

    public function download(Request $request, int $id, int $submission)
    {
        $user = $request->user();
        abort_unless(in_array($user->role, ['teacher', 'student'], true), 403);
        $work = SchoolModules::query('assignments', $user)->findOrFail($id);
        $file = $work->submissions()
            ->when($user->role === 'student', fn ($query) => $query->where('student_id', $user->student?->id))
            ->findOrFail($submission);

        $legacy = "assignment-{$id}-student-{$file->student_id}.pdf";
        $name = $file->filename ?? $legacy;
        $fallback = preg_replace('/[^a-zA-Z0-9._ -]/', '_', $name);

        return response(base64_decode($file->pdf, true), 200, [
            'Content-Type' => 'application/octet-stream',
            'Content-Disposition' => \Symfony\Component\HttpFoundation\HeaderUtils::makeDisposition('attachment', $name, $fallback),
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
