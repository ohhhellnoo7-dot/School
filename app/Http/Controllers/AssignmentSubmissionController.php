<?php

namespace App\Http\Controllers;

use App\Support\SchoolModules;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AssignmentSubmissionController extends Controller
{
    public function pending(Request $request)
    {
        return response()->json(['pending' => \App\Models\Assignment::pendingReviewsFor($request->user())])
            ->header('Cache-Control', 'private, no-store');
    }

    public function live(Request $request)
    {
        $user = $request->user();
        abort_unless($user->role === 'teacher', 403);
        $ids = $request->validate(['ids' => 'required|array|max:12', 'ids.*' => 'integer'])['ids'];
        $works = SchoolModules::query('assignments', $user)->whereKey($ids)
            ->with(['submissions:id,assignment_id,student_id,filename,updated_at,score,revision', 'submissions.student:id,name'])
            ->with('subject.schoolClass.classGroup')->get(['id', 'team_size', 'subject_id', 'due_date']);
        $works->where('team_size', '>', 0)->load([
            'participants.student:id,name,user_id,photo,gender',
            'participants.student.user:id,profile_photo_path,gender',
        ]);

        return response()->json($works->mapWithKeys(fn ($work) => [
            $work->id => view('school.assignments.submitted-files', compact('work'))->render(),
        ]))->header('Cache-Control', 'private, no-store');
    }

    public function score(Request $request, int $id, int $submission)
    {
        $user = $request->user();
        abort_unless(in_array($user->role, ['teacher', 'administrator'], true), 403);
        $data = $request->validate(['score' => 'required|numeric|min:0|decimal:0,2', 'revision' => 'required|string|max:36']);
        $revision = DB::transaction(function () use ($user, $id, $submission, $data) {
            $work = SchoolModules::query('assignments', $user)->lockForUpdate()->findOrFail($id);
            $file = $work->submissions()->whereKey($submission)->first(['student_id', 'revision']);
            abort_unless($file && ($file->revision ?? 'legacy') === $data['revision'], 409,
                'This submission changed. Review the latest file before scoring.');

            $ids = [$file->student_id];
            if ($work->team_size) {
                $team = $work->participants()->where('student_id', $file->student_id)->value('team');
                $members = $team ? $work->participants()->where('team', $team)
                    : $work->participants()->where('student_id', $file->student_id);
                if ($team) $ids = $members->pluck('student_id')->all();
            }

            app(\App\Services\MonthlySubjectScores::class)->recordAssignment($work, $user, $ids, $data['score']);
            if ($work->team_size) {
                $members->update(['team_score' => $team ? $data['score'] : null]);
            }

            // Invalidate all open reviews for this team without changing upload times.
            $revision = (string) \Illuminate\Support\Str::uuid();
            $work->submissions()->whereIn('student_id', $ids)->toBase()
                ->update(['score' => $data['score'], 'revision' => $revision]);
            return $revision;
        });
        return response()->json(['score' => (float) $data['score'], 'revision' => $revision]);
    }

    public function store(Request $request, int $id)
    {
        $user = $request->user();
        abort_unless($user->role === 'student' && $user->student, 403);
        $request->validate(['file' => 'required|file|max:2048']);
        $upload = $request->file('file');
        $filename = preg_replace('/[\p{Cc}\p{Cf}]/u', '', $upload->getClientOriginalName());
        $filename = mb_substr(trim($filename ?? ''), -255) ?: 'submission';
        $bytes = $upload->get();

        $submission = DB::transaction(function () use ($user, $id, $bytes, $filename) {
            $work = SchoolModules::query('assignments', $user)->lockForUpdate()->findOrFail($id);
            if ($work->deadline()->isPast()) {
                throw ValidationException::withMessages(['file' => 'The submission deadline has passed.']);
            }
            $student = $user->student->id;
            if ($work->team_size && !$work->participants()->where('student_id', $student)->whereNotNull('team')->exists()) {
                throw ValidationException::withMessages(['file' => 'Join a team before submitting your file.']);
            }
            // Keep the file and its access record together, including on replacement and deletion.
            $submission = $work->submissions()->firstOrNew(['student_id' => $student]);
            $submission->fill(['pdf' => base64_encode($bytes), 'filename' => $filename]);
            $submission->updated_at = now();
            $submission->score = $work->team_size
                ? $work->participants()->where('student_id', $student)->value('team_score') : null;
            $submission->revision = (string) \Illuminate\Support\Str::uuid();
            $submission->saveOrFail();

            return $submission;
        });

        if ($request->expectsJson()) {
            return response()->json([
                'filename' => $submission->filename,
                'size' => strlen($bytes),
                'submittedAt' => $submission->updated_at->format('M j, Y, g:i A'),
                'download' => route('assignments.download', [$id, $submission->id]),
            ])->header('Cache-Control', 'private, no-store');
        }

        return redirect()->route('assignments.inbox')->withFragment('assignment-'.$id)
            ->with('joined', $id)->with('success', 'Your file was submitted.');
    }

    public function destroy(Request $request, int $id)
    {
        $user = $request->user();
        abort_unless($user->role === 'student' && $user->student, 403);

        DB::transaction(function () use ($user, $id) {
            $work = SchoolModules::query('assignments', $user)->lockForUpdate()->findOrFail($id);
            if ($work->deadline()->isPast()) {
                throw ValidationException::withMessages(['file' => 'The submission deadline has passed.']);
            }

            $work->submissions()->where('student_id', $user->student->id)->firstOrFail()->delete();
        });

        return redirect()->route('assignments.inbox')->withFragment('submit-'.$id)
            ->with('joined', $id)->with('success', 'Submission removed. You can submit again before the deadline.');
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

        $bytes = base64_decode($file->pdf, true);
        return response($bytes, 200, [
            'X-Submission-Revision' => $file->revision ?? 'legacy',
            'X-Preview-Type' => (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: 'application/octet-stream',
            'Content-Type' => 'application/octet-stream',
            'Content-Disposition' => \Symfony\Component\HttpFoundation\HeaderUtils::makeDisposition('attachment', $name, $fallback),
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
