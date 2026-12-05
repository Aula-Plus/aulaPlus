<?php

use App\Models\School;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

it('keeps a separate counter per throttled route', function () {
    // Searching (120/min) must not eat into the judgment-preview limit
    // (5/min): before each route had its own prefix, both shared one counter
    // per user and the preview answered 429 after six searches.
    $school = School::factory()->create();
    Sanctum::actingAs(User::factory()->forSchool($school)->director()->create());

    for ($i = 0; $i < 6; $i++) {
        expect($this->postJson('/api/v1/search', ['term' => 'ana'])->status())->not->toBe(429);
    }

    expect($this->postJson('/api/v1/judgment-style-previews', [])->status())->not->toBe(429);
});

it('applies the configured global limit per user', function () {
    config(['limits.api_per_minute' => 3]);
    $school = School::factory()->create();
    Sanctum::actingAs(User::factory()->forSchool($school)->director()->create());

    for ($i = 0; $i < 3; $i++) {
        expect($this->getJson('/api/v1/onboarding')->status())->not->toBe(429);
    }

    $this->getJson('/api/v1/onboarding')->assertStatus(429);
});

it('defaults to 600 API requests per minute and 30 logins per minute per IP', function () {
    expect(config('limits.api_per_minute'))->toBe(600)
        ->and(config('auth.login_max_attempts'))->toBe(30);
});
