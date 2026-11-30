<?php

namespace Tests\Unit;

use App\Models\Review;
use App\Services\Reviews\BusinessProfileReviews;
use PHPUnit\Framework\TestCase;

class ReviewReplyTargetTest extends TestCase
{
    public function test_a_moved_listing_has_its_current_location_as_the_fallback(): void
    {
        $review = (new Review)->forceFill(['remote_name' => 'accounts/1/locations/730/reviews/K',
            'location_name' => 'accounts/1/locations/784', 'review_key' => 'K']);
        $this->assertSame('accounts/1/locations/784/reviews/K', BusinessProfileReviews::replyTarget($review));

        $bare = (new Review)->forceFill(['remote_name' => 'accounts/1/locations/730/reviews/K', 'location_name' => 'locations/784', 'review_key' => 'K']);
        $this->assertSame('accounts/1/locations/730/reviews/K', BusinessProfileReviews::replyTarget($bare));
    }
}
