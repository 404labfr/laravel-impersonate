<?php

namespace Lab404\Tests;

use Lab404\Tests\Stubs\Models\User;

class ImpersonateControllerTest extends TestCase
{
    /** @test */
    public function it_can_take_impersonating_when_authenticated_only_on_the_requested_guard()
    {
        $admin = User::find(1);
        $target = User::find(2);

        // The admin is only authenticated on the "admin" guard, not the
        // default "web" guard. The take route is requested with that same
        // "admin" guard, so it should be allowed through.
        $this->actingAs($admin, 'admin');

        $response = $this->get(route('impersonate', [
            'id' => $target->getAuthIdentifier(),
            'guardName' => 'admin',
        ]));

        $response->assertRedirect();
        $this->assertTrue($this->app['session']->has('impersonated_by'));
        $this->assertEquals('admin@test.rocks', $this->app['session']->get('impersonated_by'));
        $this->assertEquals('admin', $this->app['session']->get('impersonator_guard'));
    }
}
