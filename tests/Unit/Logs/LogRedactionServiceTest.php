<?php

declare(strict_types=1);

use Fkrzski\LaravelMcpOps\Enums\Logs\MaskEnum;
use Fkrzski\LaravelMcpOps\Services\Logs\LogRedactionService;

mutates(LogRedactionService::class);

/**
 * @param  array<string, string>  $customMasks
 */
function logRedaction(array $customMasks = [], MaskEnum ...$off): LogRedactionService
{
    return new LogRedactionService(array_values(array_filter(MaskEnum::cases(), static fn (MaskEnum $mask): bool => ! in_array($mask, $off, true))), $customMasks);
}

it('masks secrets and personal data', function (string $text, string $redacted): void {
    expect(logRedaction()->redact($text))->toBe($redacted);
})->with([
    'an API key' => ['GET https://api.example.com/v2/users?key=ABCDEF0123456789&ids=1', 'GET https://api.example.com/v2/users?key=[secret]&ids=1'],
    'a token' => ['GET /callback?token=abc.def', 'GET /callback?token=[secret]'],
    'an access token' => ['GET /me?page=1&access_token=xyz', 'GET /me?page=1&access_token=[secret]'],
    'an Authorization header' => ['{"Authorization":"Bot MTIz.abc"}', '{"Authorization":"Bot [secret]"}'],
    'a bearer header' => ['Authorization: Bearer eyJ0.eyJ1.sig', 'Authorization: Bearer [secret]'],
    'a bearer token on its own' => ['sent with Bearer abc123==', 'sent with Bearer [secret]'],
    'a Discord webhook' => ['POST https://discord.com/api/webhooks/123456/AbC-dEf_9 failed', 'POST https://discord.com/api/webhooks/[secret] failed'],
    'an IPv4 address ending a sentence' => ['Too many attempts from 203.0.113.7.', 'Too many attempts from [ip].'],
    'an IPv6 address' => ['client 2001:db8::1 refused', 'client [ip] refused'],
    'an e-mail address' => ['Mail to jane.doe+news@example.com bounced', 'Mail to [email] bounced'],
    'the user ID Laravel adds to an exception' => ['{"userId":42,"exception":"x"}', '{"userId":"[user]","exception":"x"}'],
    'a user ID in quotes' => ['{"userId": "9f2c","exception":"x"}', '{"userId":"[user]","exception":"x"}'],
    'values bound into a query' => ["SQL: insert into `users` (`name`, `age`) values ('Some Nick', 42))", "SQL: insert into `users` (`name`, `age`) values ('?', 42))"],
    'a bound value with an escaped quote' => ["SQL: select * from `users` where `name` = 'O\\'Brien'", "SQL: select * from `users` where `name` = '?'"],
]);

it('leaves text without secrets or personal data alone', function (string $text): void {
    expect(logRedaction()->redact($text))->toBe($text);
})->with([
    'times' => '[2026-11-05 12:00:01] production.ERROR: retried at 12:00:01',
    'static calls that read as hex' => 'DB::table() Facade::__callStatic() Bad::method() Add::x()',
    'quotes outside a query' => "Undefined array key 'name'",
    'query parameters named like a secret' => '/posts?page=2&keyword=foo&monkey=1',
]);

it('leaves the data of a mask turned off alone', function (MaskEnum $mask, string $text): void {
    expect(logRedaction([], $mask)->redact($text))->toBe($text);
})->with([
    'secrets' => [MaskEnum::Secrets, 'GET /callback?token=abc.def'],
    'e-mail addresses' => [MaskEnum::Emails, 'Mail to jane@example.com bounced'],
    'user IDs' => [MaskEnum::UserIds, '{"userId":42}'],
    'IPv4 addresses' => [MaskEnum::IpAddresses, 'Too many attempts from 203.0.113.7'],
    'IPv6 addresses' => [MaskEnum::IpAddresses, 'client 2001:db8::1 refused'],
    'SQL values' => [MaskEnum::SqlValues, "SQL: select * from `users` where `name` = 'Some Nick'"],
]);

it('masks the patterns of the application before the built-in ones', function (): void {
    $redaction = logRedaction(['~(order )\d+~' => '$1[order]', '~jane@example\.com~' => '[customer]']);

    expect($redaction->redact('order 1234 for jane@example.com, mailed john@example.com'))->toBe('order [order] for [customer], mailed [email]');
});

it('returns nothing of a text a mask fails on rather than the text unmasked', function (): void {
    expect(logRedaction(['~order-\d+~u' => '[order]'])->redact("Refund of order-42 to jane@example.com \xff"))->toBeEmpty();
});

it('masks the quoted arguments of a call in a stack frame', function (string $frame, string $redacted): void {
    expect(logRedaction()->redactFrame($frame))->toBe($redacted);
})->with([
    'after the location' => ["#3 /app/app/Http/Controllers/FooController.php(15): App\\Foo->call('Some Nick', 2, 'x')", "#3 /app/app/Http/Controllers/FooController.php(15): App\\Foo->call('…', 2, '…')"],
    'of an internal function' => ["#4 [internal function]: App\\Foo->call('Some Nick')", "#4 [internal function]: App\\Foo->call('…')"],
    'not quotes in the location' => ["#5 /app/it's/Foo.php(15): App\\Foo->call()", "#5 /app/it's/Foo.php(15): App\\Foo->call()"],
]);

it('leaves the arguments of a call alone with the mask turned off', function (): void {
    $frame = "#3 /app/app/Foo.php(15): App\\Foo->call('Some Nick')";

    expect(logRedaction([], MaskEnum::CallArguments)->redactFrame($frame))->toBe($frame);
});

it('names the masks it applies and counts the ones of the application', function (): void {
    expect(logRedaction(['~a~' => 'b', '~c~' => 'd'], MaskEnum::Emails, MaskEnum::SqlValues)->maskMeta())
        ->toBe(['masks' => ['secrets', 'ip_addresses', 'user_ids', 'call_arguments'], 'customMasks' => 2]);
});

it('tells whether a mask applies', function (): void {
    $redaction = logRedaction([], MaskEnum::Emails);

    expect($redaction->applies(MaskEnum::Secrets))->toBeTrue()
        ->and($redaction->applies(MaskEnum::Emails))->toBeFalse();
});

it('masks the key of a model a job is tagged with', function (string $tag, string $redacted): void {
    expect(logRedaction()->redactTag($tag))->toBe($redacted);
})->with([
    'an integer key' => ['App\\Models\\User:42', 'App\\Models\\User:[key]'],
    'a UUID key' => ['App\\Models\\Order:9b2f0c3e-1d4a-4f6b-8c7d-2e5f6a7b8c9d', 'App\\Models\\Order:[key]'],
    'a key with a colon' => ['Domain\\Billing\\Invoice:2026:17', 'Domain\\Billing\\Invoice:[key]'],
    'a key of other text' => ['App\\Models\\Customer:jane@example.com', 'App\\Models\\Customer:[key]'],
]);

it('masks a tag of the application as any text', function (string $tag, string $redacted): void {
    expect(logRedaction(['~steam:\d+~' => 'steam:[steam-id]'])->redactTag($tag))->toBe($redacted);
})->with([
    'a plain tag' => ['reports', 'reports'],
    'a name and value without a class' => ['queue:mails', 'queue:mails'],
    'a class without a key' => ['App\\Models\\User', 'App\\Models\\User'],
    'personal data' => ['mail:jane@example.com', 'mail:[email]'],
    'a custom mask' => ['steam:76561198000000001', 'steam:[steam-id]'],
]);

it('leaves the key of a model tag alone with the user_ids mask off', function (): void {
    expect(logRedaction([], MaskEnum::UserIds)->redactTag('App\\Models\\User:42'))->toBe('App\\Models\\User:42');
});
