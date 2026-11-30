<?php

declare(strict_types=1);

namespace Modules\Platform\Listeners;

use App\Models\Company;
use Modules\Hris\Events\PayrollPaid;
use Modules\Hris\Models\PayrollRun;
use Modules\Hris\Models\Payslip;
use Modules\Platform\Enums\WhatsAppEventType;
use Modules\Platform\Services\FonnteWhatsAppService;

/**
 * Queues monthly payslip WhatsApp summaries for employees once a payroll run is paid.
 */
class SendPayrollPaidWhatsAppListener
{
    /**
     * Inject FonnteWhatsAppService for token validation, idempotency, and queued delivery.
     */
    public function __construct(
        private readonly FonnteWhatsAppService $whatsAppService,
    ) {}

    /**
     * Handle the PayrollPaid event and queue individual payslip messages idempotently.
     */
    public function handle(PayrollPaid $event): void
    {
        $payrollRun = PayrollRun::query()
            ->withoutGlobalScope('company')
            ->with('company')
            ->find($event->payrollRun->getKey());

        if (! $payrollRun instanceof PayrollRun || ! $payrollRun->company instanceof Company) {
            return;
        }

        if (! $this->whatsAppService->hasFonnteToken($payrollRun->company)) {
            return;
        }

        $payslips = Payslip::query()
            ->withoutGlobalScope('company')
            ->where('payroll_run_id', $payrollRun->getKey())
            ->with(['employee' => static fn ($query) => $query->withoutGlobalScope('company')])
            ->get();

        $periodLabel = str_pad((string) $payrollRun->period_month, 2, '0', STR_PAD_LEFT).'/'.$payrollRun->period_year;

        foreach ($payslips as $payslip) {
            $employee = $payslip->employee;
            $phone = trim((string) ($employee?->phone ?? ''));

            if ($employee === null || $phone === '') {
                continue;
            }

            if ($this->whatsAppService->hasExistingLog(
                companyId: (int) $payrollRun->company_id,
                eventType: WhatsAppEventType::PayrollPaid,
                referenceType: Payslip::class,
                referenceId: (int) $payslip->getKey(),
            )) {
                continue;
            }

            $formattedNet = 'Rp '.number_format((float) $payslip->net_salary, 0, ',', '.');
            $message = implode("\n", [
                "Halo {$employee->full_name}, slip gaji periode *{$periodLabel}* dari *{$payrollRun->company->name}* telah dibayarkan.",
                "Take Home Pay (Gaji Bersih): *{$formattedNet}*",
                "No. Referensi Payroll: {$payrollRun->payroll_number}",
            ]);

            $this->whatsAppService->queueMessage(
                company: $payrollRun->company,
                recipientPhone: $phone,
                message: $message,
                eventType: WhatsAppEventType::PayrollPaid,
                referenceType: Payslip::class,
                referenceId: (int) $payslip->getKey(),
            );
        }
    }
}

