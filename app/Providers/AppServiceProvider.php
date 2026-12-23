<?php

namespace App\Providers;

use App\Support\CoordinationCache;
use App\Support\IntradayVolumeStore;
use App\Support\IntradayWorkerConnector;
use App\Support\ProviderConcurrencyLimiter;
use App\Support\QueueTelemetry;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskSkipped;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Http\Request;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\QueueBusy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        if (config('database.connections.'.IntradayVolumeStore::WORKER.'.driver') === 'mysql') {
            DB::extend(IntradayVolumeStore::WORKER, [IntradayWorkerConnector::class, 'make']);
        }

        // One process-local priority stack supplies context to every Massive
        // request made beneath a queued or interactive operation.
        $this->app->singleton(ProviderConcurrencyLimiter::class);
        $this->app->singleton(\App\Support\ProviderRequestReplay::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        ResetPassword::toMailUsing(function ($notifiable, string $token) {
            $url = url(route('password.reset', [
                'token' => $token,
                'email' => $notifiable->getEmailForPasswordReset(),
            ], false));

            return (new MailMessage)
                ->subject('Reset your GexOptions password')
                ->greeting('Hey!')
                ->line('We received a request to reset your password.')
                ->action('Reset Password', $url)
                ->line("If you didn't request this, you can ignore this email.");
        });

        $this->registerSchedulerMonitoring();
        $this->registerQueueMonitoring();
        $this->registerWorkRequestRateLimits();
    }

    protected function registerWorkRequestRateLimits(): void
    {
        RateLimiter::for('work-start', function (Request $request): array {
            $userKey = $request->user()?->getAuthIdentifier() ?: $request->ip();
            $response = fn (Request $request, array $headers) => $this->rateLimitResponse($headers);

            return [
                Limit::perMinute(max(1, (int) config('work_runs.rate_limits.user_per_minute', 120)))
                    ->by('work:user:'.$userKey)
                    ->response($response),
                Limit::perMinute(max(1, (int) config('work_runs.rate_limits.ip_per_minute', 240)))
                    ->by('work:ip:'.$request->ip())
                    ->response($response),
            ];
        });

        RateLimiter::for('work-status', function (Request $request): array {
            $limit = max(1, (int) config('work_runs.rate_limits.status_per_minute', 180));
            $response = fn (Request $request, array $headers) => $this->rateLimitResponse($headers);

            return [
                Limit::perMinute($limit)
                    ->by('work-status:user:'.($request->user()?->getAuthIdentifier() ?: $request->ip()))
                    ->response($response),
                Limit::perMinute($limit * 2)
                    ->by('work-status:ip:'.$request->ip())
                    ->response($response),
            ];
        });

        RateLimiter::for('market-data-read', function (Request $request): Limit {
            return Limit::perMinute(300)
                ->by('market-read:'.($request->user()?->getAuthIdentifier() ?: $request->ip()))
                ->response(function (Request $request, array $headers) {
                    $retryAfter = max(1, (int) ($headers['Retry-After'] ?? 60));
                    $subject = (string) ($request->user()?->getAuthIdentifier() ?: $request->ip());
                    // One diagnostic per account/window, with no identity,
                    // query string, headers, or market payload in the log.
                    $key = 'market-read-throttle-log:'.hash('sha256', $subject);
                    if (CoordinationCache::store()->add($key, true, $retryAfter)) {
                        Log::warning('market_data.read_rate_limited', [
                            'route' => $request->route()?->uri(),
                            'method' => $request->method(),
                            'limit_per_minute' => 300,
                            'retry_after_seconds' => $retryAfter,
                        ]);
                    }

                    return response()->json([
                        'message' => 'Too many data requests. Please wait before retrying.',
                        'code' => 'work_rate_limited',
                        'rate_limit_scope' => 'market-data-read',
                        'retry_after_seconds' => $retryAfter,
                    ], 429, $headers);
                });
        });
    }

    protected function rateLimitResponse(array $headers)
    {
        $retryAfter = max(1, (int) ($headers['Retry-After'] ?? 60));

        return response()->json([
            'message' => 'Too many refresh requests. Please retry later.',
            'code' => 'work_rate_limited',
            'retry_after_seconds' => $retryAfter,
        ], 429, $headers);
    }

    protected function registerSchedulerMonitoring(): void
    {
        Event::listen(ScheduledTaskStarting::class, function (ScheduledTaskStarting $event): void {
            Log::channel('scheduler')->info('scheduler.task.starting', $this->scheduledTaskContext($event->task));
        });

        Event::listen(ScheduledTaskFinished::class, function (ScheduledTaskFinished $event): void {
            Log::channel('scheduler')->info('scheduler.task.finished', array_merge(
                $this->scheduledTaskContext($event->task),
                [
                    'runtime_seconds' => round((float) $event->runtime, 2),
                    'exit_code' => $event->task->exitCode,
                ]
            ));
        });

        Event::listen(ScheduledTaskSkipped::class, function (ScheduledTaskSkipped $event): void {
            Log::channel('scheduler')->debug('scheduler.task.skipped', $this->scheduledTaskContext($event->task));
        });

        Event::listen(ScheduledTaskFailed::class, function (ScheduledTaskFailed $event): void {
            Log::channel('scheduler')->error('scheduler.task.failed', array_merge(
                $this->scheduledTaskContext($event->task),
                $this->safeQueueExceptionContext($event->exception)
            ));
        });
    }

    protected function registerQueueMonitoring(): void
    {
        Queue::createPayloadUsing(static fn (): array => app(QueueTelemetry::class)->payloadMetadata());
        Event::listen(JobProcessing::class, static function (JobProcessing $event): void {
            app(QueueTelemetry::class)->processing($event);
        });

        Event::listen(QueueBusy::class, function (QueueBusy $event): void {
            Log::channel('queue_monitor')->warning('queue.busy', [
                'connection' => $event->connection,
                'queue' => $event->queue,
                'size' => $event->size,
            ]);
        });

        Event::listen(JobExceptionOccurred::class, function (JobExceptionOccurred $event): void {
            Log::channel('queue_monitor')->warning('queue.job.exception', array_merge(
                $this->queueJobContext($event->job, $event->connectionName),
                $this->safeQueueExceptionContext($event->exception)
            ));
        });

        Event::listen(JobFailed::class, function (JobFailed $event): void {
            Log::channel('queue_monitor')->error('queue.job.failed', array_merge(
                $this->queueJobContext($event->job, $event->connectionName),
                $this->safeQueueExceptionContext($event->exception)
            ));
        });
    }

    protected function scheduledTaskContext(object $task): array
    {
        return [
            'name' => $task->description,
            'summary' => $task->getSummaryForDisplay(),
            'expression' => $task->getExpression(),
            'timezone' => (string) ($task->timezone ?: config('app.timezone')),
            'mutex_name' => $task->mutexName(),
        ];
    }

    protected function queueJobContext(object $job, ?string $connectionName = null): array
    {
        $context = [
            'connection' => $connectionName,
            'queue' => method_exists($job, 'getQueue') ? $job->getQueue() : null,
            'job_name' => method_exists($job, 'resolveName') ? $job->resolveName() : null,
            'job_id' => method_exists($job, 'getJobId') ? $job->getJobId() : null,
            'attempt' => method_exists($job, 'attempts') ? $job->attempts() : null,
        ];

        if (method_exists($job, 'uuid')) {
            $context['uuid'] = $job->uuid();
            $context['run_id'] = $job->uuid();
            $context['replay_command'] = 'php artisan queue:retry '.$job->uuid();
        }

        return array_filter($context, fn ($value) => ! is_null($value));
    }

    protected function safeQueueExceptionContext(\Throwable $exception): array
    {
        $haystack = strtolower($exception::class.' '.$exception->getMessage());
        $category = match (true) {
            str_contains($haystack, 'timeout'), str_contains($haystack, 'timed out') => 'timeout',
            str_contains($haystack, '429'), str_contains($haystack, 'rate limit') => 'provider_rate_limited',
            str_contains($haystack, '401'), str_contains($haystack, '403'), str_contains($haystack, 'unauthorized') => 'provider_authentication',
            str_contains($haystack, 'deadlock'), str_contains($haystack, 'sqlstate') => 'database',
            str_contains($haystack, 'connection'), str_contains($haystack, 'network') => 'network',
            default => 'unexpected',
        };

        return [
            'error_category' => $category,
            'exception' => $exception::class,
        ];
    }
}
