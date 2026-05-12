<?php

namespace Lab404\Impersonate\Services;

use Exception;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Contracts\Auth\UserProvider;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Lab404\Impersonate\Events\LeaveImpersonation;
use Lab404\Impersonate\Events\TakeImpersonation;
use Lab404\Impersonate\Exceptions\InvalidUserProvider;
use Lab404\Impersonate\Exceptions\MissingUserProvider;

class ImpersonateManager
{
    const REMEMBER_PREFIX = 'remember_web';

    /** @var Application $app */
    private $app;

    public function __construct(Application $app)
    {
        $this->app = $app;
    }

    /**
     * @param int $id
     * @return \Illuminate\Contracts\Auth\Authenticatable
     * @throws MissingUserProvider
     * @throws InvalidUserProvider
     * @throws ModelNotFoundException
     */
    public function findUserById($id, $guardName = null)
    {
        if (empty($guardName)) {
            $guardName = $this->app['config']->get('auth.default.guard', 'web');
        }

        $providerName = $this->app['config']->get("auth.guards.$guardName.provider");

        if (empty($providerName)) {
            throw new MissingUserProvider($guardName);
        }

        try {
            /** @var UserProvider $userProvider */
            $userProvider = $this->app['auth']->createUserProvider($providerName);
        } catch (\InvalidArgumentException $e) {
            throw new InvalidUserProvider($guardName);
        }

        if (!($modelInstance = $userProvider->retrieveById($id))) {
            $model = $this->app['config']->get("auth.providers.$providerName.model");

            throw (new ModelNotFoundException())->setModel(
                $model,
                $id
            );
        }

        return $modelInstance;
    }

    public function isImpersonating(): bool
    {
        return session()->has($this->getSessionKey());
    }

    /**
     * @return  int|null
     */
    public function getImpersonatorId()
    {
        return session($this->getSessionKey(), null);
    }

    /**
     * @return \Illuminate\Contracts\Auth\Authenticatable
     */
    public function getImpersonator()
    {
        $id = session($this->getSessionKey(), null);

        return is_null($id) ? null : $this->findUserById($id, $this->getImpersonatorGuardName());
    }

    /**
     * @return string|null
     */
    public function getImpersonatorGuardName()
    {
        return session($this->getSessionGuard(), null);
    }

    /**
     * @return string|null
     */
    public function getImpersonatorGuardUsingName()
    {
        return session($this->getSessionGuardUsing(), null);
    }

    /**
     * @param \Illuminate\Contracts\Auth\Authenticatable $from
     * @param \Illuminate\Contracts\Auth\Authenticatable $to
     * @param string|null                         $guardName
     * @return bool
     */
    public function take($from, $to, $guardName = null)
    {
        $this->saveAuthCookieInSession();

        try {
            $currentGuard = $this->getCurrentAuthGuardName();
            $this->addAuthToStack($from, $guardName ?? $currentGuard);
            $this->impersonate($from, $to, $guardName);

        } catch (\Exception $e) {
            unset($e);
            return false;
        }

        $this->app['events']->dispatch(new TakeImpersonation($from, $to));

        return true;
    }

    protected function impersonate($from, $to, $guardName = null)
    {
        $currentGuard = $this->getCurrentAuthGuardName();
        $guardName ??= $currentGuard;
        session()->put($this->getSessionKey(), $from->getAuthIdentifier());
        session()->put($this->getSessionGuard(), $currentGuard);
        session()->put($this->getSessionGuardUsing(), $guardName);

        $this->app['auth']->guard($currentGuard)->quietLogout();
        $this->app['auth']->guard($guardName)->quietLogin($to);
    }

    public function leave(): bool
    {
        try {
            $guard = $this->getCurrentAuthGuardName() ?? $this->getDefaultSessionGuard();
            $impersonated = $this->app['auth']->guard($this->getImpersonatorGuardUsingName())->user();

            $impersonator_id = $this->popGuardAuthStack($guard);
            $next_id = $this->peekGuardAuthStack($guard);

            if ($impersonator_id !== null) {
                $impersonator = $this->findUserById($impersonator_id, $this->getImpersonatorGuardName());
            } else {
                $impersonator = $this->findUserById($this->getImpersonatorId(), $this->getImpersonatorGuardName());
            }

            if ($next_id !== null) {
                $next = $this->findUserById($next_id, $this->getImpersonatorGuardName());
                $this->impersonate($next, $impersonator, $guard);

            }

            $this->app['auth']->guard($this->getCurrentAuthGuardName())->quietLogout();
            $this->app['auth']->guard($this->getImpersonatorGuardName())->quietLogin($impersonator);

            $this->extractAuthCookieFromSession();
            if ($next_id === null) {
                $this->clear();
            }

        } catch (\Exception $e) {
            unset($e);
            return false;
        }

        $this->app['events']->dispatch(new LeaveImpersonation($impersonator, $impersonated));

        return true;
    }

    public function clear()
    {
        session()->forget($this->getSessionKey());
        session()->forget($this->getSessionGuard());
        session()->forget($this->getSessionGuardUsing());
    }

    /**
     * The depth level of the impersonation session
     * @return int
     */
    public function depth(?string $guardName = null): int
    {
        $guardName ??= $this->getImpersonatorGuardName();
        $stack = $this->stack($guardName);
        return count($stack);
    }

    public function stack(?string $guardName = null): array
    {
        $guardName ??= head($this->getCurrentAuthGuardName() ?? [$this->getDefaultSessionGuard()]);
        $stack = session($this->getSessionAuthStackForGuard($guardName));
        if (!is_array($stack)) {
            //stack isn't valid, initialize a new stack
            $stack = [];
            session()->put($this->getSessionAuthStackForGuard($guardName), $stack);
        }
        return $stack;
    }

    public function getSessionKey(): string
    {
        return config('laravel-impersonate.session_key');
    }

    public function getSessionGuard(): string
    {
        return config('laravel-impersonate.session_guard');
    }

    public function getSessionGuardUsing(): string
    {
        return config('laravel-impersonate.session_guard_using');
    }

    public function getDefaultSessionGuard(): string
    {
        return config('laravel-impersonate.default_impersonator_guard');
    }

    public function getSessionAuthStack(): string
    {
        return config('laravel-impersonate.session_auth_stack', 'session_auth_stack');
    }

    protected function getSessionAuthStackForGuard(string $guardName): string
    {
        return str($this->getSessionAuthStack())->finish('.')->append($guardName)->toString();
    }

    public function getTakeRedirectTo(): string
    {
        try {
            $uri = route(config('laravel-impersonate.take_redirect_to'));
        } catch (\InvalidArgumentException $e) {
            $uri = config('laravel-impersonate.take_redirect_to');
        }

        return $uri;
    }

    public function getLeaveRedirectTo(): string
    {
        $routeName = config('laravel-impersonate.leave_redirect_to');

        if (session()->has('laravel-impersonate:leave_redirect_to')) {
            $routeName = session('laravel-impersonate:leave_redirect_to');
            session()->forget('laravel-impersonate:leave_redirect_to');
        }

        try {
            $uri = route($routeName);
        } catch (\InvalidArgumentException $e) {
            $uri = $routeName;
        }

        return $uri;
    }

    /**
     * @return string|null
     */
    public function getCurrentAuthGuardName()
    {
        $guards = array_keys(config('auth.guards'));

        foreach ($guards as $guard) {
            if ($this->app['auth']->guard($guard)->check()) {
                return $guard;
            }
        }

        return null;
    }

    protected function saveAuthCookieInSession(): void
    {
        $cookie = $this->findByKeyInArray($this->app['request']->cookies->all(), static::REMEMBER_PREFIX);
        $key = $cookie->keys()->first();
        $val = $cookie->values()->first();

        if (!$key || !$val) {
            return;
        }

        session()->put(static::REMEMBER_PREFIX, [
            $key,
            $val,
        ]);
    }

    protected function extractAuthCookieFromSession(): void
    {
        if (!$session = $this->findByKeyInArray(session()->all(), static::REMEMBER_PREFIX)->first()) {
            return;
        }

        $this->app['cookie']->queue($session[0], $session[1]);
        session()->forget($session);
    }

    /**
     * @param array  $values
     * @param string $search
     * @return \Illuminate\Support\Collection
     */
    protected function findByKeyInArray(array $values, string $search)
    {
        return collect($values ?? session()->all())
            ->filter(function ($val, $key) use ($search) {
                return strpos($key, $search) !== false;
            });
    }

    protected function hasRememberCookie(): bool
    {
        $cookie = $this->findByKeyInArray($this->app['request']->cookies->all(), static::REMEMBER_PREFIX);
        $key = $cookie->keys()->first();
        $val = $cookie->values()->first();

        return $key && $val;
    }

    /**
     * @param \Illuminate\Contracts\Auth\Authenticatable $auth
     * @param string|null                         $guardName
     * @return bool
     */
    protected function addAuthToStack($auth, $guardName): bool
    {
        $guardName ??= head($this->getCurrentAuthGuardName() ?? [$this->getDefaultSessionGuard()]);
        $stack = $this->stack($guardName);

        $exists = in_array($auth->getAuthIdentifier(), $stack, true);
        if ($exists) {
            return false;
        }

        $stack[] = $auth->getAuthIdentifier();

        $this->persistGuardAuthStack($guardName, $stack);
        return true;
    }

    protected function popGuardAuthStack(string $guardName): ?string
    {
        $stack = $this->stack($guardName);
        if (empty($stack)) {
            return null;
        }

        $authIdentifier = array_pop($stack);
        $this->persistGuardAuthStack($guardName, $stack);
        return $authIdentifier;
    }

    protected function peekGuardAuthStack(string $guardName): ?string
    {
        $stack = $this->stack($guardName);
        return empty($stack) ? null : end($stack);
    }

    protected function persistGuardAuthStack(string $guardName, array $stack): void
    {
        session()->put(
            $this->getSessionAuthStackForGuard($guardName),
            $stack
        );
    }

}
