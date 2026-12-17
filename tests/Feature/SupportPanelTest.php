<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\AdminSupportController;
use App\Models\Admin;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * پنل پشتیبان (/ticket): تعریف کارشناس، جدا بودن از /admin، ارجاع به مدیر و گزارش تأخیر.
 * shortcut: جدول‌ها دستی ساخته می‌شوند چون مایگریشن‌های پروژه روی sqlite اجرا نمی‌شوند.
 */
class SupportPanelTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class);
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'session.driver' => 'array', 'mail.default' => 'array', 'cache.default' => 'array']);

        Schema::create('admins', function (Blueprint $t) { $t->id(); $t->string('name'); $t->string('username')->unique(); $t->string('password'); $t->string('role')->default('viewer'); $t->boolean('is_active')->default(true); $t->timestamp('last_login_at')->nullable(); $t->timestamps(); });
        Schema::create('users', function (Blueprint $t) { $t->id(); $t->string('name')->nullable(); $t->string('email')->nullable(); $t->string('phone')->nullable(); $t->string('password')->nullable(); $t->timestamps(); });
        Schema::create('plans', function (Blueprint $t) { $t->id(); $t->string('token')->nullable(); $t->string('name'); $t->string('slug'); $t->boolean('is_free')->default(false); $t->timestamps(); });
        Schema::create('subscriptions', function (Blueprint $t) { $t->id(); $t->foreignId('user_id'); $t->foreignId('plan_id'); $t->string('status'); $t->timestamp('starts_at')->nullable(); $t->timestamp('ends_at')->nullable(); $t->timestamps(); });
        Schema::create('tickets', function (Blueprint $t) { $t->id(); $t->foreignId('user_id'); $t->string('token')->nullable(); $t->string('subject'); $t->string('category')->nullable(); $t->string('priority')->default('normal'); $t->string('status')->default('open'); $t->timestamp('last_reply_at')->nullable(); $t->timestamp('closed_at')->nullable(); $t->timestamp('referred_at')->nullable(); $t->foreignId('referred_by')->nullable(); $t->text('referral_note')->nullable(); $t->timestamp('referral_resolved_at')->nullable(); $t->foreignId('closed_by')->nullable(); $t->timestamps(); });
        Schema::create('ticket_replies', function (Blueprint $t) { $t->id(); $t->foreignId('ticket_id'); $t->foreignId('user_id')->nullable(); $t->foreignId('admin_id')->nullable(); $t->text('message')->nullable(); $t->boolean('is_staff_reply')->default(false); $t->timestamps(); });
        Schema::create('ticket_reply_attachments', function (Blueprint $t) { $t->id(); $t->foreignId('ticket_reply_id'); $t->string('disk'); $t->string('path'); $t->string('original_name')->nullable(); $t->string('mime_type')->nullable(); $t->integer('size')->nullable(); $t->timestamps(); });
    }

    public function test_support_panel_flow(): void
    {
        $this->withoutVite();
        $boss = Admin::create(['name' => 'Boss', 'username' => 'boss', 'password' => 'secret123', 'role' => 'super_admin']);
        $pro = Plan::create(['name' => 'Pro', 'slug' => 'pro']);
        $user = User::forceCreate(['name' => 'Ali', 'phone' => '09120000000', 'email' => 'a@example.test']);
        Subscription::create(['user_id' => $user->id, 'plan_id' => $pro->id, 'status' => 'active', 'ends_at' => now()->addMonth()]);
        $user2 = User::forceCreate(['name' => 'Sara', 'phone' => '09130000000']);

        $t0 = now()->subHours(5);
        $ticket = Ticket::forceCreate(['user_id' => $user->id, 'subject' => 'مشکل اتصال', 'status' => 'open', 'last_reply_at' => $t0, 'created_at' => $t0]);
        $ticket->replies()->forceCreate(['user_id' => $user->id, 'message' => 'سلام کمک', 'is_staff_reply' => false, 'created_at' => $t0]);
        $ticket2 = Ticket::forceCreate(['user_id' => $user2->id, 'subject' => 'سوال دوم', 'status' => 'open', 'last_reply_at' => now()->subMinutes(30)]);
        $ticket2->replies()->forceCreate(['user_id' => $user2->id, 'message' => 'سوال دارم', 'is_staff_reply' => false, 'created_at' => now()->subMinutes(30)]);

        // مدیر کارشناس می‌سازد
        $this->withSession(['admin_id' => $boss->id])
            ->post('/admin/supporters', ['name' => 'Reza', 'username' => 'reza', 'password' => 'support123'])->assertRedirect();
        $sup = Admin::where('username', 'reza')->firstOrFail();
        $this->assertSame('support', $sup->role);

        // ورود کارشناس به /ticket و نه /admin
        $this->flushSession();
        $this->post('/ticket/login', ['username' => 'reza', 'password' => 'support123'])->assertRedirect(route('support.tickets.index'));
        $this->flushSession();
        $this->withSession(['admin_id' => $sup->id])->get('/admin')->assertRedirect(route('support.tickets.index'));
        $this->withSession(['admin_id' => $sup->id])->get('/admin/sales')->assertRedirect(route('support.tickets.index'));
        $this->withSession(['admin_id' => $sup->id])->get('/admin/ticket-report')->assertRedirect(route('support.tickets.index'));

        // لیست و صفحهٔ تیکت برای کارشناس
        $this->withSession(['admin_id' => $sup->id])->get('/ticket')
            ->assertOk()->assertSee('مشکل اتصال')->assertDontSee('گزارش فروش');
        $this->withSession(['admin_id' => $sup->id])->get("/ticket/{$ticket->id}")
            ->assertOk()->assertSee('پکیج Pro فعال')->assertSee('09120000000')->assertSee('ارجاع به مدیر')->assertDontSee('ورود به حساب کاربر');
        $this->withSession(['admin_id' => $sup->id])->get("/ticket/{$ticket2->id}")->assertSee('پکیج نخریده');

        // پاسخ کارشناس (۵ ساعت بعد از پیام = با تأخیر) و ارجاع
        $this->withSession(['admin_id' => $sup->id])->post("/ticket/{$ticket->id}/reply", ['message' => 'در حال بررسی'])->assertRedirect();
        $ticket->refresh();
        $this->assertSame('answered', $ticket->status);
        $this->assertSame($sup->id, $ticket->replies()->where('is_staff_reply', true)->first()->admin_id);

        $this->withSession(['admin_id' => $sup->id])->post("/ticket/{$ticket->id}/refer", ['note' => 'نیاز به بررسی مدیر'])
            ->assertRedirect(route('support.tickets.index'));
        $this->assertTrue($ticket->refresh()->isReferredPending());

        // مدیر در «ارجاع‌شده به من» می‌بیند
        $this->withSession(['admin_id' => $boss->id])->get('/admin/tickets?status=referred')
            ->assertOk()->assertSee('مشکل اتصال')->assertDontSee('سوال دوم');
        $this->withSession(['admin_id' => $boss->id])->get("/admin/tickets/{$ticket->id}")->assertSee('نیاز به بررسی مدیر');

        // گزارش: Reza یک پاسخ با ۵ ساعت تأخیر
        $this->withSession(['admin_id' => $boss->id])->get('/admin/ticket-report?days=7')
            ->assertOk()->assertSee('Reza')->assertSee('5 ساعت')->assertSee('سوال دوم');

        // پاسخ مدیر ارجاع را رسیدگی‌شده می‌کند
        $this->withSession(['admin_id' => $boss->id])->post("/admin/tickets/{$ticket->id}/reply", ['message' => 'حل شد']);
        $this->assertFalse($ticket->refresh()->isReferredPending());

        // کارشناس غیرفعال بیرون می‌رود
        $this->withSession(['admin_id' => $boss->id])->patch("/admin/supporters/{$sup->id}", ['is_active' => 0]);
        $this->withSession(['admin_id' => $sup->id])->get('/ticket')->assertRedirect(route('support.login'));
    }

    public function test_duration_format(): void
    {
        $this->assertSame('45 دقیقه', AdminSupportController::duration(45));
        $this->assertSame('1 ساعت و 15 دقیقه', AdminSupportController::duration(75));
        $this->assertSame('1 روز و 1 ساعت', AdminSupportController::duration(1500));
    }
}
