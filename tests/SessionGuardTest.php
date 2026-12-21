<?php

namespace Lab404\Tests;

use Lab404\Impersonate\Guard\SessionGuard;

class SessionGuardTest extends TestCase
{
    /**
     * @param \Illuminate\Foundation\Application $app
     * @return void
     */
    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('auth.timebox_duration', 0);
        $app['config']->set('hashing.rehash_on_login', false);
        $app['config']->set('auth.guards.admin.remember', 60);
    }

    /** @test */
    public function it_registers_the_impersonate_session_guard()
    {
        $this->assertInstanceOf(SessionGuard::class, $this->app['auth']->guard('web'));
    }

    /** @test */
    public function it_passes_the_configured_timebox_duration_to_the_guard()
    {
        $this->assertGuardProperty('timeboxDuration', 0);

        $start = microtime(true);

        $this->assertFalse($this->app['auth']->guard('web')->attempt([
            'email' => 'missing@test.rocks',
            'password' => 'password',
        ]));

        $this->assertLessThan(0.1, microtime(true) - $start);
    }

    /** @test */
    public function it_passes_the_configured_rehash_on_login_to_the_guard()
    {
        $this->assertGuardProperty('rehashOnLogin', false);
    }

    /** @test */
    public function it_passes_the_application_key_to_the_guard()
    {
        $this->assertGuardProperty('hashKey', $this->app['config']->get('app.key'));
    }

    /** @test */
    public function it_sets_the_configured_remember_duration_on_the_guard()
    {
        $guard = $this->app['auth']->guard('admin');

        if (! method_exists($guard, 'setRememberDuration')) {
            $this->markTestSkipped('This Laravel version does not support a custom remember duration.');
        }

        $method = new \ReflectionMethod($guard, 'getRememberDuration');
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }

        $this->assertSame(60, $method->invoke($guard));
    }

    /**
     * @param string $property
     * @param mixed $expected
     * @return void
     */
    protected function assertGuardProperty($property, $expected)
    {
        $guard = $this->app['auth']->guard('web');

        if (! property_exists($guard, $property)) {
            $this->markTestSkipped("This Laravel version's session guard has no {$property}.");
        }

        $reflection = new \ReflectionProperty($guard, $property);
        if (PHP_VERSION_ID < 80100) {
            $reflection->setAccessible(true);
        }

        $this->assertSame($expected, $reflection->getValue($guard));
    }
}
