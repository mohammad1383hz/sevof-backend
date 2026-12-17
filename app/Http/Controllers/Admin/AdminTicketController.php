<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Mail\TicketReplyMail;
use App\Models\Admin;
use App\Models\Subscription;
use App\Models\Ticket;
use App\Models\TicketReply;
use App\Models\TicketReplyAttachment;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

class AdminTicketController extends Controller
{
    public function index(Request $request)
    {
        $status = $request->string('status')->toString() ?: null;

        $tickets = Ticket::query()
            ->with(['user:id,name,email,phone', 'latestStaffReply.admin:id,name'])
            ->withCount('replies')
            ->when($status === 'referred', fn ($q) => $q->referredPending())
            ->when($status && $status !== 'referred', fn ($q) => $q->where('status', $status))
            ->latest('last_reply_at')
            ->latest()
            ->paginate(20)
            ->withQueryString();

        return view('admin.tickets.index', [
            'tickets' => $tickets,
            'status' => $status,
            'counts' => [
                'open' => Ticket::where('status', 'open')->count(),
                'referred' => Ticket::referredPending()->count(),
            ],
        ]);
    }

    public function show(Ticket $ticket)
    {
        $ticket->load([
            'replies.user:id,name',
            'replies.admin:id,name',
            'replies.attachments',
            'user:id,name,email,phone',
            'referrer:id,name',
        ]);

        return view('admin.tickets.show', [
            'ticket' => $ticket,
            'package' => $this->packageStatus($ticket->user),
        ]);
    }

    /**
     * کارشناس پشتیبانی تیکت را به مدیر اصلی ارجاع می‌دهد
     */
    public function refer(Request $request, Ticket $ticket)
    {
        $data = $request->validate(['note' => ['nullable', 'string', 'max:2000']]);

        $ticket->update([
            'referred_at' => now(),
            'referred_by' => $this->currentStaff($request)->id,
            'referral_note' => $data['note'] ?? null,
            'referral_resolved_at' => null,
        ]);

        return redirect()->route('support.tickets.index')->with('success', "تیکت #{$ticket->id} به مدیر ارجاع شد.");
    }

    /**
     * وضعیت پکیج کاربر برای کارشناس: [کلید، عنوان، توضیح]
     */
    private function packageStatus(?User $user): array
    {
        if (! $user) {
            return ['none', 'کاربر یافت نشد', null];
        }

        $active = $user->activeSubscription()->with('plan')->first();

        if ($active?->plan && ! $active->plan->is_free) {
            return ['active', 'پکیج '.$active->plan->name.' فعال', $active->ends_at ? 'تا '.$active->ends_at->format('Y-m-d') : null];
        }

        $paid = Subscription::where('user_id', $user->id)
            ->whereHas('plan', fn ($q) => $q->where('is_free', false))
            ->with('plan')
            ->latest()
            ->first();

        if ($paid) {
            return ['expired', 'قبلاً پکیج خریده، الان فعال نیست', 'آخرین پکیج: '.($paid->plan->name ?? '—')];
        }

        return ['none', 'پکیج نخریده', $active?->plan ? 'پلن رایگان '.$active->plan->name : null];
    }

    private function currentStaff(Request $request): Admin
    {
        return Admin::findOrFail($request->session()->get('admin_id'));
    }

    public function reply(Request $request, Ticket $ticket)
    {
        $request->validate([
            'message' => ['required', 'string', 'min:1', 'max:5000'],
            'images' => ['nullable', 'array', 'max:5'],
            'images.*' => ['image', 'max:5120'], // حداکثر ۵ مگابایت هر عکس
        ]);

        $admin = Admin::find($request->session()->get('admin_id'));

        if (! $admin) {
            abort(403, 'Admin is not authenticated.');
        }

        $reply = DB::transaction(function () use ($request, $ticket, $admin) {
            $reply = $ticket->replies()->create([
                'admin_id' => $admin->id,
                'message' => $request->input('message'),
                'is_staff_reply' => true,
            ]);

            $this->storeAttachments($request, $reply);

            return $reply;
        });

        $ticket->update([
            'status' => 'answered',
            'last_reply_at' => now(),
            // پاسخ مدیر یعنی ارجاع رسیدگی شد؛ پاسخ کارشناس ارجاع را باز نگه می‌دارد
            ...($this->resolvesReferral($admin, $ticket) ? ['referral_resolved_at' => now()] : []),
        ]);

        $ticket->loadMissing('user');

        $this->sendTicketReplyMail($ticket, $reply);

        return back()->with('success', 'Your reply was sent.');
    }

    public function close(Request $request, Ticket $ticket)
    {
        $admin = $this->currentStaff($request);

        $ticket->update([
            'status' => 'closed',
            'closed_at' => now(),
            'closed_by' => $admin->id,
            ...($this->resolvesReferral($admin, $ticket) ? ['referral_resolved_at' => now()] : []),
        ]);

        return back()->with('success', 'Ticket closed.');
    }

    private function resolvesReferral(Admin $admin, Ticket $ticket): bool
    {
        return ! $admin->isSupport() && $ticket->isReferredPending();
    }

    /**
     * ارسال ایمیل «پاسخ جدید» به کاربر - فقط اگر کاربر ایمیل معتبر داشته باشد
     * اگر ارسال ایمیل به هر دلیلی شکست بخورد، ثبت پاسخ ادمین نباید تحت تأثیر قرار بگیرد.
     */
    private function sendTicketReplyMail(Ticket $ticket, TicketReply $reply): void
    {
        $user = $ticket->user;

        if (!$user || empty($user->email)) {
            Log::info('AdminTicketController: user has no email, skipping reply mail', [
                'user_id' => $user?->id,
                'ticket_id' => $ticket->id,
            ]);

            return;
        }

        try {
            Mail::to($user->email)->send(new TicketReplyMail($ticket, $reply));
        } catch (Throwable $e) {
            Log::error('AdminTicketController: failed to send reply mail', [
                'user_id' => $user->id,
                'ticket_id' => $ticket->id,
                'reply_id' => $reply->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * ذخیره‌ی تصاویر ضمیمه‌ی پاسخ ادمین روی دیسک و ثبت رکورد در جدول attachments
     */
    private function storeAttachments(Request $request, TicketReply $reply): void
    {
        $files = $request->file('images', []);

        if (empty($files)) {
            return;
        }

        foreach ($files as $file) {
            if (!$file->isValid()) {
                continue;
            }

            $path = $file->store('ticket-attachments', 'public');

            TicketReplyAttachment::create([
                'ticket_reply_id' => $reply->id,
                'disk' => 'public',
                'path' => $path,
                'original_name' => $file->getClientOriginalName(),
                'mime_type' => $file->getClientMimeType(),
                'size' => $file->getSize(),
            ]);
        }
    }
}
