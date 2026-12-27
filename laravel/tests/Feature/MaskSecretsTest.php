<?php

use App\Services\Logging\MaskSecrets;
use Illuminate\Support\Facades\Log;

it('hides keys and leaves the rest', function (string $text, string $masked) {
    expect(MaskSecrets::in($text))->toBe($masked);
})->with([
    'the token of a bot in an address' => ['for https://api.telegram.org/bot123456789:AAF-abcdefghijklmnopqrstuvwxyz01234/getMe', 'for https://api.telegram.org/bot123456789:***/getMe'],
    'a key of OpenAI' => ['Incorrect API key: sk-proj-abcdefghijklmnop.', 'Incorrect API key: sk-***.'],
    'a header' => ['Authorization: Bearer abcdefghijklmnop', 'Authorization: Bearer ***'],
    'nothing to hide' => ['Listing 123456789 at 12:34:56, https://www.olx.ua/x-ID11Vwoo.html', 'Listing 123456789 at 12:34:56, https://www.olx.ua/x-ID11Vwoo.html'],
]);

it('masks the whole line, the exception too', function (string $channel) {
    $path = storage_path('framework/testing/'.bin2hex(random_bytes(4)).'.log');
    config(["logging.channels.{$channel}.path" => $path]);

    Log::channel($channel)->error('Failed', ['exception' => new RuntimeException('key sk-proj-abcdefghijklmnop')]);

    $file = glob(str_replace('.log', '*', $path))[0];
    $log = file_get_contents($file);
    unlink($file);
    expect($log)->toContain('Failed', 'key sk-***', 'MaskSecretsTest.php')->not->toContain('abcdefghijklmnop');
})->with(['single', 'daily']);
