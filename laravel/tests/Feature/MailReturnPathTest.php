<?php

use App\Mail\LoginCodeMail;
use Illuminate\Mail\SentMessage;
use Illuminate\Support\Facades\Mail;

/** The array mailer keeps the letter exactly as a mail server would get it */
function sentLetter(): SentMessage
{
    return Mail::mailer('array')->to('admin@example.com')->send(new LoginCodeMail('123456'));
}

it('sends refusals to the return address when there is one', function () {
    config(['mail.return_path.address' => 'returns@example.com', 'mail.from.address' => 'noreply@example.com']);
    Mail::purge('array');

    $letter = sentLetter();

    expect($letter->getEnvelope()->getSender()->getAddress())->toBe('returns@example.com')
        ->and($letter->getOriginalMessage()->getFrom()[0]->getAddress())->toBe('noreply@example.com');
});

it('sends refusals to the sender otherwise', function () {
    config(['mail.return_path.address' => null, 'mail.from.address' => 'noreply@example.com']);
    Mail::purge('array');

    expect(sentLetter()->getEnvelope()->getSender()->getAddress())->toBe('noreply@example.com');
});

it('takes the return address from the environment, an empty one does not count', function (string $value, ?string $address) {
    $_SERVER['MAIL_RETURN_PATH'] = $value;

    try {
        $config = require config_path('mail.php');
    } finally {
        unset($_SERVER['MAIL_RETURN_PATH']);
    }

    expect($config['return_path']['address'])->toBe($address);
})->with([['returns@example.com', 'returns@example.com'], ['', null]]);
