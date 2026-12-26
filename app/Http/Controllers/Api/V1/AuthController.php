<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ChangePasswordRequest;
use App\Http\Requests\Api\V1\LoginRequest;
use App\Http\Requests\Api\V1\RegisterRequest;
use App\Http\Requests\Api\V1\UpdateProfileRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\SubscriptionService;
use App\Services\UserOnboardingService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use App\Support\Identity;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class AuthController extends Controller
{
    public function __construct(private SubscriptionService $subscriptions) {}

    public function register(RegisterRequest $request, UserOnboardingService $onboarding): JsonResponse
    {
        try {
            $user = DB::transaction(function () use ($request, $onboarding) {
                $user = User::create([
                    ...$request->safe()->only(['name', 'email', 'phone', 'password']),
                    'currency' => config('qershen.default_currency'),
                    'timezone' => config('qershen.default_timezone'),
                ]);
                $onboarding->provision($user);

                return $user;
            });
        } catch (UniqueConstraintViolationException) {
            // Two sign-ups raced past validation; the unique index on email/phone caught the second.
            return ApiResponse::error('الإيميل أو رقم الموبايل ده مسجّل قبل كده. جرّب تسجّل دخول.', 422, code: 'already_registered');
        }

        return ApiResponse::created($this->authPayload($user, $request->input('device_name')), 'تم إنشاء حسابك. استمتع بـ 30 يوم مجاناً!');
    }

    public function login(LoginRequest $request): JsonResponse
    {
        $login = trim($request->input('login'));
        $field = filter_var($login, FILTER_VALIDATE_EMAIL) ? 'email' : 'phone';
        $value = $field === 'email' ? Identity::email($login) : Identity::phone($login);

        $user = User::where($field, $value)->first();

        if (! $user || ! Hash::check($request->input('password'), $user->password)) {
            return ApiResponse::error('بيانات الدخول غير صحيحة', 401, code: 'invalid_credentials');
        }

        return ApiResponse::success($this->authPayload($user, $request->input('device_name')), 'أهلاً بيك تاني!');
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();

        return ApiResponse::success(null, 'تم تسجيل الخروج');
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user();

        return ApiResponse::success([
            'user' => UserResource::make($user)->resolve($request),
            'subscription' => $this->subscriptions->status($user),
        ]);
    }

    public function updateProfile(UpdateProfileRequest $request): JsonResponse
    {
        $user = $request->user();
        try {
            $user->update($request->safe()->only(['name', 'email', 'phone', 'gender']));
        } catch (UniqueConstraintViolationException) {
            return ApiResponse::error('الإيميل أو رقم الموبايل ده مستخدم في حساب تاني.', 422, code: 'already_registered');
        }

        return ApiResponse::success(['user' => UserResource::make($user)->resolve($request)], 'اتحفظت بياناتك');
    }

    /** Changes the password and signs out every other device; this one stays logged in. */
    public function changePassword(ChangePasswordRequest $request): JsonResponse
    {
        $user = $request->user();
        $user->update(['password' => $request->input('password')]);

        $current = $user->currentAccessToken();
        $user->tokens()->when($current?->id, fn ($q, $id) => $q->whereKeyNot($id))->delete();

        return ApiResponse::success(null, 'اتغيّرت كلمة السر، وخرّجنا أي جهاز تاني كان داخل بحسابك');
    }

    private function authPayload(User $user, ?string $device): array
    {
        return [
            'token' => $user->createToken($device ?: 'mobile')->plainTextToken,
            'user' => UserResource::make($user)->resolve(request()),
            'subscription' => $this->subscriptions->status($user),
        ];
    }
}
