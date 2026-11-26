<?php

namespace Tests\Feature;

use App\Jobs\SendLifecycleEmailJob;
use App\Models\User;
use App\Notifications\LifecycleEmailNotification;
use App\Services\LifecycleEmailManager;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class LifecycleEmailAccessTest extends TestCase
{
    private const TEMPLATES = [
        'welcome_signup', 'checkout_reminder_1', 'checkout_reminder_2', 'trial_started',
        'payment_failed_1', 'payment_failed_2', 'payment_failed_3',
        'cancellation_confirmation', 'cancellation_winback',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'cache.default' => 'array', 'plans.default_subscription_name' => 'default']);
        DB::purge('sqlite');
        (require database_path('migrations/0001_01_01_000000_create_users_table.php'))->up();
        Schema::table('users', function (Blueprint $table): void {
            $table->string('stripe_id')->nullable();
            $table->timestamp('trial_ends_at')->nullable();
            $table->string('complimentary_plan')->nullable();
        });
        (require database_path('migrations/2025_12_23_063737_create_subscriptions_table.php'))->up();
        (require database_path('migrations/2025_12_23_063738_create_subscription_items_table.php'))->up();
        (require database_path('migrations/2026_02_11_000001_create_lifecycle_email_logs_table.php'))->up();
        $this->travelTo(CarbonImmutable::parse('2026-11-26 12:00:00', 'UTC'));
        Notification::fake();
    }

    public function test_stale_billing_jobs_recheck_a_complimentary_grant_at_execution(): void
    {
        $user = $this->user();
        $jobs = array_map(fn ($template) => new SendLifecycleEmailJob($user->id, 'queued:'.$template, $template), self::TEMPLATES);
        // These jobs existed before the grant. No queue cleanup is required to suppress them.
        DB::table('users')->where('id', $user->id)->update(['complimentary_plan' => 'earlybird']);
        foreach ($jobs as $job) {
            $this->subscriptionFor($user, $job->template);
            $job->handle(app(LifecycleEmailManager::class));
        }

        Notification::assertNothingSent();
        $this->assertSame(0, DB::table('lifecycle_email_logs')->count());
    }

    public function test_existing_billing_emails_still_send_once_for_ordinary_users(): void
    {
        $user = $this->user();
        foreach (self::TEMPLATES as $template) {
            $this->subscriptionFor($user, $template);
            $job = new SendLifecycleEmailJob($user->id, 'ordinary:'.$template, $template);
            $job->handle(app(LifecycleEmailManager::class));
            $job->handle(app(LifecycleEmailManager::class));
        }

        $this->assertSame(count(self::TEMPLATES), DB::table('lifecycle_email_logs')->count());
        Notification::assertSentToTimes($user, LifecycleEmailNotification::class, count(self::TEMPLATES));
    }

    public function test_suppression_does_not_record_a_sent_marker_and_an_unknown_plan_is_not_a_grant(): void
    {
        $user = $this->user('earlybird');
        $job = new SendLifecycleEmailJob($user->id, 'checkout:test', 'checkout_reminder_1');
        $job->handle(app(LifecycleEmailManager::class));
        $this->assertSame(0, DB::table('lifecycle_email_logs')->count());

        DB::table('users')->where('id', $user->id)->update(['complimentary_plan' => 'not-a-configured-plan']);
        $job->handle(app(LifecycleEmailManager::class));
        Notification::assertSentToTimes($user, LifecycleEmailNotification::class, 1);
        $this->assertSame(1, DB::table('lifecycle_email_logs')->count());
    }

    public function test_ordinary_nonbilling_account_messages_are_not_suppressed(): void
    {
        $user = $this->user('earlybird');
        (new SendLifecycleEmailJob($user->id, 'account:update', 'account_update'))
            ->handle(app(LifecycleEmailManager::class));

        Notification::assertSentTo($user, LifecycleEmailNotification::class,
            fn ($notification) => $notification->template === 'account_update');
    }

    public function test_daily_cancellation_scan_skips_complimentary_users_without_changing_other_dispatches(): void
    {
        Queue::fake();
        $complimentaryGrace = $this->user('earlybird');
        $complimentaryEnded = $this->user('earlybird');
        $ordinaryGrace = $this->user();
        $ordinaryEnded = $this->user();
        foreach ([$complimentaryGrace, $ordinaryGrace] as $user) {
            $this->subscriptionFor($user, 'cancellation_confirmation');
        }
        foreach ([$complimentaryEnded, $ordinaryEnded] as $user) {
            $this->subscriptionFor($user, 'cancellation_winback');
        }

        $this->artisan('emails:lifecycle-run')->expectsOutput('Lifecycle email scan dispatched for 2 users.')->assertSuccessful();
        Queue::assertPushed(SendLifecycleEmailJob::class, 2);
        Queue::assertPushed(SendLifecycleEmailJob::class,
            fn ($job) => $job->userId === $ordinaryGrace->id && $job->template === 'cancellation_confirmation');
        Queue::assertPushed(SendLifecycleEmailJob::class,
            fn ($job) => $job->userId === $ordinaryEnded->id && $job->template === 'cancellation_winback');
        Queue::assertNotPushed(SendLifecycleEmailJob::class,
            fn ($job) => in_array($job->userId, [$complimentaryGrace->id, $complimentaryEnded->id], true));
    }

    private function user(?string $plan = null): User
    {
        $id = DB::table('users')->insertGetId(['name' => 'Lifecycle User', 'email' => uniqid('user-', true).'@example.test',
            'password' => 'unused', 'complimentary_plan' => $plan, 'stripe_id' => uniqid('cus_'),
            'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function subscriptionFor(User $user, string $template): void
    {
        DB::table('subscriptions')->where('user_id', $user->id)->delete();
        if (in_array($template, ['welcome_signup', 'checkout_reminder_1', 'checkout_reminder_2'], true)) {
            return;
        }
        DB::table('subscriptions')->insert([
            'user_id' => $user->id, 'type' => 'default', 'stripe_id' => uniqid('sub_'), 'stripe_price' => 'price_fixture',
            'stripe_status' => match ($template) {
                'trial_started' => 'trialing',
                'payment_failed_1', 'payment_failed_2', 'payment_failed_3' => 'past_due',
                'cancellation_winback' => 'canceled',
                default => 'active',
            },
            'trial_ends_at' => $template === 'trial_started' ? now()->addDays(7) : null,
            'ends_at' => match ($template) {
                'cancellation_confirmation' => now()->addDays(3),
                'cancellation_winback' => now()->subDays(8),
                default => null,
            },
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
