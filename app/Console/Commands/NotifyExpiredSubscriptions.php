<?php

namespace App\Console\Commands;

use App\Mail\SubscriptionExpiredMail;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Renewal email for users whose plan ended "yesterday" (UTC):
 *  - ends_at was yesterday, or
 *  - it expired yesterday because credit or the article cap ran out.
 * Users who now hold a valid active plan or a queued one get nothing.
 */
class NotifyExpiredSubscriptions extends Command
{
    protected $signature = 'subscriptions:notify-expired
                            {--dry-run : only list the recipients, send nothing}';

    protected $description = 'Email users whose subscription expired yesterday';

    public function handle(): int
    {
        $start = now('UTC')->subDay()->startOfDay();
        $end = $start->copy()->addDay();
        $dryRun = (bool) $this->option('dry-run');

        $userIds = Subscription::query()
            ->where(function ($q) use ($start, $end) {
                // ended by date (whether still "active" or already expired)
                $q->whereIn('status', [Subscription::STATUS_ACTIVE, Subscription::STATUS_EXPIRED])
                    ->whereBetween('ends_at', [$start, $end]);
            })
            ->orWhere(function ($q) use ($start, $end) {
                // expired yesterday (credit / article cap); an older ends_at means it was already notified
                $q->where('status', Subscription::STATUS_EXPIRED)
                    ->whereBetween('updated_at', [$start, $end])
                    ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', $start));
            })
            ->distinct()
            ->pluck('user_id');

        $users = User::query()
            ->whereIn('id', $userIds)
            ->whereNotNull('email')
            ->whereDoesntHave('subscriptions', fn ($q) => $q
                ->where(fn ($q) => $q->where('status', Subscription::STATUS_ACTIVE)->where('ends_at', '>', now()))
                ->orWhere('status', Subscription::STATUS_QUEUED))
            ->get(['id', 'email', 'name']);

        $sent = 0;

        foreach ($users as $user) {
            if ($dryRun) {
                $this->line("user #{$user->id} {$user->email}");

                continue;
            }

            try {
                Mail::to($user->email)->send(new SubscriptionExpiredMail($user));
                $sent++;
            } catch (Throwable $e) {
                Log::error('subscription.renew_mail_failed', ['user_id' => $user->id, 'error' => $e->getMessage()]);
                $this->error("user #{$user->id}: {$e->getMessage()}");
            }
        }

        $this->info(($dryRun ? '[dry-run] ' : '')."expired yesterday: {$users->count()}, emails sent: {$sent}");

        if (! $dryRun) {
            // scheduled runs keep no console output; this line shows the command ran, even with zero recipients
            Log::info('subscription.renew_mail_run', ['expired' => $users->count(), 'sent' => $sent]);
        }

        return self::SUCCESS;
    }
}
