<?php

namespace Tests\Feature;

use Symfony\Component\HttpFoundation\Cookie;
use Tests\TestCase;

class CorsAndProxyCookieTest extends TestCase
{
    public function test_session_and_xsrf_cookies_follow_trusted_proxy_scheme(): void
    {
        $this->assertNull(config('session.secure'));
        $sessionCookieName = (string) config('session.cookie');

        foreach (['127.0.0.1', '::1'] as $proxyIp) {
            $httpsResponse = $this->withServerVariables([
                'REMOTE_ADDR' => $proxyIp,
                'HTTP_HOST' => 'crm.popstarmember.com',
                'HTTP_X_FORWARDED_PROTO' => 'https',
            ])->getJson('/api/crm/csrf')->assertOk();

            $httpsCookies = collect($httpsResponse->headers->getCookies())->keyBy(fn (Cookie $cookie) => $cookie->getName());
            $this->assertTrue($httpsCookies->has($sessionCookieName));
            $this->assertTrue($httpsCookies->has('XSRF-TOKEN'));
            $this->assertTrue($httpsCookies[$sessionCookieName]->isSecure(), "Expected secure session cookie via {$proxyIp}");
            $this->assertTrue($httpsCookies['XSRF-TOKEN']->isSecure(), "Expected secure XSRF cookie via {$proxyIp}");

            $httpResponse = $this->withServerVariables([
                'REMOTE_ADDR' => $proxyIp,
                'HTTP_HOST' => 'popstar.localhost',
                'HTTP_X_FORWARDED_PROTO' => 'http',
            ])->getJson('/api/crm/csrf')->assertOk();

            $httpCookies = collect($httpResponse->headers->getCookies())->keyBy(fn (Cookie $cookie) => $cookie->getName());
            $this->assertFalse($httpCookies[$sessionCookieName]->isSecure(), "Expected non-secure session cookie on HTTP via {$proxyIp}");
            $this->assertFalse($httpCookies['XSRF-TOKEN']->isSecure(), "Expected non-secure XSRF cookie on HTTP via {$proxyIp}");
        }

        // Untrusted client IP must not be able to spoof X-Forwarded-Proto
        $spoofedResponse = $this->withServerVariables([
            'REMOTE_ADDR' => '203.0.113.10',
            'HTTP_HOST' => 'popstar.localhost',
            'HTTP_X_FORWARDED_PROTO' => 'https',
        ])->getJson('/api/crm/csrf')->assertOk();

        $spoofedCookies = collect($spoofedResponse->headers->getCookies())->keyBy(fn (Cookie $cookie) => $cookie->getName());
        $this->assertFalse($spoofedCookies[$sessionCookieName]->isSecure());
    }

    public function test_cors_restricts_origins_and_supports_credentials_without_wildcards(): void
    {
        $allowedOrigins = [
            'https://crm.popstarmember.com',
            'http://popstar.localhost',
            'https://popstar.localhost',
            'http://member.popstar.localhost',
            'https://member.popstar.localhost',
            'http://127.0.0.1',
            'http://127.0.0.1:8000',
            'http://localhost',
            'http://localhost:5173',
        ];

        foreach ($allowedOrigins as $origin) {
            $preflight = $this->withHeaders([
                'Origin' => $origin,
                'Access-Control-Request-Method' => 'POST',
                'Access-Control-Request-Headers' => 'Content-Type, X-CSRF-TOKEN',
            ])->options('/api/crm/login');

            $preflight->assertStatus(204)
                ->assertHeader('Access-Control-Allow-Origin', $origin)
                ->assertHeader('Access-Control-Allow-Credentials', 'true');

            $allowMethods = (string) $preflight->headers->get('Access-Control-Allow-Methods');
            $allowHeaders = (string) $preflight->headers->get('Access-Control-Allow-Headers');
            $this->assertNotSame('*', $allowMethods);
            $this->assertNotSame('*', $allowHeaders);
            $this->assertStringContainsString('POST', $allowMethods);
            $this->assertStringContainsString('x-csrf-token', strtolower($allowHeaders));

            $actual = $this->withHeaders(['Origin' => $origin])->getJson('/api/crm/csrf');
            $actual->assertOk()
                ->assertHeader('Access-Control-Allow-Origin', $origin)
                ->assertHeader('Access-Control-Allow-Credentials', 'true');
        }

        $disallowedOrigins = [
            'http://evil.example.com',
            'https://crm.popstarmember.com.evil.com',
            'http://localhost.evil.com',
            'http://127.0.0.1.evil.com',
        ];

        foreach ($disallowedOrigins as $origin) {
            $preflight = $this->withHeaders([
                'Origin' => $origin,
                'Access-Control-Request-Method' => 'POST',
            ])->options('/api/crm/login');
            $this->assertNull($preflight->headers->get('Access-Control-Allow-Origin'), "Unexpected CORS allow on preflight for {$origin}");

            $actual = $this->withHeaders(['Origin' => $origin])->getJson('/api/crm/csrf');
            $actual->assertOk();
            $this->assertNull($actual->headers->get('Access-Control-Allow-Origin'), "Unexpected CORS allow on GET for {$origin}");
        }
    }
}
