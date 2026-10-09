<?php

use App\Applications\EnvFile;
use App\Domains\DnsCheck;
use Dotenv\Parser\Parser;

it('sets variables in place and appends new ones', function () {
    expect(EnvFile::set("APP_NAME=a\nAPP_KEY=***\n", ['APP_NAME' => 'b', 'MAIL_HOST' => 'smtp']))->toBe("APP_NAME=b\nAPP_KEY=***\nMAIL_HOST=smtp\n")
        ->and(EnvFile::set('', ['A' => '1']))->toBe("A=1\n");
});

it('quotes a typed value so that Laravel reads it back unchanged', function (string $value) {
    $entries = (new Parser)->parse('A='.EnvFile::quote($value)."\n");
    expect($entries[0]->getValue()->get()->getChars())->toBe($value);
})->with([
    'plain' => 'smtp.example.com', 'empty' => '', 'spaces' => 'My Shop', 'hash' => 'pa#ss word', 'dollar' => 'a$b ${HOME}',
    'single quote' => "it's here", 'everything' => 'it\'s "q" \\ $X', 'leading space' => ' x', 'equals' => 'a=b c',
]);

it('lists the variables of an .env and removes one', function () {
    $env = "# comment\nAPP_NAME=Shop\nAPP_KEY=***\n\nMAIL_HOST=smtp\n";
    expect(EnvFile::variables($env))->toBe([
        ['key' => 'APP_NAME', 'value' => 'Shop', 'masked' => false], ['key' => 'APP_KEY', 'value' => '***', 'masked' => true],
        ['key' => 'MAIL_HOST', 'value' => 'smtp', 'masked' => false],
    ])->and(EnvFile::remove($env, 'MAIL_HOST'))->toBe("# comment\nAPP_NAME=Shop\nAPP_KEY=***\n\n")
        ->and(EnvFile::remove("A=1\n", 'A'))->toBe('');
});

it('accepts only blank lines, comments and KEY=VALUE, and never drops APP_KEY', function () {
    expect(EnvFile::problem("# c\n\nAPP_KEY=***\nA_1=x y\n", ['APP_KEY']))->toBeNull()
        ->and(EnvFile::problem("APP_KEY=***\nexport A=1\n", ['APP_KEY']))->toContain('Line 2')
        ->and(EnvFile::problem("lower=1\n", []))->toContain('Line 1')
        ->and(EnvFile::problem("APP_NAME=x\n", ['APP_KEY']))->toContain('APP_KEY')
        ->and(EnvFile::problem("APP_NAME=x\n", []))->toBeNull();
});

it('parses creation-time assignments and refuses APP_KEY and masked values', function () {
    expect(EnvFile::parseAssignments("A=1\n# c\n\nB=two words"))->toBe([['A' => '1', 'B' => 'two words'], null])
        ->and(EnvFile::parseAssignments('APP_KEY=x')[1])->toContain('generated')
        ->and(EnvFile::parseAssignments('A=***')[1])->toContain('reserved')
        ->and(EnvFile::parseAssignments('a=1')[1])->toContain('line 1');
});

it('tells where a hostname points', function () {
    $dns = new DnsCheck(fn (string $h): array => match ($h) {
        'here.example.com' => ['198.51.100.7', '203.0.113.10'],
        'cf.example.com' => ['172.67.1.2', '104.21.3.4'],
        'away.example.com' => ['198.51.100.7'],
        default => [],
    });
    expect($dns->check('here.example.com', '203.0.113.10')['status'])->toBe('ok')
        ->and($dns->check('cf.example.com', '203.0.113.10')['status'])->toBe('cloudflare')
        ->and($dns->check('away.example.com', '203.0.113.10')['status'])->toBe('elsewhere')
        ->and($dns->check('none.example.com', '203.0.113.10'))->toBe(['status' => 'missing', 'addresses' => []])
        ->and($dns->check('away.example.com', '')['status'])->toBe('unchecked');
});

it('names the DNS record relative to its zone', function () {
    expect(DnsCheck::record('example.com'))->toBe(['name' => '@', 'zone' => 'example.com'])
        ->and(DnsCheck::record('www.example.com'))->toBe(['name' => 'www', 'zone' => 'example.com'])
        ->and(DnsCheck::record('api.example.com')['name'])->toBe('api')
        ->and(DnsCheck::record('shop.example.co.uk'))->toBe(['name' => 'shop', 'zone' => 'example.co.uk'])
        ->and(DnsCheck::record('example.co.uk')['name'])->toBe('@');
});
