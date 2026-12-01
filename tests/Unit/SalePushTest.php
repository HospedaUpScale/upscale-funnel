<?php

namespace Tests\Unit;

use App\Support\SalePush;
use Tests\TestCase;

class SalePushTest extends TestCase
{
    public function testEligibilityFollowsCurrentWorkspaceRoles(): void
    {
        $client = ['workspace_id' => 4, 'workspace_type' => 'merchant', 'membership_role' => 'merchant_admin'];
        $partner = ['workspace_id' => 2, 'workspace_type' => 'partner_whitelabel', 'membership_role' => 'partner_admin'];
        $master = ['workspace_id' => 1, 'workspace_type' => 'super_admin', 'membership_role' => 'super_admin'];
        $this->assertTrue(SalePush::eligible([$client], 4, [2], true));
        $this->assertFalse(SalePush::eligible([$client], 5, [2], true));
        $this->assertTrue(SalePush::eligible([$partner], 5, [2], true));
        $this->assertFalse(SalePush::eligible([$partner], 5, [3], true));
        $this->assertTrue(SalePush::eligible([$master], 5, [], true));
        $this->assertFalse(SalePush::eligible([], 5, [], true));
    }

    public function testPushEndpointsAreRestrictedToBrowserPushProviders(): void
    {
        $this->assertTrue(SalePush::allowedEndpoint('https://fcm.googleapis.com/fcm/send/example'));
        $this->assertTrue(SalePush::allowedEndpoint('https://web.push.apple.com/example'));
        $this->assertFalse(SalePush::allowedEndpoint('https://fcm.googleapis.com.example.org/example'));
        $this->assertFalse(SalePush::allowedEndpoint('https://fcm.googleapis.com@127.0.0.1/example'));
        $this->assertFalse(SalePush::allowedEndpoint('https://fcm.googleapis.com:444/example'));
        $this->assertFalse(SalePush::allowedEndpoint('http://fcm.googleapis.com/example'));
    }
}
