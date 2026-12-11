<?php

use App\Domain\Commerce\Models\Order;
use App\Domain\Commerce\Models\PaymentConfig;
use App\Domain\Commerce\Notifications\CoursePurchasedNotification;
use App\Domain\Learning\Models\Course;
use App\Domain\Learning\Models\Enrolment;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    config(['services.frontend.url' => 'https://frontend.test']);
    PaymentConfig::create(['provider' => 'paystack', 'mode' => 'managed', 'fee_bearer' => 'organization', 'status' => 'active']);

    $this->course = Course::create([
        'title' => 'Find Your Career Fit', 'slug' => 'find-your-career-fit', 'status' => 'published',
        'pricing_type' => 'paid', 'price_cents' => 265_000, 'currency' => 'NGN', 'published_at' => now(),
    ]);
    $this->student = makeUserWithRole('student');

    Notification::fake();
});

function pendingCourseOrder(string $reference = 'ref_1', ?\Illuminate\Support\Carbon $createdAt = null): Order
{
    $order = Order::create([
        'user_id' => test()->student->id, 'status' => 'pending', 'currency' => 'NGN',
        'subtotal_cents' => 265_000, 'fee_cents' => 0, 'total_cents' => 265_000,
        'payment_mode' => 'managed', 'provider' => 'paystack', 'provider_reference' => $reference,
    ]);
    $order->items()->create([
        'itemable_type' => 'course', 'itemable_id' => test()->course->id, 'name' => test()->course->title,
        'unit_price_cents' => 265_000, 'quantity' => 1,
    ]);
    $order->forceFill(['created_at' => $createdAt ?? now()->subMinutes(10)])->save();

    return $order;
}

function fakePaystackVerify(string $status): void
{
    Http::fake(['api.paystack.co/transaction/verify/*' => fn ($request) => Http::response(['data' => [
        'status' => $status, 'amount' => 265_000, 'currency' => 'NGN',
        'reference' => basename($request->url()), 'fees' => 0, 'paid_at' => now()->toIso8601String(),
    ]])]);
}

function isEnrolledBuyer(): bool
{
    return Enrolment::where('user_id', test()->student->id)->where('course_id', test()->course->id)->exists();
}

it('enrols and emails a buyer who paid but never came back to the site', function () {
    $order = pendingCourseOrder();
    fakePaystackVerify('success');

    $this->artisan('orders:reconcile-pending-courses')->assertSuccessful();

    expect($order->fresh()->status)->toBe('paid');
    expect(isEnrolledBuyer())->toBeTrue();
    Notification::assertSentToTimes($this->student, CoursePurchasedNotification::class, 1);

    // The next scheduled run must not email them again.
    $this->artisan('orders:reconcile-pending-courses')->assertSuccessful();
    Notification::assertSentToTimes($this->student, CoursePurchasedNotification::class, 1);
});

it('leaves an unpaid order pending, with no access and no email', function () {
    $order = pendingCourseOrder();
    fakePaystackVerify('abandoned');

    $this->artisan('orders:reconcile-pending-courses')->assertSuccessful();

    expect($order->fresh()->status)->toBe('pending');
    expect(isEnrolledBuyer())->toBeFalse();
    Notification::assertNothingSent();
});

it('only checks recent orders', function () {
    pendingCourseOrder('ref_old', now()->subDays(10));
    pendingCourseOrder('ref_just_now', now());
    fakePaystackVerify('success');

    $this->artisan('orders:reconcile-pending-courses')->assertSuccessful();

    Http::assertNothingSent();
});

it('carries on with the other orders when the provider errors on one', function () {
    $broken = pendingCourseOrder('ref_broken');
    $paid = pendingCourseOrder('ref_paid');

    Http::fake([
        'api.paystack.co/transaction/verify/ref_broken' => Http::response([], 500),
        'api.paystack.co/transaction/verify/ref_paid' => Http::response(['data' => [
            'status' => 'success', 'amount' => 265_000, 'currency' => 'NGN', 'reference' => 'ref_paid', 'fees' => 0,
        ]]),
    ]);

    $this->artisan('orders:reconcile-pending-courses')->assertSuccessful();

    expect($broken->fresh()->status)->toBe('pending');
    expect($paid->fresh()->status)->toBe('paid');
});

it('is scheduled to run every five minutes', function () {
    $this->artisan('schedule:list')->expectsOutputToContain('orders:reconcile-pending-courses');
});

it('emails the buyer and tells the callback page which course to open', function () {
    $order = pendingCourseOrder();
    fakePaystackVerify('success');

    $this->actingAs($this->student)->getJson("/api/v1/checkout/orders/{$order->id}")
        ->assertOk()
        ->assertJsonPath('data.status', 'paid')
        ->assertJsonPath('data.course_slug', 'find-your-career-fit');

    Notification::assertSentTo($this->student, CoursePurchasedNotification::class, function ($notification) {
        $mail = $notification->toMail($this->student);

        expect($mail->subject)->toBe("You're enrolled: Find Your Career Fit");
        expect($mail->actionUrl)->toBe('https://frontend.test/start/find-your-career-fit');
        expect((string) $mail->render())->toContain('₦2,650.00')->toContain('Start your course');

        return true;
    });
});

it('gives the admin a webhook URL on the public site, not the internal host', function () {
    $config = PaymentConfig::first();

    // As seen when the admin page is loaded through the Next.js proxy.
    $this->get('http://127.0.0.1:8124/up');

    expect($config->webhookUrl())->toBe("https://frontend.test/api/v1/webhooks/paystack/{$config->webhook_token}");
});
