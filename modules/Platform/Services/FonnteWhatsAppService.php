<?php

declare(strict_types=1);

namespace Modules\Platform\Services;

use Carbon\CarbonInterface;
use App\Models\Company;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Modules\Platform\Enums\WhatsAppEventType;
use Modules\Platform\Enums\WhatsAppLogStatus;
use Modules\Platform\Jobs\SendWhatsAppNotificationJob;
use Modules\Platform\Models\CompanySetting;
use Modules\Platform\Models\WhatsAppNotificationLog;
use Throwable;

/**
 * Normalizes Indonesian phone numbers, dispatches queued WhatsApp messages, and calls Fonnte API safely.
 */
class FonnteWhatsAppService
{
    private const FONNTE_SEND_ENDPOINT = 'https://api.fonnte.com/send';

    private const REQUEST_TIMEOUT_SECONDS = 10;

    /**
     * Strip formatting characters and normalize local Indonesian numbers (08... -> 628...).
     */
    public function normalizePhoneNumber(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', trim($phone)) ?? '';

        if ($digits === '') {
            return '';
        }

        if (str_starts_with($digits, '0')) {
            return '62'.substr($digits, 1);
        }

        if (str_starts_with($digits, '8')) {
            return '62'.$digits;
        }

        return $digits;
    }

    /**
     * Determine whether the given company has a non-empty encrypted Fonnte API token configured.
     */
    public function hasFonnteToken(Company $company): bool
    {
        $settings = CompanySetting::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->first();

        return trim((string) ($settings?->fonnte_token ?? '')) !== '';
    }

    /**
     * Check whether a queued or sent log already exists for a given company, event, and domain reference.
     */
    public function hasExistingLog(
        int $companyId,
        WhatsAppEventType $eventType,
        string $referenceType,
        int $referenceId,
        ?CarbonInterface $onDate = null,
    ): bool {
        return WhatsAppNotificationLog::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->where('event_type', $eventType->value)
            ->where('reference_type', $referenceType)
            ->where('reference_id', $referenceId)
            ->whereIn('status', [
                WhatsAppLogStatus::Queued->value,
                WhatsAppLogStatus::Sent->value,
            ])
            ->when(
                $onDate !== null,
                static fn ($query) => $query->whereDate('created_at', $onDate->toDateString()),
            )
            ->exists();
    }

    /**
     * Create an audit log and deliver the WhatsApp message synchronously without throwing exceptions.
     */
    public function sendNow(
        Company $company,
        string $recipientPhone,
        string $message,
        WhatsAppEventType $eventType,
        ?string $referenceType = null,
        ?int $referenceId = null,
    ): WhatsAppNotificationLog {
        $normalizedPhone = $this->normalizePhoneNumber($recipientPhone);

        $log = WhatsAppNotificationLog::query()
            ->withoutGlobalScope('company')
            ->create([
                'company_id' => $company->getKey(),
                'recipient_phone' => Str::limit($normalizedPhone !== '' ? $normalizedPhone : trim($recipientPhone), 30, ''),
                'event_type' => $eventType,
                'message_body' => $message,
                'reference_type' => $referenceType,
                'reference_id' => $referenceId,
                'status' => WhatsAppLogStatus::Queued,
            ]);

        return $this->deliverExistingLog($log);
    }

    /**
     * Create an audit log and dispatch a queued delivery job when Fonnte token and phone are available.
     */
    public function queueMessage(
        Company $company,
        string $recipientPhone,
        string $message,
        WhatsAppEventType $eventType,
        ?string $referenceType = null,
        ?int $referenceId = null,
    ): WhatsAppNotificationLog {
        $normalizedPhone = $this->normalizePhoneNumber($recipientPhone);
        $hasToken = $this->hasFonnteToken($company);

        if (! $hasToken || $normalizedPhone === '') {
            return WhatsAppNotificationLog::query()
                ->withoutGlobalScope('company')
                ->create([
                    'company_id' => $company->getKey(),
                    'recipient_phone' => Str::limit($normalizedPhone !== '' ? $normalizedPhone : trim($recipientPhone), 30, ''),
                    'event_type' => $eventType,
                    'message_body' => $message,
                    'reference_type' => $referenceType,
                    'reference_id' => $referenceId,
                    'status' => WhatsAppLogStatus::Skipped,
                    'error_message' => ! $hasToken
                        ? 'Fonnte API token is not configured.'
                        : 'Recipient phone number is empty or invalid.',
                ]);
        }

        $log = WhatsAppNotificationLog::query()
            ->withoutGlobalScope('company')
            ->create([
                'company_id' => $company->getKey(),
                'recipient_phone' => Str::limit($normalizedPhone, 30, ''),
                'event_type' => $eventType,
                'message_body' => $message,
                'reference_type' => $referenceType,
                'reference_id' => $referenceId,
                'status' => WhatsAppLogStatus::Queued,
            ]);

        SendWhatsAppNotificationJob::dispatch((int) $log->getKey());

        return $log;
    }

    /**
     * Execute Fonnte HTTP delivery for an existing queued or failed WhatsAppNotificationLog record.
     */
    public function deliverExistingLog(WhatsAppNotificationLog $log): WhatsAppNotificationLog
    {
        $settings = CompanySetting::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $log->company_id)
            ->first();

        $token = trim((string) ($settings?->fonnte_token ?? ''));
        $normalizedPhone = $this->normalizePhoneNumber((string) $log->recipient_phone);

        if ($token === '' || $normalizedPhone === '') {
            $log->update([
                'status' => WhatsAppLogStatus::Skipped,
                'error_message' => $token === ''
                    ? 'Fonnte API token is not configured.'
                    : 'Recipient phone number is empty or invalid.',
            ]);

            return $log->refresh();
        }

        try {
            $response = Http::withHeaders([
                'Authorization' => $token,
            ])
                ->asForm()
                ->acceptJson()
                ->timeout(self::REQUEST_TIMEOUT_SECONDS)
                ->post(self::FONNTE_SEND_ENDPOINT, [
                    'target' => $normalizedPhone,
                    'message' => $log->message_body,
                ]);

            $responseJson = $response->json();
            $storedResponse = is_array($responseJson)
                ? $responseJson
                : ['http_status' => $response->status(), 'raw_body' => Str::limit($response->body(), 500)];

            $providerAccepted = $response->successful()
                && (! is_array($responseJson) || ($responseJson['status'] ?? true) !== false);

            if ($providerAccepted) {
                $log->update([
                    'recipient_phone' => Str::limit($normalizedPhone, 30, ''),
                    'status' => WhatsAppLogStatus::Sent,
                    'provider_response' => $storedResponse,
                    'error_message' => null,
                    'sent_at' => now(),
                ]);

                return $log->refresh();
            }

            $reason = is_array($responseJson)
                ? (string) ($responseJson['reason'] ?? $responseJson['message'] ?? "Fonnte API returned HTTP {$response->status()}.")
                : "Fonnte API returned HTTP {$response->status()}.";

            $log->update([
                'recipient_phone' => Str::limit($normalizedPhone, 30, ''),
                'status' => WhatsAppLogStatus::Failed,
                'provider_response' => $storedResponse,
                'error_message' => Str::limit($reason, 255, ''),
            ]);

            return $log->refresh();
        } catch (Throwable $exception) {
            $log->update([
                'recipient_phone' => Str::limit($normalizedPhone, 30, ''),
                'status' => WhatsAppLogStatus::Failed,
                'error_message' => Str::limit($exception->getMessage(), 255, ''),
            ]);

            return $log->refresh();
        }
    }
}

