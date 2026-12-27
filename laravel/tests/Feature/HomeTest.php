<?php

use App\Models\Decision;
use App\Models\Settings;

it('shows the bot and anonymous delivery times without publishing listing or user data', function () {
    $this->withoutVite();
    Settings::current()->fill(['bot_username' => 'sample_bot'])->save();
    $decision = Decision::factory()->create(['sent_at' => now()]);
    $decision->listing->update(['description' => 'private text', 'address' => 'private street']);
    $this->get('/')->assertOk()->assertSee('https://t.me/sample_bot')
        ->assertSee('Останні надсилання')->assertDontSee('private text')->assertDontSee('private street')
        ->assertDontSee($decision->listing->url);
});

it('does not offer a broken link without a configured bot', function () {
    $this->withoutVite()->get('/')->assertOk()->assertSee('Бот тимчасово недоступний')->assertDontSee('https://t.me/');
});
