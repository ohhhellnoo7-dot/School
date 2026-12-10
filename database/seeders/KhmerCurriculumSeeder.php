<?php
namespace Database\Seeders;
use Illuminate\Database\Seeder;
use App\Models\CurriculumProfile;
class KhmerCurriculumSeeder extends Seeder {
    public function run(): void {
        // Provisional Scholar defaults supplied by the school; not an approved national curriculum.
        foreach (\App\Services\KhmerCurriculumService::DEFAULT_PROFILES as [$grade, $stream, $subjects]) {
            $profile = CurriculumProfile::firstOrCreate(['program'=>'Khmer','grade'=>$grade,'stream'=>$stream], ['status'=>'provisional','notes'=>'Provisional Scholar configuration supplied by the school. Weekly allocations are editable school defaults. Official Ministry of Education requirements have not been verified.']);
            if ($profile->requirements()->exists()) continue;
            foreach ($subjects as $name => $hours) $profile->requirements()->create(['name'=>$name,'weekly_minutes'=>$hours*60,'lesson_minutes'=>in_array($name,['Khmer Literature','Mathematics'],true)?120:60,'position'=>$profile->requirements()->count()+1]);
        }
    }
}
