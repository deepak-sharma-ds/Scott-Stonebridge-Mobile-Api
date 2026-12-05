<?php

namespace Tests\Unit;

use App\Enums\NeedsReviewReason;
use PHPUnit\Framework\TestCase;

class NeedsReviewReasonTest extends TestCase
{
    public function test_the_catalogue_has_the_nine_agreed_causes(): void
    {
        $this->assertCount(9, NeedsReviewReason::cases());
    }

    public function test_every_reason_has_a_message_and_a_next_step(): void
    {
        foreach (NeedsReviewReason::cases() as $reason) {
            $this->assertNotSame('', $reason->message(), $reason->name.' has no message');
            $this->assertNotSame('', $reason->nextStep(), $reason->name.' has no next step');
        }
    }

    public function test_messages_name_the_campaign_key_when_given(): void
    {
        $this->assertStringContainsString('"spring"', NeedsReviewReason::CampaignKeyUnknown->message(['key' => 'spring']));
        $this->assertStringContainsString('"spring"', NeedsReviewReason::CampaignInactive->message(['key' => 'spring']));
        $this->assertStringContainsString('"spring"', NeedsReviewReason::ProductNotLinked->message(['key' => 'spring']));
    }

    public function test_repeat_purchase_names_the_earlier_order_and_unit(): void
    {
        $message = NeedsReviewReason::RepeatPurchase->message(['order' => 9001, 'unit' => 2]);

        $this->assertStringContainsString('order #9001', $message);
        $this->assertStringContainsString('unit 2', $message);
    }

    public function test_missing_context_never_breaks_a_message(): void
    {
        foreach (NeedsReviewReason::cases() as $reason) {
            $this->assertIsString($reason->message());
        }
    }
}
