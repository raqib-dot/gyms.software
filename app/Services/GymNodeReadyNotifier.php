<?php

namespace App\Services;

use App\Jobs\NotifyGymOwnerNodeReadyJob;
use App\Mail\GymNodeReadyMail;
use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\ServerNodeLaunch;
use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Once a gym has moved onto the node launched for it, checks that the gym's
 * own address answers on that node and emails the owner their sign-in details.
 */
class GymNodeReadyNotifier
{
    public const SETTINGS_KEY = 'server.owner_email';

    private const SIGNUP_PASSWORD_KEY = 'onboarding.signup_credentials';

    public const STATUS_SENT = 'sent';
    public const STATUS_WAITING = 'waiting';
    public const STATUS_VERIFICATION_FAILED = 'verification_failed';
    public const STATUS_SKIPPED = 'skipped';

    /**
     * Keep the password the owner typed at signup, encrypted, so it can go in
     * the "your server is ready" email. Removed once that email is sent.
     */
    public static function rememberSignupPassword(Gym $gym, string $password): void
    {
        if ($password === '') {
            return;
        }

        $settings = is_array($gym->settings) ? $gym->settings : [];
        data_set($settings, self::SIGNUP_PASSWORD_KEY.'.password_encrypted', Crypt::encryptString($password));
        data_set($settings, self::SIGNUP_PASSWORD_KEY.'.stored_at', now()->toIso8601String());
        $gym->forceFill(['settings' => $settings])->save();
    }

    public static function forgetSignupPassword(Gym $gym): void
    {
        $settings = is_array($gym->settings) ? $gym->settings : [];
        if (data_get($settings, self::SIGNUP_PASSWORD_KEY) === null) {
            return;
        }

        data_forget($settings, self::SIGNUP_PASSWORD_KEY);
        $gym->forceFill(['settings' => $settings])->save();
    }

    /**
     * The password chosen at signup, but only while it still opens the account
     * (a reset in between makes the stored one useless — and wrong to send).
     */
    public static function signupPasswordFor(Gym $gym, User $owner): ?string
    {
        $encrypted = trim((string) data_get($gym->settings, self::SIGNUP_PASSWORD_KEY.'.password_encrypted', ''));
        if ($encrypted === '') {
            return null;
        }

        try {
            $plain = Crypt::decryptString($encrypted);
        } catch (\Throwable) {
            return null;
        }

        if ($plain === '' || ! Hash::check($plain, (string) $owner->password)) {
            return null;
        }

        return $plain;
    }

    /**
     * The launch that built this gym's own node, when that node is $node.
     */
    public static function dedicatedLaunchFor(Gym $gym, ServerNode $node): ?ServerNodeLaunch
    {
        return $gym->nodeLaunches()
            ->where('status', ServerNodeLaunch::STATUS_SUCCEEDED)
            ->where('server_node_id', $node->id)
            ->latest('id')
            ->first();
    }

    /**
     * Queue the check-then-email once the gym has moved onto its own node.
     * No-op for shared nodes and for gyms already emailed.
     */
    public static function queueIfDedicatedNode(Gym $gym, ServerNode $targetNode): bool
    {
        if (self::dedicatedLaunchFor($gym, $targetNode) === null) {
            return false;
        }

        if ((string) data_get($gym->settings, self::SETTINGS_KEY.'.status', '') === self::STATUS_SENT) {
            return false;
        }

        NotifyGymOwnerNodeReadyJob::dispatch((int) $gym->id)->delay(now()->addSeconds(30));

        return true;
    }

    /**
     * Confirm the gym's address answers on its node, then email the owner.
     *
     * @return array{status: string, message: string, login_url?: string}
     */
    public function verifyAndNotify(Gym $gym): array
    {
        $gym = $gym->fresh();
        if (! $gym) {
            return ['status' => self::STATUS_SKIPPED, 'message' => 'Gym no longer exists.'];
        }

        if ((string) data_get($gym->settings, self::SETTINGS_KEY.'.status', '') === self::STATUS_SENT) {
            return ['status' => self::STATUS_SKIPPED, 'message' => 'Owner already emailed.'];
        }

        $node = $gym->serverNode;
        if (! $node) {
            return $this->record($gym, self::STATUS_WAITING, 'The gym is not on its own node yet.');
        }

        $launch = self::dedicatedLaunchFor($gym, $node);
        if ($launch === null) {
            return $this->record($gym, self::STATUS_SKIPPED, 'The gym is on a shared node, not one launched for it.');
        }

        $baseUrl = $gym->tenantBaseUrl();
        if ($baseUrl === null) {
            return $this->record($gym, self::STATUS_WAITING, 'The gym has no web address yet.');
        }
        $loginUrl = $baseUrl.'/gym/login';

        $probe = $this->probe($loginUrl, $node);
        if (! $probe['live']) {
            return $this->record($gym, self::STATUS_WAITING, $probe['message']);
        }

        $owner = $this->owner($gym);
        if (! $owner) {
            return $this->record($gym, self::STATUS_SKIPPED, 'No owner account with an email address.');
        }

        $password = self::signupPasswordFor($gym, $owner);

        Mail::to((string) $owner->email)->send(new GymNodeReadyMail(
            gym: $gym,
            owner: $owner,
            loginUrl: $loginUrl,
            password: $password,
            nodeCity: $this->nodeCity($launch),
        ));

        self::forgetSignupPassword($gym);
        $result = $this->record($gym->fresh(), self::STATUS_SENT, 'Sign-in details emailed to '.$owner->email.'.');
        $result['login_url'] = $loginUrl;

        Log::info('Gym node ready email sent.', [
            'gym_id' => $gym->id,
            'node_id' => $node->id,
            'login_url' => $loginUrl,
            'password_included' => $password !== null,
        ]);

        return $result;
    }

    /**
     * Is the gym's sign-in page answering? A 200 on /gym/login through the
     * public hostname means Cloudflare routes the gym to a node that knows it
     * (a node that doesn't host the gym answers 404 for that host).
     *
     * @return array{live: bool, message: string}
     */
    public function probe(string $loginUrl, ServerNode $node): array
    {
        try {
            $response = Http::timeout(20)->connectTimeout(10)->withoutRedirecting()->get($loginUrl);
        } catch (\Throwable $e) {
            return ['live' => false, 'message' => 'Could not reach '.$loginUrl.': '.$e->getMessage()];
        }

        $status = $response->status();
        if ($status !== 200) {
            return ['live' => false, 'message' => $loginUrl.' answered HTTP '.$status.'.'];
        }

        // Belt and braces: the node itself must be marked active and reachable.
        if ($node->status !== 'active' || $node->health_status === 'unreachable') {
            return ['live' => false, 'message' => 'Node '.$node->name.' is '.$node->status.'/'.$node->health_status.'.'];
        }

        return ['live' => true, 'message' => 'Live at '.$loginUrl.'.'];
    }

    private function owner(Gym $gym): ?User
    {
        return User::query()
            ->withoutGlobalScopes()
            ->where('gym_id', $gym->id)
            ->where('role', 'gym_owner')
            ->whereNotNull('email')
            ->orderBy('id')
            ->first();
    }

    private function nodeCity(ServerNodeLaunch $launch): string
    {
        $regionId = (string) data_get($launch->request_payload, 'vultr_region', '');
        foreach (VultrRegionCatalogService::shipped() as $row) {
            if ($row['id'] === $regionId) {
                return $row['city'].', '.$row['country_name'];
            }
        }

        return '';
    }

    /**
     * @return array{status: string, message: string}
     */
    private function record(Gym $gym, string $status, string $message): array
    {
        $settings = is_array($gym->settings) ? $gym->settings : [];
        data_set($settings, self::SETTINGS_KEY.'.status', $status);
        data_set($settings, self::SETTINGS_KEY.'.message', $message);
        data_set($settings, self::SETTINGS_KEY.'.updated_at', now()->toIso8601String());
        if ($status === self::STATUS_SENT) {
            data_set($settings, self::SETTINGS_KEY.'.sent_at', now()->toIso8601String());
        }
        $gym->forceFill(['settings' => $settings])->save();

        return ['status' => $status, 'message' => $message];
    }
}
