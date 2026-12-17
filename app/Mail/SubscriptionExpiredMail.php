<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/** "Your plan ended" reminder with a link to renew. */
class SubscriptionExpiredMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public readonly User $user) {}

    public function build(): self
    {
        $renewUrl = rtrim((string) config('app.front_url'), '/').'/subscription';
        $name = trim((string) $this->user->name);

        return $this->subject('Your Sevof plan has ended')
            ->html(
                '<div style="font-family: Arial, Helvetica, sans-serif; line-height: 1.6; color: #111827;">'
                .'<p>Hi'.($name !== '' ? ' '.e($name) : '').',</p>'
                .'<p>Your Sevof plan ended yesterday, so new articles, SEO Doctor fixes and automations are paused.</p>'
                .'<p>Everything you made is still there. Renew to pick up right where you left off.</p>'
                .'<p><a href="'.e($renewUrl).'" style="display:inline-block;background:#4f46e5;color:#fff;padding:10px 18px;border-radius:8px;text-decoration:none;">Renew my plan</a></p>'
                .'<p style="color:#6b7280;font-size:12px;">You get this email once, the day after a plan ends.</p>'
                .'</div>'
            );
    }
}
