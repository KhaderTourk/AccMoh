<?php

namespace App\Http\Controllers\Cp;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class AuthController extends Controller
{
    public function showLoginForm()
    {
        if (Auth::check()) {
            if (Auth::user()->is_platform_admin) {
                return redirect()->route('super.dashboard');
            }

            return redirect()->route('cp.dashboard');
        }
        return response()->view('cp.auth.login')
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, private');
    }

    public function login(Request $request)
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required'],
        ]);

        $remember = $request->boolean('remember');

        if (Auth::attempt($credentials, $remember)) {
            $user = Auth::user();
            if (!$user->is_active) {
                Auth::logout();
                return back()->withErrors(['email' => 'حسابك غير مفعّل. تواصل مع مدير النظام.']);
            }
            if ($user->is_platform_admin) {
                $request->session()->regenerate();
                return redirect()->route('super.dashboard');
            }
            if (! $user->tenant_id) {
                Auth::logout();
                return back()->withErrors(['email' => 'الحساب غير مرتبط بنسخة نظام.']);
            }
            $request->session()->regenerate();
            return redirect()->intended(route('cp.dashboard'));
        }

        return back()->withErrors(['email' => 'بيانات الدخول غير صحيحة.'])->onlyInput('email');
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        return redirect()->route('cp.login');
    }
}
