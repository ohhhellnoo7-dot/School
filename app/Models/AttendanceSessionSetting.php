<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AttendanceSessionSetting extends Model
{
    public const WORK_SESSIONS = ['Morning', 'Afternoon', 'Evening 1', 'Evening 2'];

    public static function workSessions(string $schedule): array
    {
        return $schedule === 'weekend' ? [...self::WORK_SESSIONS, 'Weekend'] : self::WORK_SESSIONS;
    }

    public static function settingKey(string $schedule, string $session): string
    {
        return $schedule === 'weekend' ? 'Weekend '.$session : $session;
    }

    protected $primaryKey = 'session';
    public $incrementing = false;
    protected $keyType = 'string';
    protected $guarded = [];
    protected $casts = ['grace_minutes' => 'integer'];
}
