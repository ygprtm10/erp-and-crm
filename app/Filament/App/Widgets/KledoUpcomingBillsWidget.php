<?php

declare(strict_types=1);

namespace App\Filament\App\Widgets;

use App\Models\Company;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Widgets\Widget;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Modules\Platform\Enums\CompanyPermission;
use Modules\Transaction\Enums\OrderStatus;
use Modules\Transaction\Enums\PaymentStatus;
use Modules\Transaction\Enums\PaymentTransactionStatus;
use Modules\Transaction\Enums\PurchaseBillStatus;
use Modules\Transaction\Filament\Resources\OrderResource;
use Modules\Transaction\Filament\Resources\PurchaseBillResource;
use Modules\Transaction\Models\Order;
use Modules\Transaction\Models\PurchaseBill;

/**
 * Actionable Kledo-style dashboard list of upcoming and overdue sales receivables and supplier payables.
 */
class KledoUpcomingBillsWidget extends Widget
{
    private const MONEY_SCALE = 4;

    private const MAX_ITEMS = 8;

    protected static ?int $sort = 3;

    protected static ?bool $isLazyLoaded = false;

    protected int|string|array $columnSpan = 'full';

    /**
     * @var view-string
     */
    protected string $view = 'filament.app.widgets.kledo-upcoming-bills-widget';

    /**
     * Restrict upcoming receivables/payables table strictly to roles with ViewFinancialDashboard permission.
     */
    public static function canView(): bool
    {
        $tenant = Filament::getTenant();
        $user = Auth::user();

        return $tenant instanceof Company
            && $user instanceof User
            && $user->hasCompanyPermission($tenant, CompanyPermission::ViewFinancialDashboard);
    }

    /**
     * Prepare pre-formatted upcoming and overdue AR/AP items for Zero-PHP Blade rendering.
     *
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Company) {
            return [
                'items' => [],
                'overdueCount' => 0,
            ];
        }

        $today = Carbon::now()->startOfDay();
        $entries = [];

        $orders = Order::query()
            ->withoutGlobalScope('company')
            ->with([
                'contact',
                'payments' => static fn ($q) => $q->where('status', PaymentTransactionStatus::Paid->value),
            ])
            ->where('company_id', $tenant->getKey())
            ->where('order_status', '!=', OrderStatus::Cancelled->value)
            ->whereIn('payment_status', [PaymentStatus::Unpaid->value, PaymentStatus::Partial->value])
            ->orderByRaw('CASE WHEN due_date IS NULL THEN 1 ELSE 0 END, due_date ASC')
            ->limit(15)
            ->get();

        foreach ($orders as $order) {
            $paid = '0.0000';
            foreach ($order->payments as $payment) {
                $paid = bcadd($paid, (string) $payment->amount, self::MONEY_SCALE);
            }

            $settled = bcadd($paid, (string) ($order->returned_credit_amount ?? '0.0000'), self::MONEY_SCALE);
            $remaining = bcsub((string) $order->grand_total, $settled, self::MONEY_SCALE);
            if (bccomp($remaining, '0.0000', self::MONEY_SCALE) <= 0) {
                continue;
            }

            $dueDate = ($order->due_date ?? $order->created_at)?->copy()->startOfDay() ?? $today;
            $daysDiff = (int) $today->diffInDays($dueDate, false);
            $isOverdue = $daysDiff < 0;

            $entries[] = [
                'sort_date' => $dueDate->toDateString(),
                'type_label' => 'Piutang',
                'type_color' => 'info',
                'document_number' => $order->order_number,
                'contact_name' => $order->contact?->name ?? 'Pelanggan Umum',
                'due_date_label' => $dueDate->format('d M Y'),
                'status_label' => $this->formatDueStatusLabel($daysDiff),
                'status_color' => $isOverdue ? 'danger' : ($daysDiff <= 3 ? 'warning' : 'gray'),
                'is_overdue' => $isOverdue,
                'formatted_amount' => $this->formatRupiah($remaining),
                'url' => OrderResource::getUrl('view', ['record' => $order, 'tenant' => $tenant]),
            ];
        }

        $bills = PurchaseBill::query()
            ->withoutGlobalScope('company')
            ->with('contact')
            ->where('company_id', $tenant->getKey())
            ->whereIn('status', [PurchaseBillStatus::Unpaid->value, PurchaseBillStatus::Partial->value])
            ->orderBy('due_date')
            ->limit(15)
            ->get();

        foreach ($bills as $bill) {
            $remaining = $bill->remainingAmount();
            if (bccomp($remaining, '0.0000', self::MONEY_SCALE) <= 0) {
                continue;
            }

            $dueDate = ($bill->due_date ?? $bill->bill_date)?->copy()->startOfDay() ?? $today;
            $daysDiff = (int) $today->diffInDays($dueDate, false);
            $isOverdue = $daysDiff < 0;

            $entries[] = [
                'sort_date' => $dueDate->toDateString(),
                'type_label' => 'Utang',
                'type_color' => 'warning',
                'document_number' => $bill->bill_number,
                'contact_name' => $bill->contact?->name ?? 'Supplier',
                'due_date_label' => $dueDate->format('d M Y'),
                'status_label' => $this->formatDueStatusLabel($daysDiff),
                'status_color' => $isOverdue ? 'danger' : ($daysDiff <= 3 ? 'warning' : 'gray'),
                'is_overdue' => $isOverdue,
                'formatted_amount' => $this->formatRupiah($remaining),
                'url' => PurchaseBillResource::getUrl('view', ['record' => $bill, 'tenant' => $tenant]),
            ];
        }

        usort($entries, static fn (array $a, array $b): int => strcmp($a['sort_date'], $b['sort_date']));

        $overdueCount = count(array_filter($entries, static fn (array $entry): bool => $entry['is_overdue']));

        return [
            'items' => array_slice($entries, 0, self::MAX_ITEMS),
            'overdueCount' => $overdueCount,
        ];
    }

    /**
     * Format a human-readable Indonesian due status label based on signed day offset from today.
     */
    private function formatDueStatusLabel(int $daysDiff): string
    {
        if ($daysDiff < 0) {
            return 'Terlambat '.abs($daysDiff).' hari';
        }

        if ($daysDiff === 0) {
            return 'Jatuh tempo hari ini';
        }

        return 'Dalam '.$daysDiff.' hari';
    }

    /**
     * Format a bcmath decimal string into Indonesian Rupiah display text.
     */
    private function formatRupiah(string $amount): string
    {
        return 'Rp '.number_format((float) $amount, 0, ',', '.');
    }
}
