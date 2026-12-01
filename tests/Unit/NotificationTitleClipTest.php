<?php

namespace Tests\Unit;

use App\Models\Notification;
use PHPUnit\Framework\TestCase;

class NotificationTitleClipTest extends TestCase
{
    public function test_a_long_title_is_clipped_to_fit_the_column(): void
    {
        $n = new Notification(['title' => str_repeat('a', 400)]);
        $this->assertLessThanOrEqual(255, mb_strlen($n->title));
        $this->assertSame('short', (new Notification(['title' => 'short']))->title);
    }
}
