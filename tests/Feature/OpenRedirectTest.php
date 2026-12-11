<?php

use Illuminate\Support\Facades\Http;

// VAPT: open redirect through the HTTP Referer header (back() and failed validate() used it).

it('never redirects to the Referer header after a failed sign-in', function () {
    foreach (['https://evil.example/phish', '//evil.example', 'https:\\\\evil.example', 'javascript:alert(1)'] as $referer) {
        $response = $this->from('/login')->withHeader('Referer', $referer)->post('/login', []);

        expect($response->headers->get('Location'))->not->toContain('evil.example')->not->toContain('javascript:');
        $response->assertRedirect();
    }
});

it('redirects a failed form back to the page the server last showed, not to the Referer', function () {
    $this->get('/forgot-password')->assertOk();

    $response = $this->withHeader('Referer', 'https://evil.example/x')->post('/forgot-password', ['email' => 'not-an-email']);

    expect($response->headers->get('Location'))->toEndWith('/forgot-password');
});

it('falls back to the site root, never an outside host, when there is no previous page', function () {
    $response = $this->withHeader('Referer', 'https://evil.example/x')->post('/forgot-password', ['email' => 'not-an-email']);

    expect(parse_url($response->headers->get('Location'), PHP_URL_HOST))->not->toBe('evil.example');
});
