<?php

use App\Support\SampleSchoolVerifier;
use App\Jobs\SendTelegramSchoolBalance;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schedule;

Artisan::command('telegram:refresh-balance {--check-chat}', function () {
    $token = config('services.telegram_payments.token');
    $chatId = config('services.telegram_payments.chat_id');
    if (! $token || ! $chatId) {
        return;
    }

    if (! $this->option('check-chat')) {
        SendTelegramSchoolBalance::dispatchSync(['USD']);

        return;
    }

    $cache = Cache::store('database');
    $cursor = 'telegram-balance-updates:'.hash('sha256', $token.'|'.$chatId);
    $request = Http::connectTimeout(5)->timeout(10);
    $caBundle = storage_path('app/private/telegram-ca.pem');
    if (is_file($caBundle)) {
        $request->withOptions(['verify' => $caBundle]);
    }

    try {
        $response = $request->get('https://api.telegram.org/bot'.$token.'/getUpdates', [
            'offset' => $cache->get($cursor, 0),
            'allowed_updates' => '["message","channel_post"]',
        ]);
    } catch (\Illuminate\Http\Client\ConnectionException) {
        $this->error('Could not check Telegram for new messages.');

        return 1;
    }

    if (! $response->successful() || $response->json('ok') !== true) {
        $this->error('Telegram rejected the message check (HTTP '.$response->status().').');

        return 1;
    }

    $updates = collect($response->json('result'));
    if ($updates->isEmpty()) {
        return;
    }

    if ($updates->contains(function (array $update) use ($chatId) {
        $message = $update['message'] ?? $update['channel_post'] ?? [];

        return (string) data_get($message, 'chat.id') === (string) $chatId;
    })) {
        SendTelegramSchoolBalance::dispatchSync(['USD']);
    }

    $cache->forever($cursor, $updates->max('update_id') + 1);
})->purpose('Refresh the Telegram balance card after new chat messages');

Schedule::command('telegram:refresh-balance --check-chat')->everyFiveSeconds()->withoutOverlapping(1);

Artisan::command('school:assign-khmer-homerooms', function () {
    $result = app(\App\Services\KhmerHomerooms::class)->assignMissing();
    $this->info("Assigned {$result['assigned']} Khmer homerooms.");
    foreach ($result['missing'] as $class) {
        $this->warn("No eligible subject teacher for {$class}.");
    }
})->purpose('Fill vacant Khmer homerooms using eligible subject teachers in the class or grade and stream');

Artisan::command('attendance:refresh-teachers', function () {
    app(\App\Services\TeacherScanAttendance::class)->refreshDate(today()->toDateString());
})->purpose('Mark unscanned scheduled teacher sessions absent after the ten-minute grace period');

\Illuminate\Support\Facades\Schedule::command('attendance:refresh-teachers')->everyMinute()->withoutOverlapping();

Artisan::command('school:setup-chinese {--year=2026-2027} {--dry-run}', function () {
    if (! preg_match('/^\d{4}-\d{4}$/', $this->option('year'))) throw new \InvalidArgumentException('Use an academic year such as 2026-2027.');
    $dryRun = $this->option('dry-run');
    if ($dryRun) \Illuminate\Support\Facades\DB::beginTransaction();
    try {
        $this->line(json_encode(app(\App\Services\ChineseProgramSetup::class)->apply($this->option('year')), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    } finally {
        if ($dryRun) \Illuminate\Support\Facades\DB::rollBack();
    }
})->purpose('Back up and fill Chinese evening lessons Monday-Friday for Grades 1-12');

Artisan::command('school:setup-english {--year=2026-2027} {--dry-run}', function () {
    if (! preg_match('/^\d{4}-\d{4}$/', $this->option('year'))) throw new \InvalidArgumentException('Use an academic year such as 2026-2027.');
    $dryRun = $this->option('dry-run');
    if ($dryRun) \Illuminate\Support\Facades\DB::beginTransaction();
    try {
        $report = app(\App\Services\EnglishProgramSetup::class)->apply($this->option('year'));
        $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    } finally {
        if ($dryRun) \Illuminate\Support\Facades\DB::rollBack();
    }
})->purpose('Back up and rebuild English Grades 1–12 with 12 full-time and 12 part-time confirmed teacher records');

Artisan::command('school:khmer-timetable-draft {--year=}', function () {
    $draft = app(\App\Services\KhmerTimetableDraft::class)->prepare($this->option('year') ?: null);
    $path = 'timetable-drafts/khmer-'.now()->format('Ymd-His').'.json';
    if (! \Illuminate\Support\Facades\Storage::disk('local')->put($path, json_encode($draft, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE))) throw new \RuntimeException('Could not save draft report.');
    $this->info('Review artifact: '.$path.'; status: '.$draft['status']);
    $this->line(count($draft['blockers']).' blockers. No live timetable was changed.');
    foreach (array_slice($draft['blockers'], 0, 12) as $blocker) $this->warn($blocker['message']);
    return $draft['status'] === 'blocked' ? 1 : 0;
})->purpose('Prepare a read-only complete Khmer draft or a report of blocking prerequisites; never publishes');

Artisan::command('school:generate-teacher-schedules', function () {
    $backup = 'app/private/timetable-backup-'.now()->format('Ymd-His').'.json';
    \Illuminate\Support\Facades\File::ensureDirectoryExists(dirname(storage_path($backup)));
    file_put_contents(storage_path($backup), \App\Models\Schedule::all()->toJson(JSON_PRETTY_PRINT));
    $count = \App\Support\TeacherTimetable::generate();
    $this->info("Created {$count} weekly lessons. Previous timetable: storage/{$backup}");
})->purpose('Back up and rebuild teacher schedules with class rotations and evening-only Chinese lessons');

Artisan::command('school:apply-teacher-session-stops', function () {
    app(\App\Services\TeacherSessionStops::class)->applyDue();
})->purpose('Apply teacher session stops that have reached their effective date');

\Illuminate\Support\Facades\Schedule::command('school:apply-teacher-session-stops')->daily()->timezone(config('app.timezone'));

Artisan::command('school:homework-overdue', function () {
    // A missed scheduler tick must not delay a student's live result.
    $now = now('Asia/Phnom_Penh')->toImmutable();
    $since = \Illuminate\Support\Facades\Cache::get('homework.deadline-scan', $now->subDay());
    if ($since > $now) $since = $now->subDay();
    $affected = [];
    $works = \App\Models\Assignment::whereIn('publication_state', ['published', 'archived'])
        ->where('due_date', '>=', $since->toDateString())
        ->where('due_date', '<', $now->addDay()->toDateString())
        ->with('subject.schoolClass')->select('id', 'subject_id', 'due_date', 'due_time', 'created_at');
    foreach ($works->lazyById() as $work) {
        $deadline = $work->deadline()->shiftTimezone('Asia/Phnom_Penh');
        if ($deadline->lt($since) || !$deadline->lt($now)) continue;
        $room = $work->subject?->schoolClass;
        if (!$room) continue;
        $date = $room->homework_month_policy === 'created' ? $work->created_at : $deadline;
        if ($date) $affected[$room->id][$date->format('Y-m')] = $room;
    }
    foreach ($affected as $months) {
        foreach ($months as $month => $room) {
            $report = app(\App\Services\MonthlyHomeworkScores::class)->report($room, $room->students()->pluck('students.id')->all(), $month);
            if ($report['revision']) continue;
            $missing = array_sum(array_column($report['students'], 'missing'));
            $this->info("Class {$room->id} / {$month} / {$missing} missing");
            logger()->info('Homework deadline check', ['class'=>$room->id, 'month'=>$month, 'missing'=>$missing]);
        }
    }
    \Illuminate\Support\Facades\Cache::put('homework.deadline-scan', $now);
})->purpose('Check newly overdue homework and recalculate affected open months');

\Illuminate\Support\Facades\Schedule::command('school:homework-overdue')->everyMinute()
    ->timezone('Asia/Phnom_Penh')->withoutOverlapping(10);

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('school:verify-sample', function () {
    $report = SampleSchoolVerifier::report();
    $this->table(['Dataset', 'Count'], collect($report['counts'])->map(fn ($count, $label) => [$label, $count])->values()->all());
    foreach ($report['checks'] as $label => $passed) {
        if ($passed) {
            $this->info('PASS: '.$label);
        } else {
            $this->error('FAIL: '.$label);
        }
    }

    return in_array(false, $report['checks'], true) ? 1 : 0;
})->purpose('Read-only verification of the fictional Cambodian school dataset');
