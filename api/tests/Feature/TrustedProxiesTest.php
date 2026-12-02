<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/**
 * Production sits behind an ALB inside the VPC (TRUSTED_PROXIES = VPC CIDR;
 * phpunit.xml sets 10.0.0.0/16). The client IP must be the one the balancer
 * forwards, or every rate limit keyed by IP becomes global.
 */
function viaBalancer(string $clientIp)
{
    return test()
        ->withServerVariables(['REMOTE_ADDR' => '10.0.1.5'])
        ->withHeaders(['X-Forwarded-For' => $clientIp, 'Referer' => config('app.url')]);
}

beforeEach(function () {
    Route::get('/_test/client-ip', fn (Request $request) => $request->ip());
});

it('takes the client ip forwarded by a proxy inside the vpc', function () {
    viaBalancer('203.0.113.7')->get('/_test/client-ip')->assertSeeText('203.0.113.7');
});

it('ignores a spoofed x-forwarded-for added by the client', function () {
    // The ALB appends the address it saw: "<spoofed>, <real>".
    viaBalancer('1.2.3.4, 203.0.113.7')->get('/_test/client-ip')->assertSeeText('203.0.113.7');
});

it('ignores forwarded headers from outside the vpc', function () {
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.1'])
        ->withHeader('X-Forwarded-For', '203.0.113.7')
        ->get('/_test/client-ip')
        ->assertSeeText('198.51.100.1');
});

it('throttles logins per client, not per balancer', function () {
    config(['auth.login_max_attempts' => 2]);
    $credentials = ['email' => 'nobody@escuela.test', 'password' => 'wrong'];

    viaBalancer('203.0.113.7')->postJson('/api/login', $credentials)->assertStatus(422);
    viaBalancer('203.0.113.7')->postJson('/api/login', $credentials)->assertStatus(422);
    viaBalancer('203.0.113.7')->postJson('/api/login', $credentials)->assertStatus(429);

    // Another teacher behind the same balancer is not blocked.
    viaBalancer('198.51.100.9')->postJson('/api/login', $credentials)->assertStatus(422);
});
