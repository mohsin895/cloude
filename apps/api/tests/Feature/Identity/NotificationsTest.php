<?php

declare(strict_types=1);

// Real notification channels (no fake): security alerts are stored for the account page and mailed.
it('stores security notifications for the account page', function () {
    $user = $this->customer();
    config(['mail.default' => 'array']);
    $token = $this->signIn($user, $this->device());
    $this->signIn($user, $this->device('device-secondxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx'));

    $this->getJson(api('auth/notifications'), $this->bearer($token))->assertOk()
        ->assertJsonPath('data.0.type', 'new_device')->assertJsonPath('meta.unread', 2);
    $this->postJson(api('auth/notifications/read'), [], $this->bearer($token))->assertNoContent();
    $this->getJson(api('auth/notifications'), $this->bearer($token))->assertJsonPath('meta.unread', 0);
});
