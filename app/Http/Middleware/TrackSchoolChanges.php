<?php

namespace App\Http\Middleware;

use App\Services\SchoolUndo;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TrackSchoolChanges
{
    public function handle(Request $request, Closure $next)
    {
        if ($request->isMethodSafe() || ! $request->user() || $request->routeIs('logout', 'login', 'undo.*')
            || $request->allFiles()
            || ! in_array(DB::getDriverName(), ['pgsql', 'sqlite'])) {
            return $next($request);
        }
        $label = match ($request->route()->getName()) {
            'promotions.pass' => 'Auto pass '.$request->string('program')->limit(40),
            'promotions.holds', 'teacher.scores.hold' => 'Promotion decisions',
            'teacher.scores.store' => 'Class scores '.$request->string('month')->limit(10),
            default => str($request->route()->getName() ?: $request->route()->uri())->replace(['.', '-', '_', '/'], ' ')->headline()->limit(100)->toString(),
        };

        return app(SchoolUndo::class)->record($request->user(), $label, fn () => $next($request));
    }
}
