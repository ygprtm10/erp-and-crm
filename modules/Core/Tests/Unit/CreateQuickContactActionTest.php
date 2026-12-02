<?php

declare(strict_types=1);

namespace Modules\Core\Tests\Unit;

use App\Models\Company;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Modules\Core\Actions\CreateQuickContactAction;
use Modules\Core\Models\Contact;
use Tests\TestCase;

/**
 * Unit tests verifying tenant-bound quick contact creation and validation in CreateQuickContactAction.
 */
class CreateQuickContactActionTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Ensure CreateQuickContactAction creates a unique tenant-scoped contact and maps notes to address cleanly.
     */
    public function test_creates_tenant_scoped_quick_contact_with_unique_code(): void
    {
        $companyA = Company::factory()->create(['slug' => 'quick-contact-a']);
        $companyB = Company::factory()->create(['slug' => 'quick-contact-b']);

        $action = app(CreateQuickContactAction::class);

        $contact = $action->execute($companyA, [
            'company_id' => $companyB->getKey(),
            'name' => '  Siti Penghuni  ',
            'phone' => '08123456789',
            'email' => 'siti@example.com',
            'notes' => 'Kamar A-05',
            'is_member' => true,
        ]);

        $this->assertInstanceOf(Contact::class, $contact);
        $this->assertSame((int) $companyA->getKey(), (int) $contact->company_id);
        $this->assertNotSame((int) $companyB->getKey(), (int) $contact->company_id);
        $this->assertStringStartsWith('CUST-', $contact->code);
        $this->assertSame('Siti Penghuni', $contact->name);
        $this->assertSame('08123456789', $contact->phone);
        $this->assertSame('siti@example.com', $contact->email);
        $this->assertSame('Kamar A-05', $contact->address);
        $this->assertTrue($contact->is_customer);
        $this->assertTrue($contact->is_member);
    }

    /**
     * Ensure CreateQuickContactAction rejects blank contact names.
     */
    public function test_rejects_blank_contact_name(): void
    {
        $company = Company::factory()->create();

        $this->expectException(InvalidArgumentException::class);

        app(CreateQuickContactAction::class)->execute($company, [
            'name' => '   ',
            'phone' => '08123456789',
        ]);
    }
}
