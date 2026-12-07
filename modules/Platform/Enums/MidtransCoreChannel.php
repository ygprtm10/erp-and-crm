<?php

declare(strict_types=1);

namespace Modules\Platform\Enums;

use Illuminate\Support\Str;

/**
 * Defines supported Midtrans payment channels across Snap Direct-to-Channel and Core API (QRIS, e-wallet, and bank Virtual Accounts).
 */
enum MidtransCoreChannel: string
{
    case Qris = 'qris';
    case Gopay = 'gopay';
    case ShopeePay = 'shopeepay';
    case MandiriVa = 'mandiri_va';
    case BcaVa = 'bca_va';
    case BniVa = 'bni_va';
    case BriVa = 'bri_va';
    case PermataVa = 'permata_va';
    case CimbVa = 'cimb_va';

    /**
     * Return all supported channel string values.
     *
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(
            static fn (self $channel): string => $channel->value,
            self::cases(),
        );
    }

    /**
     * Return a human-readable channel label.
     */
    public function label(): string
    {
        return match ($this) {
            self::Qris => 'QRIS',
            self::Gopay => 'GoPay',
            self::ShopeePay => 'ShopeePay',
            self::MandiriVa => 'Mandiri Bill / Virtual Account',
            self::BcaVa => 'BCA Virtual Account',
            self::BniVa => 'BNI Virtual Account',
            self::BriVa => 'BRI Virtual Account',
            self::PermataVa => 'Permata Virtual Account',
            self::CimbVa => 'CIMB Niaga Virtual Account',
        };
    }

    /**
     * Map this channel to its official Midtrans Snap enabled_payments identifier.
     */
    public function toSnapCode(): string
    {
        return match ($this) {
            self::Qris => 'other_qris',
            self::Gopay => 'gopay',
            self::ShopeePay => 'shopeepay',
            self::MandiriVa => 'echannel',
            self::BcaVa => 'bca_va',
            self::BniVa => 'bni_va',
            self::BriVa => 'bri_va',
            self::PermataVa => 'permata_va',
            self::CimbVa => 'cimb_va',
        };
    }

    /**
     * Build the Midtrans echannel bill information object required for Mandiri Virtual Account.
     *
     * @return array{bill_info1: string, bill_info2: string}
     */
    public function toEchannelPayload(string $orderNumber): array
    {
        return [
            'bill_info1' => 'Payment:',
            'bill_info2' => Str::limit($orderNumber, 30, ''),
        ];
    }

    /**
     * Build the Midtrans Core API (/v2/charge) payment-type specific payload fragment for this channel.
     *
     * @return array<string, mixed>
     */
    public function toCoreApiPayload(string $orderNumber): array
    {
        return match ($this) {
            self::Qris => [
                'payment_type' => 'qris',
                'qris' => ['acquirer' => 'gopay'],
            ],
            self::Gopay => [
                'payment_type' => 'gopay',
            ],
            self::ShopeePay => [
                'payment_type' => 'shopeepay',
            ],
            self::MandiriVa => [
                'payment_type' => 'echannel',
                'echannel' => $this->toEchannelPayload($orderNumber),
            ],
            self::BcaVa, self::BniVa, self::BriVa, self::PermataVa, self::CimbVa => [
                'payment_type' => 'bank_transfer',
                'bank_transfer' => ['bank' => $this->vaBankCode()],
            ],
        };
    }

    /**
     * Determine whether this channel represents a bank transfer Virtual Account.
     */
    public function isVirtualAccount(): bool
    {
        return ! in_array($this, [self::Qris, self::Gopay, self::ShopeePay], true);
    }

    /**
     * Return the Midtrans Core API bank code for Virtual Account charges, or null for QRIS/e-wallets.
     */
    public function vaBankCode(): ?string
    {
        return match ($this) {
            self::Qris, self::Gopay, self::ShopeePay => null,
            self::MandiriVa => 'mandiri',
            self::BcaVa => 'bca',
            self::BniVa => 'bni',
            self::BriVa => 'bri',
            self::PermataVa => 'permata',
            self::CimbVa => 'cimb',
        };
    }
}

