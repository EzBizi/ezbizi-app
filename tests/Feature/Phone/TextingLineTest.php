<?php

namespace Tests\Feature\Phone;

use App\Models\Lead;
use App\Models\PhoneConnection;
use App\Models\PhoneNumber;
use App\Support\Leads\LeadTexts;
use App\Support\Settings\SettingsResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

/** Jose 12-02: A-1's automatic texts go from its toll-free texting line; 2,885 went from Ana's, the oldest cleared line. */
class TextingLineTest extends TestCase
{
    use BuildsTenants;
    use RefreshDatabase;

    public function test_a_companys_texts_go_from_its_texting_line_never_the_first_staff_line(): void
    {
        $t = $this->provisionTenant('A1-Group');
        $this->inTenant($t['org'], function () use ($t) {
            $connection = PhoneConnection::factory()->create(['scope_type' => PhoneConnection::SCOPE_ORGANIZATION, 'scope_id' => $t['org']->id]);
            $line = fn (string $e164, string $label) => PhoneNumber::factory()->create(['connection_id' => $connection->id, 'label' => $label,
                'scope_type' => PhoneNumber::SCOPE_COMPANY, 'scope_id' => $t['company']->id, 'e164' => $e164, 'sms_outbound_allowed' => true]);
            $ana = $line('+12035557239', 'Ana');
            $line('+12035556270', 'Bar');
            $tollFree = $line('+18885553322', 'A-1 Toll-free (texting)');
            $lead = new Lead(['company_id' => $t['company']->id, 'franchise_id' => $t['franchise']->id]);
            $texts = app(LeadTexts::class);

            // Unset: the one cleared toll-free line, not Ana's.
            $this->assertSame($tollFree->id, $texts->line($lead)?->id);

            // Set: that line, whatever the toll-free rule would say.
            app(SettingsResolver::class)->set('phone.texting_line', $t['company'], '(203) 555-7239');
            app(SettingsResolver::class)->flush();
            $this->assertSame($ana->id, $texts->line($lead)?->id);

            // Unset with two toll-free lines: none, never a pick.
            app(SettingsResolver::class)->forget('phone.texting_line', $t['company']);
            app(SettingsResolver::class)->flush();
            $line('+18335550000', 'Second toll-free');
            $this->assertNull($texts->line($lead));
        });
    }
}
