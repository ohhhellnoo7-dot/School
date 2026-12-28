<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class SchoolProfileController extends Controller
{
    public function updateName(Request $request)
    {
        $data = $request->validate([
            'school_name' => ['required', 'string', 'min:1', 'max:120'],
            'school_logo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,gif,bmp,webp,avif,tif,tiff,ico,heic,heif', 'max:8192'],
        ]);

        $oldLogo = DB::table('school_profile_settings')->where('id', 1)->value('logo_path');
        $newLogo = $request->file('school_logo')?->store('school-profile', 'local');
        abort_if($request->hasFile('school_logo') && ! $newLogo, 500, 'Unable to save the school logo. Please try again.');

        $values = ['school_name' => trim($data['school_name']), 'updated_at' => now()];
        if ($newLogo) {
            $values['logo_path'] = $newLogo;
        }

        try {
            DB::table('school_profile_settings')->updateOrInsert(
                ['id' => 1],
                $values + ['created_at' => now()],
            );
        } catch (\Throwable $exception) {
            if ($newLogo) {
                Storage::disk('local')->delete($newLogo);
            }
            throw $exception;
        }

        if ($newLogo && $oldLogo) {
            Storage::disk('local')->delete($oldLogo);
        }

        return back()->with('success', $newLogo ? __('School identity updated.') : __('School name updated.'));
    }

    public function updateLogo(Request $request)
    {
        $request->validate([
            'school_logo' => ['required', 'image', 'mimes:jpg,jpeg,png,gif,bmp,webp,avif,tif,tiff,ico,heic,heif', 'max:8192'],
        ]);

        $newPath = $request->file('school_logo')->store('school-profile', 'local');
        abort_unless($newPath, 500, 'Unable to save the school logo. Please try again.');
        $oldPath = DB::table('school_profile_settings')->where('id', 1)->value('logo_path');

        try {
            DB::table('school_profile_settings')->updateOrInsert(
                ['id' => 1],
                ['logo_path' => $newPath, 'updated_at' => now(), 'created_at' => now()],
            );
        } catch (\Throwable $exception) {
            Storage::disk('local')->delete($newPath);
            throw $exception;
        }

        if ($oldPath) {
            Storage::disk('local')->delete($oldPath);
        }

        return back()->with('success', __('School logo updated.'));
    }

    public function logo()
    {
        $path = DB::table('school_profile_settings')->where('id', 1)->value('logo_path');
        abort_unless($path && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, null, ['Cache-Control' => 'private, no-store']);
    }

    public function removeLogo()
    {
        $path = DB::table('school_profile_settings')->where('id', 1)->value('logo_path');
        DB::table('school_profile_settings')->where('id', 1)->update([
            'logo_path' => null,
            'updated_at' => now(),
        ]);

        if ($path) {
            Storage::disk('local')->delete($path);
        }

        return back()->with('success', __('School icon removed.'));
    }
}
