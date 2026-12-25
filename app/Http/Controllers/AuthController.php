<?php

namespace App\Http\Controllers;

use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Password;

class AuthController extends Controller
{

    public function showLogin()
    {
        return view('teacher.login');
    }


    public function login(Request $request)
    {
        $credentials = $request->validate([
            'email'    => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        if (! Auth::attempt($credentials, $request->boolean('remember'))) {
            if ($request->wantsJson() || $request->ajax()) {
                return response()->json([
                    'message' => 'Email hoặc mật khẩu không đúng.',
                    'errors' => ['email' => ['Email hoặc mật khẩu không đúng.']],
                ], 422);
            }
            return back()
                ->withErrors(['email' => 'Email hoặc mật khẩu không đúng.'])
                ->onlyInput('email');
        }

        // Tài khoản bị khoá thì không cho vào
        if (Auth::user()->status === 'locked') {
            Auth::logout();
            return redirect()->route('teacher.login')
                ->withErrors(['email' => 'Tài khoản đã bị khoá. Liên hệ quản trị viên.'])
                ->onlyInput('email');
        }

        $request->session()->regenerate();

        $home = Auth::user()->role === 'super_admin'
            ? route('admin.dashboard') : route('teacher.dashboard');
        $intended = $request->session()->pull('url.intended', $home);

        return $this->respondOk($request, 'Đăng nhập thành công', $intended);
    }

    public function showRegister()
    {
        return view('teacher.register');
    }


    public function register(Request $request)
    {
        // Chuẩn hoá SĐT trước khi validate: bỏ khoảng trắng/dấu chấm/gạch, +84 / 84 → 0.
        $phone = preg_replace('/[^\d+]/', '', (string) $request->input('phone'));
        if (str_starts_with($phone, '+84')) {
            $phone = '0' . substr($phone, 3);
        } elseif (str_starts_with($phone, '84') && strlen($phone) === 11) {
            $phone = '0' . substr($phone, 2);
        }
        $request->merge(['phone' => $phone]);

        $data = $request->validate([
            'name'     => ['required', 'string', 'max:255'],
            'email'    => ['required', 'email', 'max:255', 'unique:users,email'],
            'phone'    => ['required', 'regex:/^0\d{9}$/'],
            'password' => ['required', 'confirmed', Password::min(8)],
        ], [
            'phone.required' => 'Vui lòng nhập số điện thoại (Zalo) để đội ngũ hỗ trợ liên hệ.',
            'phone.regex'    => 'Số điện thoại không hợp lệ — nhập đủ 10 số, VD: 0912 345 678.',
        ]);

        $user = null;
        DB::transaction(function () use ($data, &$user) {
            $user = User::create([
                'name'     => $data['name'],
                'email'    => $data['email'],
                'phone'    => $data['phone'],
                'password' => $data['password'], // tự hash nhờ cast 'hashed'
                'role'     => 'owner',           // luôn là owner — không nhận role từ input
                'status'   => 'active',
            ]);
            $user->update(['tenant_id' => $user->id]);

            // Gói dùng thử 2 tháng — giống tài khoản do admin tạo (giữ đúng mô hình trial).
            $trial = Plan::where('slug', 'trial')->first();
            if ($trial) {
                Subscription::create([
                    'tenant_id'          => $user->id,
                    'plan_id'            => $trial->id,
                    'status'             => 'trial',
                    'started_at'         => now()->toDateString(),
                    'current_period_end' => now()->addMonths(2)->toDateString(),
                ]);
            }
        });

        Auth::login($user);
        $request->session()->regenerate();

        app(\App\Services\TelegramNotifier::class)->newUser($user);

        return $this->respondOk($request, 'Đăng ký thành công', route('teacher.dashboard'));
    }


    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return $this->respondOk($request, 'Đã đăng xuất', route('teacher.login'));
    }
}
