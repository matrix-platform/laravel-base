<?php //>

namespace MatrixPlatform\Services\Admin;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use MatrixPlatform\Captcha\CaptchaService;
use MatrixPlatform\Captcha\Driver;
use MatrixPlatform\Models\AuthToken;
use MatrixPlatform\Models\IdentityType;
use MatrixPlatform\Models\User;
use MatrixPlatform\Models\UserLogType;
use MatrixPlatform\Services\FileService;
use MatrixPlatform\Support\AdminPermission;
use MatrixPlatform\Support\CurrentUnit;
use MatrixPlatform\Support\RollbackCallbacks;
use MatrixPlatform\Support\UnitTree;

class AuthService {

    private const MFA_CHALLENGE_PREFIX = 'mfa-challenge:';

    public function __construct(private CaptchaService $captcha, private PasswordService $passwords, private MfaService $mfa) {}

    /**
     * @return array<string, mixed>|null
     */
    public function captcha(): ?array {
        return $this->captchaDriver()->generate();
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function captchaRules(): array {
        return $this->captchaDriver()->rules();
    }

    /**
     * @return array{token: string}|array{mfa: true, challenge: string}
     */
    public function login(string $username, string $password, string $token, string $code, ?string $trust): array {
        if (!$this->captchaDriver()->verify($token, $code)) {
            invalid('code', 'invalid-captcha');
        }

        $user = $this->findUser($username);

        $verified = $this->passwords->verify($user, $password);

        if ($user === null || !$verified) {
            if ($user !== null) {
                app(RollbackCallbacks::class)->persist(fn () => $user->writeLog(UserLogType::LoginFailed));
            }

            invalid('password', 'invalid-username-or-password');
        }

        if ($user->hasMfaEnabled() && !$this->mfa->trusted($user, $trust)) {
            $challenge = (string) Str::uuid();

            Cache::put(self::MFA_CHALLENGE_PREFIX . $challenge, $user->id, (int) cfg('admin.mfa-challenge-ttl'));

            return ['mfa' => true, 'challenge' => $challenge];
        }

        $user->writeLog(UserLogType::Login);

        return ['token' => $user->createToken()];
    }

    public function logout(?string $token): void {
        $auth = AuthToken::findByToken($token, IdentityType::User);

        if ($auth === null) {
            return;
        }

        $auth->expire_time = now();
        $auth->save();

        user()?->writeLog(UserLogType::Logout);
    }

    /**
     * @return array{token: string, trust?: string}
     */
    public function mfa(string $username, string $challenge, string $code, bool $remember): array {
        $userId = Cache::get(self::MFA_CHALLENGE_PREFIX . $challenge);

        if ($userId === null) {
            invalid('code', 'invalid-challenge');
        }

        $user = $this->findUser($username);

        if ($user === null || $user->id !== (int) $userId) {
            invalid('code', 'invalid-challenge');
        }

        $key = "matrix-mfa|{$user->id}";

        if (RateLimiter::increment($key, (int) cfg('admin.login-throttle-window') * 60) > (int) cfg('admin.login-throttle-max')) {
            Cache::forget(self::MFA_CHALLENGE_PREFIX . $challenge);

            error('too-many-requests', 429);
        }

        if (!$this->mfa->verify($user, $code)) {
            app(RollbackCallbacks::class)->persist(fn () => $user->writeLog(UserLogType::MfaChallengeFailed));

            invalid('code', 'invalid-code');
        }

        Cache::forget(self::MFA_CHALLENGE_PREFIX . $challenge);

        RateLimiter::clear($key);

        $user->writeLog(UserLogType::Login);

        $data = ['token' => $user->createToken()];

        if ($remember) {
            $data['trust'] = $this->mfa->issueTrust($user);
        }

        return $data;
    }

    public function passwd(User $user, string $current, string $password, ?string $token): void {
        $this->passwords->confirm($user, $current, 'current');

        $this->passwords->replace($user, $password, $token);

        $user->writeLog(UserLogType::ChangePassword);
    }

    /**
     * @return array{nodes: array<string, array<string, mixed>>, denied: list<string>, profile: ?User, max_upload_size: int, exports: bool, unit: ?int, unit_required: bool}
     */
    public function profile(?User $user): array {
        $required = $user !== null && app(CurrentUnit::class)->required();
        $granted = $user !== null && !$required;

        return [
            'nodes' => $granted ? app(AdminPermission::class)->getMenuNodes() : [],
            'denied' => $granted ? app(AdminPermission::class)->getDeniedGroups() : [],
            'profile' => $user?->makeHidden('permissions'),
            'max_upload_size' => app(FileService::class)->maxUploadSize(),
            'exports' => config('matrix.export-queue') === true,
            'unit' => $granted ? app(CurrentUnit::class)->id() : null,
            'unit_required' => $required
        ];
    }

    /**
     * @return list<array{id: int, parent_id: ?int, title: ?string}>
     */
    public function units(): array {
        return app(UnitTree::class)->describe(app(CurrentUnit::class)->selectable());
    }

    private function captchaDriver(): Driver {
        return $this->captcha->driver(config()->string('matrix.admin-captcha-provider'));
    }

    private function findUser(string $username): ?User {
        return User::query()
            ->where('username', $username)
            ->whereEnabled()
            ->first();
    }

}
