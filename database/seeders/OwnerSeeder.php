<?php

namespace Database\Seeders;

use App\Enums\AccountType;
use App\Models\User;
use App\Services\Import\HistoryImporter;
use App\Services\UserOnboardingService;
use App\Support\Identity;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * Seeds the owner's own profile and imports their Oct–Dec 2026 history into it.
 *
 * Identity comes from .env (never committed), so no personal data or password lives in git:
 *   QERSHEN_OWNER_NAME, QERSHEN_OWNER_EMAIL, QERSHEN_OWNER_PHONE,
 *   QERSHEN_OWNER_PASSWORD_HASH (preferred: keeps an existing password) or QERSHEN_OWNER_PASSWORD.
 *
 * Safe to run again: an existing owner is reused as-is (password untouched), and the history
 * import is idempotent (deterministic client_uuids), so nothing is duplicated.
 */
class OwnerSeeder extends Seeder
{
    public const HISTORY_FILE = 'database/imports/personal_history_2026_q4.php';

    public function run(UserOnboardingService $onboarding): void
    {
        $owner = config('qershen.owner');
        $email = Identity::email($owner['email'] ?? null);
        if (! $email) {
            $this->command?->warn('QERSHEN_OWNER_EMAIL is not set: skipping the owner profile and history import.');

            return;
        }
        $phone = Identity::phone($owner['phone'] ?? null);

        $user = User::where('email', $email)->first();
        if (! $user) {
            if ($phone && User::where('phone', $phone)->exists()) {
                throw new RuntimeException("Phone {$phone} already belongs to another user; refusing to create a duplicate.");
            }
            $password = $owner['password_hash'] ?: ($owner['password'] ?: throw new RuntimeException('Set QERSHEN_OWNER_PASSWORD_HASH or QERSHEN_OWNER_PASSWORD.'));
            $user = new User([
                'name' => $owner['name'] ?: 'Owner',
                'email' => $email,
                'phone' => $phone,
                'currency' => config('qershen.default_currency'),
                'timezone' => config('qershen.default_timezone'),
            ]);
            // A ready-made bcrypt hash is stored raw (the 'hashed' cast would reject one made with other
            // cost settings); a plain password goes through the cast and gets hashed.
            if ($owner['password_hash']) {
                if (! password_get_info($password)['algo']) {
                    throw new RuntimeException('QERSHEN_OWNER_PASSWORD_HASH is not a password hash.');
                }
                $user->setRawAttributes(['password' => $password] + $user->getAttributes());
            } else {
                $user->password = $password;
            }
            $user->saveQuietly();
            $onboarding->provision($user);
            $this->command?->info("Owner profile created: #{$user->id} {$email}");
        } else {
            $this->command?->info("Owner profile exists: #{$user->id} {$email} (left unchanged)");
        }

        if (! is_file(base_path(self::HISTORY_FILE))) {
            $this->command?->warn('No history file at '.self::HISTORY_FILE.' (it is not committed): skipped the import.');

            return;
        }

        $account = $user->accounts()->where('type', AccountType::Cash->value)->orderBy('id')->firstOrFail();
        $importer = new HistoryImporter(require base_path(self::HISTORY_FILE));
        $written = $importer->commit($importer->plan($user, $account));
        $this->command?->info('History import ('.$importer->batch().'): '.json_encode($written)
            .' — cash now '.number_format($account->fresh()->balance_minor / 100, 2).' EGP');
    }
}
