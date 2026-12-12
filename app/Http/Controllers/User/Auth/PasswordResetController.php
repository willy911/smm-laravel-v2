<?php

/*
|--------------------------------------------------------------------------
| Source by jhonroot
|--------------------------------------------------------------------------
| * Facebook : https://fb.me/jhonroott  
| * Whatsapp : https://wa.me/6285349680016  
| * Telegram : https://t.me/jhondelton   
| * Web      : www.jhonroot.dev
|--------------------------------------------------------------------------
*/

namespace App\Http\Controllers\User\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Mail;
use App\Mail\User\Auth\RecoveryPassword;
use App\Mail\User\Auth\SendResetPasswordLink;
use App\Models\User\User;
use App\Models\User\UserActivityLog;
use App\Models\User\UserPasswordReset;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\RateLimiter;
use App\Models\User\UserRecoveryPasswordEmail;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class PasswordResetController extends Controller
{
    public function createRequest()
    {
        return inertia('user/auth/forgot-password');
    }

    public function storeRequest(ForgotPasswordRequest $request)
    {
        if (!$request->ajax()) return abort('404');
        if (!RateLimiter::attempt('limit:' . $request->ip(), 1, function () {}, 30)) {
            $seconds = RateLimiter::availableIn('limit:' . $request->ip());
            return back()->with('responseError', __('common.toast.throttle', ['seconds' => $seconds]));
        }
        $user = User::where([
            ['email', $request->input('user.email')],
            ['email_verified_at', '<>', null],
            ['status', '1']
        ])->first();
        if (!$user) {
            return back()->with('responseSuccess', __('auth.toast.reset_email_sent'));
        }
        $token = Str::random(64);
        UserPasswordReset::updateOrCreate(
            ['user_id' => $user->id],
            [
                'token'      => hash('sha256', $token),
                'created_at' => now(),
            ]
        );
        Mail::to($user->email)->queue(new SendResetPasswordLink((object) [
            'user'  => $user,
            'token' => $token
        ]));
        return back()->with('responseSuccess', __('auth.toast.reset_email_sent'));
    }

    public function createReset(string $token)
    {
        $userPasswordReset = $this->resolveResetToken($token);
        if (!$userPasswordReset) {
            return to_route('user.auth.password.request')->with('responseError', __('auth.toast.failed'));
        }

        return inertia('user/auth/reset-password', [
            'pageProps' => [
                'user'  => $userPasswordReset->user,
                'token' => $token
            ]
        ]);
    }

    public function storeReset(ResetPasswordRequest $request, string $token)
    {
        $userPasswordReset = $this->resolveResetToken($token);
        if (!$userPasswordReset) {
            return to_route('user.auth.password.request')->with('responseError', __('auth.toast.failed'));
        }

        $user = $userPasswordReset->user;
        $user->forceFill([
            'password'       => escape_input(Hash::make($request->input('user.new_password'))),
            'remember_token' => Str::random(60),
        ])->save();
        $userPasswordReset->delete();
        if (config('session.driver') === 'database') {
            DB::table('sessions')->where('user_id', $user->id)->delete();
        }
        $insertActivityLog = UserActivityLog::create([
            'user_id'     => $user->id,
            'ip_address'  => $request->ip(),
            'user_agent'  => $request->header('User-Agent'),
            'content_key'    => 'auth:log.update-password',
            'content_params' => (object) [],
        ]);
        return to_route('user.auth.signin')->with('responseSuccess', __('auth.toast.update_password'));
    }

    private function resolveResetToken(string $token): ?UserPasswordReset
    {
        $userPasswordReset = UserPasswordReset::where('token', hash('sha256', $token))->firstOrFail();

        $createdAt = $userPasswordReset->created_at
            ? Carbon::parse((string) $userPasswordReset->created_at)
            : null;
        if (!$createdAt || $createdAt->copy()->addMinutes(60)->isPast()) {
            $userPasswordReset->delete();

            return null;
        }

        return $userPasswordReset;
    }
}

class ForgotPasswordRequest extends FormRequest
{
    public function rules()
    {
        return [
            'user.email' => [
                'required',
                'email:rfc'
            ],
        ];
    }

    public function attributes()
    {
        return [
            'user.email' => __('common.labels.email'),
        ];
    }
}


class ResetPasswordRequest extends FormRequest
{
    public function rules(Request $request)
    {
        return [
            'user.new_password' => ['required', 'regex:/^[\w\d\p{P}\p{S}]+$/u', 'min:8', 'max:20'],
        ];
    }

    public function attributes()
    {
        return [
            'user.new_password' => __('common.labels.new_password'),
        ];
    }
}
