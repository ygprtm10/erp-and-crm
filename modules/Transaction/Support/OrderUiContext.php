<?php

declare(strict_types=1);

namespace Modules\Transaction\Support;

use App\Models\Company;
use Illuminate\Database\Eloquent\Builder;
use Modules\Core\Enums\ProductType;
use Modules\Platform\Enums\BusinessType;
use Modules\Transaction\Enums\OrderChannel;
use Modules\Transaction\Enums\OrderStatus;
use Modules\Transaction\Models\Order;
use Modules\Transaction\Models\OrderItem;

/**
 * Resolves context-aware UI visibility, navigation labels, and filter options for unified orders.
 */
class OrderUiContext
{
    /**
     * Determine whether the tenant has the POS module active.
     */
    public static function canUsePos(Company $company): bool
    {
        return $company->hasActiveModule('pos');
    }

    /**
     * Determine whether the tenant has the Laundry module active.
     */
    public static function canUseLaundry(Company $company): bool
    {
        return $company->hasActiveModule('laundry');
    }

    /**
     * Determine whether the tenant has the QR Order module active.
     */
    public static function canUseQrOrder(Company $company): bool
    {
        return $company->hasActiveModule('qr_order');
    }

    /**
     * Determine whether the tenant has the Web & Catalog module active.
     */
    public static function canUseWeb(Company $company): bool
    {
        return $company->hasActiveModule('web');
    }

    /**
     * Determine whether operational work stage tracking should be visible (read-only or mutable) for the given company and order.
     */
    public static function canTrackWorkStages(Company $company, Order $order): bool
    {
        return self::canViewWorkStagesHistory($company, $order);
    }

    /**
     * Determine whether work stage mutation actions (create/update stages) are permitted inside OrderResource.
     *
     * Laundry production stages are managed exclusively in Operasional Laundry, while non-laundry service orders
     * (e.g. Prima Service) remain mutable inside OrderResource.
     */
    public static function canMutateWorkStagesInOrderResource(Company $company, Order $order): bool
    {
        return match ($order->channel) {
            OrderChannel::Pos, OrderChannel::QrOrder, OrderChannel::Laundry => false,
            OrderChannel::Invoice, OrderChannel::Web => self::hasExistingStages($order) || self::hasServiceLineItem($order),
            default => false,
        };
    }

    /**
     * Determine whether read-only work stage history should be displayed on ViewOrder for the given company and order.
     */
    public static function canViewWorkStagesHistory(Company $company, Order $order): bool
    {
        return match ($order->channel) {
            OrderChannel::Pos, OrderChannel::QrOrder => false,
            OrderChannel::Laundry => self::canUseLaundry($company),
            OrderChannel::Invoice, OrderChannel::Web => self::hasExistingStages($order) || self::hasServiceLineItem($order),
            default => false,
        };
    }

    /**
     * Return order channel options relevant to the tenant's active modules.
     *
     * @return array<string, string>
     */
    public static function getAllowedChannels(Company $company): array
    {
        $channels = [
            OrderChannel::Invoice->value => self::formatChannelLabel(OrderChannel::Invoice),
        ];

        if (self::canUsePos($company)) {
            $channels[OrderChannel::Pos->value] = self::formatChannelLabel(OrderChannel::Pos);
        }

        if (self::canUseLaundry($company)) {
            $channels[OrderChannel::Laundry->value] = self::formatChannelLabel(OrderChannel::Laundry);
        }

        if (self::canUseQrOrder($company)) {
            $channels[OrderChannel::QrOrder->value] = self::formatChannelLabel(OrderChannel::QrOrder);
        }

        if (self::canUseWeb($company)) {
            $channels[OrderChannel::Web->value] = self::formatChannelLabel(OrderChannel::Web);
        }

        return $channels;
    }

    /**
     * Return order status options tailored to the tenant's active operational modules.
     *
     * @return array<string, string>
     */
    public static function getAllowedOrderStatuses(Company $company): array
    {
        $statuses = [
            OrderStatus::Pending->value => self::formatOrderStatusLabel(OrderStatus::Pending),
        ];

        $hasLaundry = self::canUseLaundry($company);
        $hasQrOrder = self::canUseQrOrder($company);
        $hasServiceProfile = self::hasServiceProfile($company);

        if ($hasLaundry || $hasServiceProfile) {
            $statuses[OrderStatus::Processing->value] = self::formatOrderStatusLabel(OrderStatus::Processing);
        }

        if ($hasLaundry || $hasQrOrder || $hasServiceProfile) {
            $statuses[OrderStatus::Cooking->value] = self::formatOrderStatusLabel(OrderStatus::Cooking);
        }

        if ($hasLaundry || $hasQrOrder) {
            $statuses[OrderStatus::Served->value] = self::formatOrderStatusLabel(OrderStatus::Served);
        }

        $statuses[OrderStatus::Completed->value] = self::formatOrderStatusLabel(OrderStatus::Completed);
        $statuses[OrderStatus::Cancelled->value] = self::formatOrderStatusLabel(OrderStatus::Cancelled);

        return $statuses;
    }

    /**
     * Resolve the adaptive transaction sidebar navigation group for the given tenant profile.
     */
    public static function getTransactionNavigationGroup(Company $company): string
    {
        return self::canUsePos($company) ? 'Transaksi & POS' : 'Transaksi & Tagihan';
    }

    /**
     * Resolve the adaptive sidebar navigation label for the given tenant profile.
     */
    public static function getNavigationLabel(Company $company): string
    {
        if (self::canUsePos($company) && ! self::canUseLaundry($company) && ! self::canUseQrOrder($company)) {
            return 'Riwayat Penjualan';
        }

        if (! self::canUsePos($company) && ! self::canUseLaundry($company) && ! self::canUseQrOrder($company)) {
            return 'Tagihan & Transaksi';
        }

        return 'Pesanan & Transaksi';
    }

    /**
     * Return all order channel options as a fallback when no tenant context is active.
     *
     * @return array<string, string>
     */
    public static function defaultChannelOptions(): array
    {
        $options = [];

        foreach (OrderChannel::cases() as $channel) {
            $options[$channel->value] = self::formatChannelLabel($channel);
        }

        return $options;
    }

    /**
     * Return all order status options as a fallback when no tenant context is active.
     *
     * @return array<string, string>
     */
    public static function defaultOrderStatusOptions(): array
    {
        $options = [];

        foreach (OrderStatus::cases() as $status) {
            $options[$status->value] = self::formatOrderStatusLabel($status);
        }

        return $options;
    }

    /**
     * Format an OrderChannel enum case into a concise display label.
     */
    public static function formatChannelLabel(OrderChannel $channel): string
    {
        return match ($channel) {
            OrderChannel::Pos => 'POS',
            OrderChannel::QrOrder => 'QR Order',
            OrderChannel::Web => 'Web',
            OrderChannel::Invoice => 'Invoice',
            OrderChannel::Membership => 'Membership',
            OrderChannel::Laundry => 'Laundry',
        };
    }

    /**
     * Format an OrderStatus enum case into a concise display label.
     */
    public static function formatOrderStatusLabel(OrderStatus $status): string
    {
        return ucfirst($status->value);
    }

    /**
     * Determine whether the order already has recorded workflow stages in trx_order_stages.
     */
    private static function hasExistingStages(Order $order): bool
    {
        if ($order->relationLoaded('stages')) {
            return $order->stages->isNotEmpty();
        }

        if (! $order->exists) {
            return false;
        }

        return $order->stages()
            ->withoutGlobalScope('company')
            ->exists();
    }

    /**
     * Determine whether any line item on the order references a service-type catalog product.
     */
    private static function hasServiceLineItem(Order $order): bool
    {
        if ($order->relationLoaded('items')) {
            $allProductsLoaded = true;

            /** @var OrderItem $item */
            foreach ($order->items as $item) {
                if (! $item->relationLoaded('variant') || ($item->variant !== null && ! $item->variant->relationLoaded('product'))) {
                    $allProductsLoaded = false;

                    continue;
                }

                if ($item->variant?->product?->type === ProductType::Service) {
                    return true;
                }
            }

            if ($allProductsLoaded || ! $order->exists) {
                return false;
            }
        }

        if (! $order->exists) {
            return false;
        }

        return $order->items()
            ->withoutGlobalScope('company')
            ->whereHas('variant.product', static function (Builder $query): void {
                $query->withoutGlobalScope('company')
                    ->where('type', ProductType::Service->value);
            })
            ->exists();
    }

    /**
     * Determine whether the company runs service workflows via business type or service products.
     */
    private static function hasServiceProfile(Company $company): bool
    {
        if ($company->business_type === BusinessType::Service) {
            return true;
        }

        if (! $company->exists) {
            return false;
        }

        return $company->products()
            ->withoutGlobalScope('company')
            ->where('type', ProductType::Service->value)
            ->exists();
    }
}

