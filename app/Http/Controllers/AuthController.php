<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class AuthController extends Controller
{
    public function login(Request $request)
    {
        $credentials = $request->validate(['email' => 'required|email', 'password' => 'required|string']);
        $email = $credentials['email'];
        $matches = User::whereRaw('LOWER(email) = ?', [mb_strtolower($email)])->pluck('email');
        $credentials['email'] = $matches->first(fn (string $stored) => $stored === $email)
            ?? ($matches->count() === 1 ? $matches->first() : $email);

        if (! Auth::attempt($credentials, $request->boolean('remember'))) {
            $request->attributes->set('login_failed', true);
            return back()->withErrors(['email' => 'The email or password is incorrect.'])->onlyInput('email');
        }
        $request->session()->regenerate();

        return redirect()->intended(route('dashboard'));
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
