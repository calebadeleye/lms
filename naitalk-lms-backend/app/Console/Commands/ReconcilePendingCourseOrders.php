<?php

namespace App\Console\Commands;

use App\Domain\Commerce\Models\Order;
use App\Domain\Commerce\Models\PaymentConfig;
use App\Domain\Commerce\Services\CommissionService;
use App\Domain\Commerce\Services\OrderFulfillmentService;
use App\Domain\Commerce\Services\PaymentProviderFactory;
use Illuminate\Console\Command;

/**
 * The safety net for a buyer who pays and never comes back (closed browser,
 * lost network, in-app browser) when no webhook arrives either: asks the
 * payment provider about recent pending course orders and fulfils any that
 * were actually paid — which enrols them and emails the "start your course"
 * link. Scheduled every five minutes (routes/console.php).
 *
 * An unpaid order is left "pending" rather than failed, since the buyer can
 * still complete it; it simply ages out of the lookback window.
 */
class ReconcilePendingCourseOrders extends Command
{
    private const LOOKBACK_DAYS = 3;

    protected $signature = 'orders:reconcile-pending-courses';

    protected $description = 'Verify recent pending course orders with the payment provider and fulfil the paid ones';

    public function handle(
        PaymentProviderFactory $providers,
        CommissionService $commission,
        OrderFulfillmentService $fulfillment,
    ): int {
        $config = PaymentConfig::where('status', 'active')->first();

        if (! $config) {
            return self::SUCCESS;
        }

        $orders = Order::where('status', 'pending')
            ->where('provider', $config->provider)
            ->whereNotNull('provider_reference')
            ->whereHas('items', fn ($q) => $q->where('itemable_type', 'course'))
            // The minute's grace leaves the normal return-from-checkout path
            // to handle a payment that is only just completing.
            ->whereBetween('created_at', [now()->subDays(self::LOOKBACK_DAYS), now()->subMinute()])
            ->get();

        if ($orders->isEmpty()) {
            return self::SUCCESS;
        }

        $provider = $providers->forConfig($config);

        foreach ($orders as $order) {
            // One order the provider can't answer for must not stop the rest.
            try {
                if ($fulfillment->reconcileWithProvider($order, $config, $provider, $commission) === 'fulfilled') {
                    $this->info("Order {$order->id} was paid — fulfilled.");
                }
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return self::SUCCESS;
    }
}
