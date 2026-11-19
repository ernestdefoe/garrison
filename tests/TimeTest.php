<?php

namespace ErnestDefoe\Garrison\Tests;

use ErnestDefoe\Garrison\Game\RemoteImage;
use ErnestDefoe\Garrison\Support\Time;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class TimeTest extends TestCase
{
    #[Test]
    public function an_unreadable_or_empty_time_is_unknown_not_an_error()
    {
        $this->assertNull(Time::parse('not a time at all'));
        $this->assertNull(Time::parse(''));
        $this->assertNull(Time::parse(null));
        $this->assertSame(2026, Time::parse('2026-11-19T10:00:00Z')?->year);
    }

    #[Test]
    public function go_zero_time_from_an_agent_is_refused()
    {
        $this->assertNull(Time::fromAgent('0001-01-01T00:00:00Z'));
        $this->assertSame('2026-11-19', Time::fromAgent('2026-11-19T10:00:00Z')?->toDateString());
    }

    #[Test]
    public function a_vetted_address_is_handed_back_for_pinning()
    {
        $address = 'stale';
        $this->assertNull(RemoteImage::reject('http://93.184.216.34/logo.png', $address));
        $this->assertSame('93.184.216.34', $address);

        $this->assertSame('private_address', RemoteImage::reject('http://[::1]/logo.png', $address));
        $this->assertNull($address, 'Nothing to pin on a refusal');
    }
}
