<?php

// The hosting does not send people from http to https by itself

it('sends to https on the hosting, to the same page', function () {
    app()->detectEnvironment(fn () => 'production');

    $this->get('http://rent.test/admin/login?from=mail')
        ->assertStatus(301)
        ->assertRedirect('https://rent.test/admin/login?from=mail');
});

it('leaves https alone', function () {
    app()->detectEnvironment(fn () => 'production');

    $this->get('https://rent.test/up')->assertOk();
});

it('leaves http alone in development', function () {
    $this->get('http://localhost/up')->assertOk();
});
