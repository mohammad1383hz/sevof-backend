<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Models\Ticket;
use App\Models\TicketReply;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * تعریف کارشناس‌های پشتیبانی و گزارش پاسخ‌گویی تیکت‌ها (فقط در پنل مدیریت)
 */
class AdminSupportController extends Controller
{
    /** پاسخی که بیش از این (دقیقه) بعد از پیام کاربر بیاید «با تأخیر» حساب می‌شود */
    public const LATE_AFTER_MINUTES = 120;

    public function index()
    {
        $supporters = Admin::where('role', 'support')->latest()->get();

        $replyCounts = TicketReply::whereIn('admin_id', $supporters->pluck('id'))
            ->selectRaw('admin_id, COUNT(*) as total')
            ->groupBy('admin_id')
            ->pluck('total', 'admin_id');

        return view('admin.support.supporters', compact('supporters', 'replyCounts'));
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'username' => ['required', 'string', 'max:100', 'alpha_dash', Rule::unique('admins', 'username')],
            'password' => ['required', 'string', 'min:8', 'max:100'],
        ]);

        Admin::create($data + ['role' => 'support', 'is_active' => true]);

        return back()->with('success', "کارشناس «{$data['name']}» ساخته شد. آدرس ورودش: ".route('support.login'));
    }

    public function update(Request $request, Admin $admin)
    {
        abort_unless($admin->isSupport(), 404);

        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'password' => ['nullable', 'string', 'min:8', 'max:100'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        if (empty($data['password'])) {
            unset($data['password']);
        }

        $admin->update($data);

        return back()->with('success', "اطلاعات «{$admin->name}» ذخیره شد.");
    }

    public function report(Request $request)
    {
        $days = in_array((int) $request->query('days'), [1, 7, 30, 90], true) ? (int) $request->query('days') : 30;
        $since = now()->subDays($days);
        $filterAdmin = $request->integer('admin') ?: null;

        $tickets = Ticket::query()
            ->whereHas('replies', fn ($q) => $q->where('created_at', '>=', $since))
            ->with(['replies:id,ticket_id,admin_id,is_staff_reply,created_at', 'user:id,name,phone'])
            ->latest('id')
            ->get(['id', 'user_id', 'subject', 'status', 'created_at']);

        $staff = [];
        $rows = [];

        foreach ($tickets as $ticket) {
            $waitingSince = null;
            $delays = [];
            $responders = [];

            foreach ($ticket->replies as $reply) {
                if (! $reply->is_staff_reply) {
                    $waitingSince ??= $reply->created_at;
                    continue;
                }

                // پاسخ‌های قبل از بازه فقط صف انتظار را صفر می‌کنند
                if ($reply->created_at->lt($since)) {
                    $waitingSince = null;
                    continue;
                }

                $s = $staff[$reply->admin_id] ??= ['replies' => 0, 'tickets' => [], 'delays' => [], 'late' => 0];
                $s['replies']++;
                $s['tickets'][$ticket->id] = true;
                $responders[$reply->admin_id] = true;

                if ($waitingSince) {
                    $minutes = (int) $waitingSince->diffInMinutes($reply->created_at, true);
                    $s['delays'][] = $minutes;
                    $s['late'] += $minutes > self::LATE_AFTER_MINUTES ? 1 : 0;
                    $delays[] = $minutes;
                    $waitingSince = null;
                }

                $staff[$reply->admin_id] = $s;
            }

            $rows[] = [
                'ticket' => $ticket,
                'responders' => array_keys($responders),
                'first' => $delays[0] ?? null,
                'max' => $delays ? max($delays) : null,
                'waiting' => $ticket->status !== 'closed' && $waitingSince ? (int) $waitingSince->diffInMinutes(now(), true) : null,
            ];
        }

        $closed = Ticket::where('closed_at', '>=', $since)->whereNotNull('closed_by')
            ->selectRaw('closed_by, COUNT(*) as total')->groupBy('closed_by')->pluck('total', 'closed_by');
        $referred = Ticket::where('referred_at', '>=', $since)->whereNotNull('referred_by')
            ->selectRaw('referred_by, COUNT(*) as total')->groupBy('referred_by')->pluck('total', 'referred_by');

        $people = Admin::where('role', 'support')
            ->orWhereIn('id', array_merge(array_keys($staff), $closed->keys()->all(), $referred->keys()->all()))
            ->get(['id', 'name', 'role', 'is_active'])
            ->keyBy('id');

        $stats = $people->map(function (Admin $admin) use ($staff, $closed, $referred) {
            $s = $staff[$admin->id] ?? ['replies' => 0, 'tickets' => [], 'delays' => [], 'late' => 0];

            return [
                'admin' => $admin,
                'replies' => $s['replies'],
                'tickets' => count($s['tickets']),
                'avg' => $s['delays'] ? (int) round(array_sum($s['delays']) / count($s['delays'])) : null,
                'max' => $s['delays'] ? max($s['delays']) : null,
                'late' => $s['late'],
                'answered' => count($s['delays']),
                'closed' => (int) ($closed[$admin->id] ?? 0),
                'referred' => (int) ($referred[$admin->id] ?? 0),
            ];
        })->sortByDesc('replies')->values();

        $allDelays = array_merge(...array_column($staff, 'delays') ?: [[]]);
        $oldestOpen = Ticket::where('status', 'open')->oldest('last_reply_at')->value('last_reply_at');

        return view('admin.support.report', [
            'days' => $days,
            'filterAdmin' => $filterAdmin,
            'stats' => $stats,
            'people' => $people,
            'rows' => collect($rows)
                ->when($filterAdmin, fn ($c) => $c->filter(fn ($r) => in_array($filterAdmin, $r['responders'], true)))
                ->take(100),
            'summary' => [
                'tickets' => Ticket::where('created_at', '>=', $since)->count(),
                'open' => Ticket::where('status', 'open')->count(),
                'oldestOpen' => $oldestOpen ? (int) now()->diffInMinutes($oldestOpen, true) : null,
                'avg' => $allDelays ? (int) round(array_sum($allDelays) / count($allDelays)) : null,
                'late' => count(array_filter($allDelays, fn ($m) => $m > self::LATE_AFTER_MINUTES)),
                'referred' => Ticket::referredPending()->count(),
            ],
            'lateAfter' => self::LATE_AFTER_MINUTES,
        ]);
    }

    /** ۷۵ → «۱ ساعت و ۱۵ دقیقه» */
    public static function duration(?int $minutes): string
    {
        if ($minutes === null) {
            return '—';
        }
        if ($minutes < 60) {
            return $minutes.' دقیقه';
        }
        if ($minutes < 1440) {
            $m = $minutes % 60;

            return intdiv($minutes, 60).' ساعت'.($m ? ' و '.$m.' دقیقه' : '');
        }
        $h = intdiv($minutes % 1440, 60);

        return intdiv($minutes, 1440).' روز'.($h ? ' و '.$h.' ساعت' : '');
    }
}
