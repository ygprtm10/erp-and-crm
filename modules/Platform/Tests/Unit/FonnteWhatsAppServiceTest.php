<?php

declare(strict_types=1);

namespace Modules\Platform\Tests\Unit;

use App\Models\Company;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Modules\Platform\Enums\WhatsAppEventType;
use Modules\Platform\Enums\WhatsAppLogStatus;
use Modules\Platform\Jobs\SendWhatsAppNotificationJob;
use Modules\Platform\Models\CompanySetting;
use Modules\Platform\Services\FonnteWhatsAppService;
use Tests\TestCase;

/**
 * Unit tests verifying FonnteWhatsAppService normalization, safe skipping, delivery status, and queuing.
 */
class FonnteWhatsAppServiceTest extends TestCase
{
    use RefreshDatabase;

    private FonnteWhatsAppService $service;

    /**
     * Resolve FonnteWhatsAppService before each test.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->service = app(FonnteWhatsAppService::class);
    }

    /**
     * Ensure Indonesian phone numbers are normalized cleanly to 628... format.
     */
    public function test_normalizes_indonesian_phone_numbers(): void
    {
        $this->assertSame('628123456789', $this->service->normalizePhoneNumber('0812-3456-789'));
        $this->assertSame('628139990001', $this->service->normalizePhoneNumber('+62 813-999-0001'));
        $this->assertSame('62856111222', $this->service->normalizePhoneNumber('856 111 222'));
        $this->assertSame('62811223344', $this->service->normalizePhoneNumber('62811223344'));
        $this->assertSame('', $this->service->normalizePhoneNumber('   ---  '));
    }

    /**
     * Ensure sendNow skips safely when token or phone is empty and logs sent/failed accurately with Http::fake().
     */
    public function test_send_now_skips_without_token_and_records_sent_or_failed_responses(): void
    {
        Http::fake([
            'https://api.fonnte.com/send' => Http::sequence()
                ->push(['status' => true, 'detail' => 'success! message in queue'], 200)
                ->push(['status' => false, 'reason' => 'invalid token'], 200)
                ->push(['message' => 'Gateway error'], 500),
        ]);

        $companyWithoutToken = Company::factory()->create();
        CompanySetting::query()->withoutGlobalScope('company')->create([
            'company_id' => $companyWithoutToken->getKey(),
            'fonnte_token' => null,
        ]);

        /** Act 1: Missing token records skipped status without throwing or calling HTTP. */
        $skippedLog = $this->service->sendNow(
            company: $companyWithoutToken,
            recipientPhone: '0812-0000-1111',
            message: 'Test message',
            eventType: WhatsAppEventType::ManualTest,
        );

        $this->assertSame(WhatsAppLogStatus::Skipped, $skippedLog->status);
        $this->assertSame('6281200001111', $skippedLog->recipient_phone);
        Http::assertNothingSent();

        /** Arrange company with encrypted Fonnte token. */
        $companyWithToken = Company::factory()->create();
        CompanySetting::query()->withoutGlobalScope('company')->create([
            'company_id' => $companyWithToken->getKey(),
            'fonnte_token' => 'fonnte-secret-token-123',
        ]);

        /** Act 2: Successful Fonnte response marks log as sent. */

        $sentLog = $this->service->sendNow(
            company: $companyWithToken,
            recipientPhone: '0812-3456-789',
            message: 'Halo sukses',
            eventType: WhatsAppEventType::ManualTest,
        );

        $this->assertSame(WhatsAppLogStatus::Sent, $sentLog->status);
        $this->assertNotNull($sentLog->sent_at);
        $this->assertSame('628123456789', $sentLog->recipient_phone);

        Http::assertSent(static function (HttpClientRequest $request): bool {
            return $request->url() === 'https://api.fonnte.com/send'
                && $request->hasHeader('Authorization', 'fonnte-secret-token-123')
                && $request['target'] === '628123456789'
                && $request['message'] === 'Halo sukses';
        });

        /** Act 3: Fonnte JSON status=false marks log as failed. */
        $rejectedLog = $this->service->sendNow(
            company: $companyWithToken,
            recipientPhone: '08123456789',
            message: 'Halo ditolak',
            eventType: WhatsAppEventType::ManualTest,
        );

        $this->assertSame(WhatsAppLogStatus::Failed, $rejectedLog->status);
        $this->assertSame('invalid token', $rejectedLog->error_message);

        /** Act 4: HTTP 500 marks log as failed without throwing exception. */
        $serverErrorLog = $this->service->sendNow(
            company: $companyWithToken,
            recipientPhone: '08123456789',
            message: 'Halo 500',
            eventType: WhatsAppEventType::ManualTest,
        );

        $this->assertSame(WhatsAppLogStatus::Failed, $serverErrorLog->status);
        $this->assertSame('Gateway error', (string) $serverErrorLog->error_message);
    }

    /**
     * Ensure queueMessage creates a queued audit log and dispatches SendWhatsAppNotificationJob.
     */
    public function test_queue_message_creates_queued_log_and_dispatches_job(): void
    {
        Queue::fake();

        $company = Company::factory()->create();
        CompanySetting::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'fonnte_token' => 'fonnte-queue-token',
        ]);

        $log = $this->service->queueMessage(
            company: $company,
            recipientPhone: '0819-2222-3333',
            message: 'Queued receipt',
            eventType: WhatsAppEventType::OrderPaid,
            referenceType: 'App\\Dummy',
            referenceId: 42,
        );

        $this->assertSame(WhatsAppLogStatus::Queued, $log->status);
        $this->assertSame('6281922223333', $log->recipient_phone);

        Queue::assertPushed(SendWhatsAppNotificationJob::class, static function (SendWhatsAppNotificationJob $job) use ($log): bool {
            return $job->notificationLogId === $log->getKey();
        });
    }
}

