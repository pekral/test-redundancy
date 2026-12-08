<?php

declare(strict_types = 1);

use Pekral\TestRedundancy\Fingerprint\ContractFingerprints;
use Pekral\TestRedundancy\Fingerprint\FingerprintCache;
use Pekral\TestRedundancy\Fingerprint\NonLiteralArguments;
use Pekral\TestRedundancy\Fingerprint\PestFingerprints;
use Pekral\TestRedundancy\Fingerprint\SharedDataset;
use Pekral\TestRedundancy\Fingerprint\TokenCollector;
use PhpParser\Node;
use PhpParser\Node\Expr\Eval_;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Include_;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;

/**
 * @return array<string, array<string, int>>
 */
function fingerprintsOf(string $code): array
{
    $file = (string) tempnam(sys_get_temp_dir(), 'fingerprint');
    file_put_contents($file, $code);
    $fingerprints = ContractFingerprints::analyse($file)->fingerprints;
    unlink($file);

    return $fingerprints;
}

it('collects every node that carries a contract', function (): void {
    $statements = new ParserFactory()->createForHostVersion()->parse(
        '<?php expect(abs(-5))->toBe(true); Foo::create(new Bar(), Baz::VALUE, null, 1.5, "text", $dynamic(), '
        . '$object->$method(), (new $class)(), $class::$method(), $class::CONSTANT, -$value);',
    );

    expect(array_keys(TokenCollector::collect($statements)))->toEqualCanonicalizing([
        'function:expect',
        'expect:function:abs/call:toBe',
        'function:abs',
        'function:$dynamic',
        'in:function:abs#0/value:-5',
        'read:function:abs',
        'in:expect:function:abs/call:toBe#0/value:true',
        'call:Foo::create',
        'new:Bar',
        'in:call:Foo::create#0/new:Bar',
        'in:call:Foo::create#0/non-literal',
        'in:call:Foo::create#1/const:Baz::VALUE',
        'in:call:Foo::create#2/value:null',
        'in:call:Foo::create#3/value:1.5',
        'in:call:Foo::create#4/value:\'text\'',
        'in:call:Foo::create#5/function:$dynamic',
        'in:call:Foo::create#5/non-literal',
        'in:call:Foo::create#6/non-literal',
        'in:call:Foo::create#7/non-literal',
        'in:call:Foo::create#8/non-literal',
        'in:call:Foo::create#9/non-literal',
        'in:call:Foo::create#10/non-literal',
        'in:call:Foo::create#10/operator:unaryminus',
        'in:call:Foo::create#10/operator:unaryminus#0/operand:variable:value',
    ])->and(TokenCollector::collect(nodes: null))->toBe([]);
});

it('collects the Pest negation as part of the call it negates', function (): void {
    $parser = new ParserFactory()->createForHostVersion();

    expect(array_keys(TokenCollector::collect($parser->parse('<?php expect($value)->not->toBeEmpty()->toBeArray();'))))->toEqualCanonicalizing([
        'function:expect',
        'in:function:expect#0/variable:value',
        'expect:variable:value/not:call:toBeEmpty',
        'expect:variable:value/call:toBeArray',
    ])->and(array_keys(TokenCollector::collect($parser->parse('<?php expect($value)->not()->toBeEmpty()->toBeArray();'))))->toEqualCanonicalizing([
        'function:expect',
        'in:function:expect#0/variable:value',
        'expect:variable:value/not:call:toBeEmpty',
        'expect:variable:value/call:toBeArray',
    ])->and(array_keys(TokenCollector::collect($parser->parse('<?php expect($value)->toBeEmpty();'))))->toEqualCanonicalizing([
        'function:expect',
        'in:function:expect#0/variable:value',
        'expect:variable:value/call:toBeEmpty',
    ]);
});

it('collects a Pest assertion written as a property like its call form', function (string $code, array $expected): void {
    $statements = new ParserFactory()->createForHostVersion()->parse('<?php ' . $code);

    expect(TokenCollector::collect($statements))->toEqual($expected);
})->with([
    'assertion' => [
        'expect($value)->toBeEmpty;',
        ['expect:variable:value/call:toBeEmpty' => 1, 'function:expect' => 1, 'in:function:expect#0/variable:value' => 1],
    ],
    'assertion after and' => ['\\expect($value)->and($other)->toBeTrue;', [
        'expect:variable:other/call:toBeTrue' => 1,
        'expect:variable:value/call:and' => 1,
        'function:expect' => 1,
        'in:expect:variable:value/call:and#0/variable:other' => 1,
        'in:function:expect#0/variable:value' => 1,
    ],
    ],
    'assertion on a higher-order property' => [
        'expect($user)->name->toBeString;',
        ['in:function:expect#0/variable:user' => 1, 'expect:variable:user/call:toBeString' => 1, 'function:expect' => 1],
    ],
    'assertion on each item' => [
        'expect($items)->each->toBeInt;',
        [
            'expect:variable:items/call:each' => 1,
            'expect:variable:items/call:toBeInt' => 1,
            'function:expect' => 1,
            'in:function:expect#0/variable:items' => 1,
        ],
    ],
    'negated assertion' => [
        'expect($value)->not->toBeEmpty;',
        ['in:function:expect#0/variable:value' => 1, 'expect:variable:value/not:call:toBeEmpty' => 1, 'function:expect' => 1],
    ],
]);

it('collects no property fetch that runs no Pest assertion', function (): void {
    $statements = new ParserFactory()->createForHostVersion()->parse(
        '<?php $user->name; $this->toBeEmpty; $users->each->toBeEmpty; $factory($value)->toBeEmpty; '
        . 'expect($user)->name->email; expect($user)->{$name};',
    );

    expect(TokenCollector::collect($statements))->toBe([
        'in:function:$factory#0/non-literal' => 1,
        'in:function:$factory#0/variable:value' => 1,
        'in:function:expect#0/variable:user' => 2,
        'function:$factory' => 1,
        'function:expect' => 2,
    ]);
});

it('collects the subject of an assertion in the assertion tokens', function (string $body, array $expected): void {
    $fingerprints = fingerprintsOf('<?php it(\'asserts\', function (): void { ' . $body . ' });');

    expect($fingerprints['it asserts'])->toEqual($expected);
})->with([
    'actual argument of a PHPUnit assertion' => ['self::assertSame(3, add(1, 2), \'sum\');', [
        'expect:function:add/call:self::assertSame' => 1,
        'function:add' => 1,
        'in:expect:function:add/call:self::assertSame#0/value:3' => 1,
        'in:expect:function:add/call:self::assertSame#2/value:\'sum\'' => 1,
        'in:function:add#0/value:1' => 1,
        'in:function:add#1/value:2' => 1,
        'read:function:add' => 1,
    ],
    ],
    'actual argument without a token' => ['self::assertSame(foo(), $rows[\'id\']);', [
        'call:self::assertSame' => 1,
        'function:foo' => 1,
        'in:call:self::assertSame#1/element:variable:rows' => 1,
        'read:function:foo' => 1,
        'value:\'id\'' => 1,
    ],
    ],
    'actual argument written twice' => ['$x = 1; $x = bar(); self::assertEquals(new Money(5), $x);', [
        'expect:variable:x/call:self::assertEquals' => 1,
        'function:bar' => 1,
        'in:expect:variable:x/call:self::assertEquals#1/variable:x' => 1,
        'in:new:Money#0/value:5' => 1,
        'new:Money' => 1,
        'read:new:Money' => 1,
        'value:1' => 1,
    ],
    ],
    'call on an enum case' => ['expect(Status::Active->label())->toBe(\'Active\');', [
        'call:label' => 1,
        'const:Status::Active' => 1,
        'expect:call:label/call:toBe' => 1,
        'function:expect' => 1,
        'in:expect:call:label/call:toBe#0/value:\'Active\'' => 1,
        'read:call:label' => 1,
    ],
    ],
    'call passed to expect' => ['expect(app(Templates::class)->create())->toBeGreaterThan(0);', [
        'call:create' => 1,
        'expect:function:app/call:create/call:toBeGreaterThan' => 1,
        'function:app' => 1,
        'function:expect' => 1,
        'in:expect:function:app/call:create/call:toBeGreaterThan#0/value:0' => 1,
        'in:function:app#0/const:Templates::class' => 1,
        'read:call:create' => 1,
        'read:function:app' => 1,
    ],
    ],
    'local variable the test assigns once' => ['$sum = add(1, 2); expect($sum)->toBe(3);', [
        'expect:function:add/call:toBe' => 1,
        'function:add' => 1,
        'function:expect' => 1,
        'in:expect:function:add/call:toBe#0/value:3' => 1,
        'in:function:add#0/value:1' => 1,
        'in:function:add#1/value:2' => 1,
        'read:function:add' => 1,
    ],
    ],
    'nullsafe property passed to expect' => ['expect($template?->order)->toBeGreaterThan(0);', [
        'expect:variable:template/property:order/call:toBeGreaterThan' => 1,
        'function:expect' => 1,
        'in:expect:variable:template/property:order/call:toBeGreaterThan#0/value:0' => 1,
        'in:function:expect#0/variable:template/property:order' => 1,
    ],
    ],
    'property passed to expect' => ['expect($template->order)->toBeGreaterThan(0);', [
        'expect:variable:template/property:order/call:toBeGreaterThan' => 1,
        'function:expect' => 1,
        'in:expect:variable:template/property:order/call:toBeGreaterThan#0/value:0' => 1,
        'in:function:expect#0/variable:template/property:order' => 1,
    ],
    ],
    'static property passed to expect' => ['expect(Template::$order)->toBeGreaterThan(0);', [
        'expect:property:Template::order/call:toBeGreaterThan' => 1,
        'function:expect' => 1,
        'in:expect:property:Template::order/call:toBeGreaterThan#0/value:0' => 1,
        'in:function:expect#0/property:Template::order' => 1,
    ],
    ],
    'value passed to and' => ['expect($user)->toBeTrue()->and(load())->not->toBeEmpty();', [
        'expect:function:load/not:call:toBeEmpty' => 1,
        'expect:variable:user/call:and' => 1,
        'expect:variable:user/call:toBeTrue' => 1,
        'function:expect' => 1,
        'function:load' => 1,
        'in:function:expect#0/variable:user' => 1,
        'read:function:load' => 1,
    ],
    ],
]);

it('tells a literal used as an array key from the same literal used as a value', function (): void {
    $fingerprints = fingerprintsOf(<<<'PHP'
        <?php
        it('normalizes', function (mixed $input, mixed $expected): void {
            expect(normalize($input))->toBe($expected);
        })->with([
            'scalar string' => ['x', 'x'],
            'nested array' => [['z' => ['y' => 1, 'x' => 2]], ['z' => ['x' => 2, 'y' => 1]]],
            'false' => [false, false],
            'false key' => [[false => 1], [false => 1]],
        ]);
        PHP);
    $scalarString = $fingerprints['it normalizes › scalar string'];
    $nestedArray = $fingerprints['it normalizes › nested array'];

    expect(array_keys(array_diff_key($scalarString, $nestedArray)))->toBe(
        ['in:function:normalize#0/value:\'x\'', 'in:expect:function:normalize/call:toBe#0/value:\'x\''],
    )
        ->and(array_keys(array_diff_key($nestedArray, $scalarString)))->toEqualCanonicalizing(
            [
                'in:function:normalize#0/key:value:\'z\'',
                'in:function:normalize#0/value:\'z\'/key:value:\'y\'',
                'in:function:normalize#0/value:\'z\'/key:value:\'x\'',
                'in:expect:function:normalize/call:toBe#0/key:value:\'z\'',
                'in:expect:function:normalize/call:toBe#0/value:\'z\'/key:value:\'y\'',
                'in:expect:function:normalize/call:toBe#0/value:\'z\'/key:value:\'x\'',
                'in:function:normalize#0/value:\'z\'/value:\'y\'/value:1',
                'in:function:normalize#0/value:\'z\'/value:\'x\'/value:2',
                'in:expect:function:normalize/call:toBe#0/value:\'z\'/value:\'y\'/value:1',
                'in:expect:function:normalize/call:toBe#0/value:\'z\'/value:\'x\'/value:2',
                'in:function:normalize#0/value:\'z\'/keys:value:\'y\'>value:\'x\'',
                'in:expect:function:normalize/call:toBe#0/value:\'z\'/keys:value:\'x\'>value:\'y\'',
            ],
        )
        ->and(array_keys(array_diff_key($fingerprints['it normalizes › false'], $fingerprints['it normalizes › false key'])))
        ->toBe(['in:function:normalize#0/value:false', 'in:expect:function:normalize/call:toBe#0/value:false']);
});

it('tells a literal under one array key from the same literal under another key', function (string $code, array $expected): void {
    $statements = new ParserFactory()->createForHostVersion()->parse('<?php ' . $code);

    expect(TokenCollector::collect($statements))->toEqual($expected);
})->with([
    'boolean under a key' => ['store([\'enabled\' => false]);', [
        'function:store' => 1,
        'in:function:store#0/key:value:\'enabled\'' => 1,
        'in:function:store#0/value:\'enabled\'/value:false' => 1,
    ],
    ],
    'boolean under another key' => ['store([\'visible\' => false]);', [
        'function:store' => 1,
        'in:function:store#0/key:value:\'visible\'' => 1,
        'in:function:store#0/value:\'visible\'/value:false' => 1,
    ],
    ],
    'class constant as a key' => ['store([Status::Active => true]);', [
        'function:store' => 1,
        'in:function:store#0/const:Status::Active/value:true' => 1,
        'in:function:store#0/key:const:Status::Active' => 1,
    ],
    ],
    'constant under a key' => ['store([\'status\' => Status::Active, \'flag\' => null]);', [
        'function:store' => 1,
        'in:function:store#0/key:value:\'flag\'' => 1,
        'in:function:store#0/key:value:\'status\'' => 1,
        'in:function:store#0/keys:value:\'status\'>value:\'flag\'' => 1,
        'in:function:store#0/value:\'flag\'/value:null' => 1,
        'in:function:store#0/value:\'status\'/const:Status::Active' => 1,
    ],
    ],
    'empty array under a key' => ['store([\'tags\' => []]);', [
        'function:store' => 1,
        'in:function:store#0/key:value:\'tags\'' => 1,
        'in:function:store#0/value:\'tags\'/value:[]' => 1,
    ],
    ],
    'enum value as a key' => ['store([CouponType::FIXED->value => true]);', [
        'function:store' => 1,
        'in:function:store#0/const:CouponType::FIXED->value/value:true' => 1,
        'in:function:store#0/key:const:CouponType::FIXED->value' => 1,
    ],
    ],
    'enum value as a key of an array no call receives' => ['$options = [CouponType::FIXED->value => true];', [
        'in:const:CouponType::FIXED->value/value:true' => 1,
        'key:const:CouponType::FIXED->value' => 1,
    ],
    ],
    'key under a key of an array no call receives' => ['$options = [\'user\' => [\'active\' => true]];', [
        'in:value:\'user\'/key:value:\'active\'' => 1,
        'in:value:\'user\'/value:\'active\'/value:true' => 1,
        'key:value:\'user\'' => 1,
    ],
    ],
    'literal in a call under a key' => ['store([\'limit\' => min(5, 9)]);', [
        'function:min' => 1,
        'function:store' => 1,
        'in:function:store#0/key:value:\'limit\'' => 1,
        'in:function:store#0/value:\'limit\'/function:min#0/value:5' => 1,
        'in:function:store#0/value:\'limit\'/function:min#1/value:9' => 1,
    ],
    ],
    'literal in a list inside a list' => ['store([[1]]);', ['function:store' => 1, 'in:function:store#0/value:list-item' => 2, 'value:1' => 1]],
    'literal in a list under a key' => ['store([\'tags\' => [\'a\', \'b\']]);', [
        'function:store' => 1,
        'in:function:store#0/key:value:\'tags\'' => 1,
        'in:function:store#0/value:\'tags\'/list/items:value:\'a\'>value:\'b\'' => 1,
        'in:function:store#0/value:\'tags\'/list/value:\'a\'' => 1,
        'in:function:store#0/value:\'tags\'/list/value:\'b\'' => 1,
        'in:function:store#0/value:\'tags\'/value:list-item' => 2,
    ],
    ],
    'literal in a list under a key of an array no call receives' => ['$options = [\'tags\' => [\'a\']];', [
        'in:value:\'tags\'/list/value:\'a\'' => 1,
        'in:value:\'tags\'/value:list-item' => 1,
        'key:value:\'tags\'' => 1,
    ],
    ],
    'literal in a list without a key' => ['store([false, false]);', [
        'function:store' => 1,
        'in:function:store#0/items:value:false>value:false' => 1,
        'in:function:store#0/value:false' => 2,
        'in:function:store#0/value:list-item' => 2,
    ],
    ],
    'literal under nested keys' => ['store([\'user\' => [\'active\' => true]]);', [
        'function:store' => 1,
        'in:function:store#0/key:value:\'user\'' => 1,
        'in:function:store#0/value:\'user\'/key:value:\'active\'' => 1,
        'in:function:store#0/value:\'user\'/value:\'active\'/value:true' => 1,
    ],
    ],
    'map in a list under a key' => ['store([\'items\' => [[\'id\' => 1]]]);', [
        'function:store' => 1,
        'in:function:store#0/key:value:\'items\'' => 1,
        'in:function:store#0/value:\'items\'/list/key:value:\'id\'' => 1,
        'in:function:store#0/value:\'items\'/list/value:\'id\'/value:1' => 1,
        'in:function:store#0/value:\'items\'/value:list-item' => 1,
    ],
    ],
    'negative number under a key' => ['store([\'balance\' => -5]);', [
        'function:store' => 1,
        'in:function:store#0/key:value:\'balance\'' => 1,
        'in:function:store#0/value:\'balance\'/value:-5' => 1,
    ],
    ],
    'string under a key' => ['store([\'name\' => \'x\']);', [
        'function:store' => 1,
        'in:function:store#0/key:value:\'name\'' => 1,
        'in:function:store#0/value:\'name\'/value:\'x\'' => 1,
    ],
    ],
]);

it('gives each pair of array keys a token, so the order of the keys counts', function (string $code, array $expected): void {
    $statements = new ParserFactory()->createForHostVersion()->parse('<?php ' . $code);

    $orderTokens = array_filter(
        TokenCollector::collect($statements),
        static fn (string $token): bool => preg_match('~(?:^|/)keys:~', $token) === 1,
        ARRAY_FILTER_USE_KEY,
    );

    expect($orderTokens)->toEqual($expected);
})->with([
    'a list' => ['store([1, 2]);', []],
    'an enum case read through a property as a key' => ['store([CouponType::FIXED->value => 1, \'b\' => 2]);', [
        'in:function:store#0/keys:const:CouponType::FIXED->value>value:\'b\'' => 1,
    ],
    ],
    'keys of an array nested under a key' => ['store([\'user\' => [\'x\' => 1, \'y\' => 2], \'z\' => 3]);', [
        'in:function:store#0/keys:value:\'user\'>value:\'z\'' => 1,
        'in:function:store#0/value:\'user\'/keys:value:\'x\'>value:\'y\'' => 1,
    ],
    ],
    'keys of an array no call receives' => ['$options = [\'a\' => 1, \'b\' => 2];', ['keys:value:\'a\'>value:\'b\'' => 1]],
    'keys that no token names' => ['store([\'a\' => 1, $keys[0] => 2, 3, \'b\' => 4]);', ['in:function:store#0/keys:value:\'a\'>value:\'b\'' => 1]],
    'one key' => ['store([\'a\' => 1]);', []],
    'one variable among the keys' => ['store([\'a\' => 1, $key => 2]);', ['in:function:store#0/keys:value:\'a\'>variable:key' => 1]],
    'the same array twice' => ['store([\'a\' => 1, \'b\' => 2], [\'a\' => 1, \'b\' => 2]);', [
        'in:function:store#0/keys:value:\'a\'>value:\'b\'' => 1,
        'in:function:store#1/keys:value:\'a\'>value:\'b\'' => 1,
    ],
    ],
    'the same keys in another order' => ['store([\'b\' => 2, \'a\' => 1]);', ['in:function:store#0/keys:value:\'b\'>value:\'a\'' => 1]],
    'three keys' => ['store([\'a\' => 1, \'b\' => 2, \'c\' => 3]);', [
        'in:function:store#0/keys:value:\'a\'>value:\'b\'' => 1,
        'in:function:store#0/keys:value:\'a\'>value:\'c\'' => 1,
        'in:function:store#0/keys:value:\'b\'>value:\'c\'' => 1,
    ],
    ],
    'two keys passed to a call' => ['store([\'a\' => 1, \'b\' => 2]);', ['in:function:store#0/keys:value:\'a\'>value:\'b\'' => 1]],
]);

it('tells dataset rows that pass the same array with its keys in another order', function (): void {
    $fingerprints = fingerprintsOf(<<<'PHP'
        <?php
        it('returns a row identical to the request or to its trimmed form', function (array $storedRows): void {
            foreach ($storedRows as $storedItemId => $name) {
                Product::create(['item_id' => $storedItemId, 'name' => $name]);
            }
        })->with([
            'clean row inserted before a both-sides one' => [['AA' => 'exact', ' AA ' => 'variant']],
            'clean row inserted after a both-sides one' => [[' AA ' => 'variant', 'AA' => 'exact']],
        ]);
        PHP);

    $before = $fingerprints['it returns a row identical to the request or to its trimmed form › clean row inserted before a both-sides one'];
    $after = $fingerprints['it returns a row identical to the request or to its trimmed form › clean row inserted after a both-sides one'];
    $exactFirst = 'keys:value:\'AA\'>value:\' AA \'';
    $variantFirst = 'keys:value:\' AA \'>value:\'AA\'';

    expect([isset($before[$exactFirst]), isset($before[$variantFirst]), isset($after[$exactFirst]), isset($after[$variantFirst])])
        ->toBe([true, false, false, true]);
});

it('gives each pair of list elements a token, so the order of the elements counts', function (string $code, array $expected): void {
    $statements = new ParserFactory()->createForHostVersion()->parse('<?php ' . $code);

    $orderTokens = array_filter(
        TokenCollector::collect($statements),
        static fn (string $token): bool => preg_match('~(?:^|/)items:~', $token) === 1,
        ARRAY_FILTER_USE_KEY,
    );

    expect($orderTokens)->toEqual($expected);
})->with([
    'a list no call receives' => ['$ids = [1, 2];', ['items:value:1>value:2' => 1]],
    'a list with an unpacked array' => ['store([...$ids, 1, 2]);', []],
    'a map' => ['store([\'a\' => 1, \'b\' => 2]);', []],
    'an array element' => ['store([[\'a\' => 1], 2, []]);', [
        'in:function:store#0/items:value:2>value:[]' => 1,
        'in:function:store#0/items:[\'a\' => 1]>value:2' => 1,
        'in:function:store#0/items:[\'a\' => 1]>value:[]' => 1,
    ],
    ],
    'an enum case read through a property' => ['store([CouponType::FIXED->value, \'b\']);', [
        'in:function:store#0/items:const:CouponType::FIXED->value>value:\'b\'' => 1,
    ],
    ],
    'a variable between literals' => ['store([1, $item, 2]);', [
        'in:function:store#0/items:value:1>value:2' => 1,
        'in:function:store#0/items:value:1>variable:item' => 1,
        'in:function:store#0/items:variable:item>value:2' => 1,
    ],
    ],
    'elements that no token names' => ['store([1, $rows[0], 2]);', ['in:function:store#0/items:value:1>value:2' => 1]],
    'one element' => ['store([1]);', []],
    'the same elements in another order' => ['store([5, 3]);', ['in:function:store#0/items:value:5>value:3' => 1]],
    'three elements' => ['store([1, 2, 3]);', [
        'in:function:store#0/items:value:1>value:2' => 1,
        'in:function:store#0/items:value:1>value:3' => 1,
        'in:function:store#0/items:value:2>value:3' => 1,
    ],
    ],
    'two elements passed to a call' => ['store([3, 5]);', ['in:function:store#0/items:value:3>value:5' => 1]],
]);

it('gives each pair of arranging calls with literal input a token, so the order of the calls counts', function (string $body, array $expected): void {
    $fingerprints = fingerprintsOf('<?php it(\'arranges\', function (): void { ' . $body . ' });');

    $orderTokens = array_filter(
        $fingerprints['it arranges'],
        static fn (string $token): bool => str_starts_with($token, 'calls:'),
        ARRAY_FILTER_USE_KEY,
    );

    expect($orderTokens)->toEqual($expected);
})->with([
    'a call without literal input' => ['store(1); refresh($model); store(2);', ['calls:store(1)>store(2)' => 1]],
    'a call written in another form' => ['store("a"); store(0x10); /* note */ store(NULL);', [
        'calls:store(16)>store(null)' => 1,
        'calls:store(\'a\')>store(16)' => 1,
        'calls:store(\'a\')>store(null)' => 1,
    ],
    ],
    'an assertion' => ['store(1); expect(load(1))->toBe(1); $this->assertSame(2, load(2)); store(2);', ['calls:store(1)>store(2)' => 1]],
    'a statement that is not a call' => ['$limit = 5; store(1);', []],
    'calls assigned to variables' => ['$first = Model::factory()->create([\'a\' => 1]); $second = new Order(2);', [
        'calls:Model::factory()->create([\'a\' => 1])>new Order(2)' => 1,
    ],
    ],
    'one arranging call' => ['store(1);', []],
    'the same calls in another order' => ['store(2); store(1);', ['calls:store(2)>store(1)' => 1]],
    'two arranging calls' => ['store(1); store(2);', ['calls:store(1)>store(2)' => 1]],
]);

it('reads no order token of arranging calls as an assertion', function (): void {
    $project = temporaryDirectory();
    mkdir($project . '/tests');
    file_put_contents($project . '/tests/ArrangeTest.php', <<<'PHP'
        <?php
        it('arranges', function (): void {
            store('status:expected');
            store('b');
        });
        PHP);

    expect(new FingerprintCache($project)->assertsNothing('tests/ArrangeTest.php :: it arranges'))->toBeTrue();
});

it('reads no call of a callable held in a class constant named like an assertion as an assertion', function (): void {
    $project = temporaryDirectory();
    mkdir($project . '/tests');
    file_put_contents($project . '/tests/ArrangeTest.php', <<<'PHP'
        <?php
        it('arranges', function (): void {
            (self::assertReady)('acme');
            (Checks::expectations['ready'])('acme');
        });
        PHP);

    expect(new FingerprintCache($project)->assertsNothing('tests/ArrangeTest.php :: it arranges'))->toBeTrue();
});

it(
    'reads a static call as an assertion unless its class is declared by the production code of the project',
    function (string $call, bool $assertsNothing): void {
        $project = temporaryDirectory();
        mkdir($project . '/tests');
        mkdir($project . '/src');
        mkdir($project . '/tests/support');
        file_put_contents($project . '/composer.json', json_encode([
            'autoload' => ['psr-4' => ['Repro\\' => 'src/']],
            'autoload-dev' => ['psr-4' => ['Repro\\Tests\\' => 'tests/support/']],
        ]));
        file_put_contents($project . '/src/Validator.php', "<?php\nnamespace Repro;\nfinal class Validator\n{\n}\n");
        file_put_contents($project . '/tests/support/Helper.php', "<?php\nnamespace Repro\\Tests;\nfinal class Helper\n{\n}\n");
        $imports = "use Repro\\Validator;\nuse Repro\\Tests\\Helper;\nuse PHPUnit\\Framework\\Assert as Check;\n"
            . "use Illuminate\\Support\\Facades\\Event;\nuse Illuminate\\Support\\Facades\\Queue;\nuse Illuminate\\Support\\Facades\\Http;\n";
        file_put_contents($project . '/tests/QualifiedTest.php', "<?php\n{$imports}it('checks', function (): void {\n    {$call};\n});\n");
    
        expect(new FingerprintCache($project)->assertsNothing('tests/QualifiedTest.php :: it checks'))->toBe($assertsNothing);
    },
)->with([
    'a class declared only for development' => ['Helper::assertFields(load())', false],
    'a class of the project' => ['Validator::assertFields(load())', true],
    'a class of the project with its namespace' => ['\\Repro\\Validator::assertFields(load())', true],
    'a class the test does not import' => ['Missing::assertFields(load())', false],
    'a facade event fake' => ['Event::assertDispatched(load())', false],
    'a facade http fake' => ['Http::assertSent(load())', false],
    'a facade queue fake' => ['Queue::assertPushed(load())', false],
    'an instance method' => ['$this->assertSame(1, load())', false],
    'parent' => ['parent::assertSame(1, load())', false],
    'self' => ['self::assertSame(1, load())', false],
    'static' => ['static::assertSame(1, load())', false],
    'the Assert class' => ['Assert::assertSame(1, load())', false],
    'the Assert class under an alias' => ['Check::assertSame(1, load())', false],
    'the Assert class with its namespace' => ['\\PHPUnit\\Framework\\Assert::assertSame(1, load())', false],
    'the TestCase class' => ['TestCase::assertSame(1, load())', false],
]);

it('reads a test-level throws call with an exception argument as an assertion', function (string $test, bool $assertsNothing): void {
    $project = temporaryDirectory();
    mkdir($project . '/tests');
    file_put_contents($project . '/tests/ThrowsTest.php', "<?php\n" . $test);

    expect(new FingerprintCache($project)->assertsNothing('tests/ThrowsTest.php :: it rejects'))->toBe($assertsNothing);
})->with([
    'throws as a first-class callable' => ['it(\'rejects\', fn () => validate(\'\'))->throws(...);', true],
    'throws called in the body' => ['it(\'rejects\', fn () => $stub->throws(InvalidArgumentException::class));', true],
    'throwsIf with an exception class' => ['it(\'rejects\', fn () => validate(\'\'))->throwsIf(true, InvalidArgumentException::class);', false],
    'throwsUnless with an exception class' => ['it(\'rejects\', fn () => validate(\'\'))->throwsUnless(false, InvalidArgumentException::class);', false],
    'throws with an exception class' => ['it(\'rejects\', fn () => validate(\'\'))->throws(InvalidArgumentException::class);', false],
]);

it('reads an expectation inside a test-level after() closure as an assertion', function (string $test, bool $assertsNothing): void {
    $project = temporaryDirectory();
    mkdir($project . '/tests');
    file_put_contents($project . '/tests/AfterTest.php', "<?php\n" . $test);

    expect(new FingerprintCache($project)->assertsNothing('tests/AfterTest.php :: it sends'))->toBe($assertsNothing);
})->with([
    'a call without an expectation in the closure' => ['it(\'sends\', fn () => send())->after(fn () => cleanup(\'mail\'));', true],
    'an assert method in the closure' => ['it(\'sends\', fn () => send())->after(fn () => $this->assertDatabaseCount(\'mails\', 0));', false],
    'an expectation in the closure' => ['it(\'sends\', fn () => send())->after(fn () => expect($this->sent)->toBe(1));', false],
]);

it('fingerprints a test-level after() closure under its position, with the read prefix in front and no source token', function (): void {
    $fingerprints = fingerprintsOf('<?php it(\'sends\', fn () => send())->after(fn () => expect(Mailer::sent())->toBe(1));');

    expect($fingerprints['it sends'])->toEqual([
        'call:after' => 1,
        'call:after#0/call:Mailer::sent' => 1,
        'call:after#0/expect:call:Mailer::sent/call:toBe' => 1,
        'call:after#0/function:expect' => 1,
        'call:after#0/in:expect:call:Mailer::sent/call:toBe#0/value:1' => 1,
        'function:send' => 1,
        'read:call:after#0/call:Mailer::sent' => 1,
    ]);
});

it('gives a literal passed straight to a call the position of its argument', function (string $code, array $expected): void {
    $statements = new ParserFactory()->createForHostVersion()->parse('<?php ' . $code);

    expect(TokenCollector::collect($statements))->toEqual($expected);
})->with([
    'argument of a call of a class constant' => [
        '(self::HANDLER)(\'acme\'); (self::HANDLER)(\'acme\'); (static::HANDLER)(1); (parent::HANDLER)(2);'
            . ' (Actions::ALL[\'cleanUp\'])(3);',
        [
            'const:Actions::ALL' => 1,
            'const:parent::HANDLER' => 1,
            'const:self::HANDLER' => 2,
            'const:static::HANDLER' => 1,
            'function:Actions%3A%3AALL[\'cleanUp\']' => 1,
            'function:parent%3A%3AHANDLER' => 1,
            'function:self%3A%3AHANDLER' => 2,
            'function:static%3A%3AHANDLER' => 1,
            'in:function:Actions%3A%3AALL[\'cleanUp\']#0/value:3' => 1,
            'in:function:parent%3A%3AHANDLER#0/value:2' => 1,
            'in:function:self%3A%3AHANDLER#0/value:\'acme\'' => 2,
            'in:function:static%3A%3AHANDLER#0/value:1' => 1,
            'value:\'cleanUp\'' => 1,
        ],
    ],
    'argument of a call of a class constant named only at run time' => [
        '($class::HANDLER)(true); (self::{$name})(true); ($class::ALL[\'a\'])(true);',
        [
            'value:true' => 3,
            'value:\'a\'' => 1,
        ],
    ],
    'argument of a call of an array element' => [
        '($this->actions[\'store\'])(true); ($this->actions[\'store\'])(true); ($actions[0])(1); (self::$actions[\'a\'][\'b\'])(2);',
        [
            'function:$actions[0]' => 1,
            'function:$this->actions[\'store\']' => 2,
            'function:self::$actions[\'a\'][\'b\']' => 1,
            'in:function:$actions[0]#0/value:1' => 1,
            'in:function:$this->actions[\'store\']#0/value:true' => 2,
            'in:function:self::$actions[\'a\'][\'b\']#0/value:2' => 1,
            'value:0' => 1,
            'value:\'a\'' => 1,
            'value:\'b\'' => 1,
            'value:\'store\'' => 2,
        ],
    ],
    'argument of a call of an array element named only at run time' => [
        '($actions[$name])(true); ($actions[])(true); ($this->{$name}[\'a\'])(true);',
        [
            'value:true' => 3,
            'value:\'a\'' => 1,
        ],
    ],
    'argument of a call of an array element whose key carries a token separator, a sign or a constant' => [
        '($actions[\'a/b\'])(true); ($actions[\'a#b\'])(true); ($actions[\'x:assertTrue\'])(true); ($actions[\'a%2Fb\'])(true);'
            . ' ($actions[-1])(true); ($actions[self::K])(true);',
        [
            'const:self::K' => 1,
            'function:$actions[-1]' => 1,
            'function:$actions[self%3A%3AK]' => 1,
            'function:$actions[\'a%2Fb\']' => 1,
            'function:$actions[\'a%23b\']' => 1,
            'function:$actions[\'a%252Fb\']' => 1,
            'function:$actions[\'x%3AassertTrue\']' => 1,
            'in:function:$actions[-1]#0/value:true' => 1,
            'in:function:$actions[self%3A%3AK]#0/value:true' => 1,
            'in:function:$actions[\'a%2Fb\']#0/value:true' => 1,
            'in:function:$actions[\'a%23b\']#0/value:true' => 1,
            'in:function:$actions[\'a%252Fb\']#0/value:true' => 1,
            'in:function:$actions[\'x%3AassertTrue\']#0/value:true' => 1,
            'value:-1' => 1,
            'value:\'a#b\'' => 1,
            'value:\'a%2Fb\'' => 1,
            'value:\'a/b\'' => 1,
            'value:\'x:assertTrue\'' => 1,
        ],
    ],
    'argument of a call of a property' => ['($this->store)(true); ($this->store)(true); ($this?->repository->store)(1); (self::$store)(2);', [
        'function:$this->store' => 2,
        'function:$this?->repository->store' => 1,
        'function:self::$store' => 1,
        'in:function:$this->store#0/value:true' => 2,
        'in:function:$this?->repository->store#0/value:1' => 1,
        'in:function:self::$store#0/value:2' => 1,
    ],
    ],
    'argument of a call of a property the test names at run time' => ['($this->{$name})(true); ($class::$store)(false);', [
        'value:false' => 1,
        'value:true' => 1,
    ],
    ],
    'argument of a call of a variable' => ['$store(true);', ['function:$store' => 1, 'in:function:$store#0/value:true' => 1]],
    'argument of a method call, a static call and a new expression' => ['$cart->add(1); Cart::make(-2); new Item(Size::Large);', [
        'call:add' => 1,
        'call:Cart::make' => 1,
        'in:call:add#0/value:1' => 1,
        'in:call:Cart::make#0/value:-2' => 1,
        'in:new:Item#0/const:Size::Large' => 1,
        'new:Item' => 1,
    ],
    ],
    'argument of a nullsafe method call' => ['$a?->handle(1); $a?->handle(1);', ['call:handle' => 2, 'in:call:handle#0/value:1' => 2]],
    'argument under a key' => ['store([\'limit\' => min(5)]);', [
        'function:min' => 1,
        'function:store' => 1,
        'in:function:store#0/key:value:\'limit\'' => 1,
        'in:function:store#0/value:\'limit\'/function:min#0/value:5' => 1,
    ],
    ],
    'closure as a named argument' => [
        'store(cb: static function () { return 2; });',
        [
            'function:store' => 1,
            'in:function:store#cb/closure' => 1,
            'in:function:store#cb/non-literal' => 1,
            'in:function:store#cb/value:2' => 1,
        ],
    ],
    'closure as an item of a list argument' => [
        'store([fn () => 4]);',
        [
            'function:store' => 1,
            'in:function:store#0/closure/expr/value:4' => 1,
            'in:function:store#0/value:list-item' => 1,
            'in:function:store#0/value:list-item/element:closure' => 1,
        ],
    ],
    'closure as an operand of an argument' => [
        'store($a ?? fn () => 5);',
        [
            'function:store' => 1,
            'in:function:store#0/non-literal' => 1,
            'in:function:store#0/operator:coalesce#0/operand:variable:a' => 1,
            'in:function:store#0/operator:coalesce#1/operand:closure' => 1,
            'in:function:store#0/operator:coalesce' => 1,
            'value:5' => 1,
        ],
    ],
    'closure under a key of an array argument' => [
        'store([\'k\' => fn () => 3]);',
        [
            'function:store' => 1,
            'in:function:store#0/key:value:\'k\'' => 1,
            'in:function:store#0/value:\'k\'/element:closure' => 1,
            'in:function:store#0/value:\'k\'/value:3' => 1,
        ],
    ],
    'first-class callable' => ['$trim = trim(...);', ['function:trim' => 1]],
    'literal inside an argument' => ['store([true], 1 + 2);', [
        'function:store' => 1,
        'in:function:store#0/value:list-item' => 1,
        'in:function:store#0/value:true' => 1,
        'in:function:store#1/non-literal' => 1,
        'in:function:store#1/operator:plus#0/value:1' => 1,
        'in:function:store#1/operator:plus#1/value:2' => 1,
        'in:function:store#1/operator:plus' => 1,
        'value:1' => 1,
        'value:2' => 1,
    ],
    ],
    'named argument' => ['store(enabled: true);', ['function:store' => 1, 'in:function:store#enabled/value:true' => 1]],
    'values that closures passed to a call return, but not a value a nested closure returns' => [
        'store(function () { if ($x) { return 1; } $f = function () { return 2; }; return 3; }, fn () => 4);',
        [
            'function:store' => 1,
            'in:function:store#0/closure' => 1,
            'in:function:store#0/closure/stmts#1/expr/expr/stmts#0/expr/value:2' => 1,
            'in:function:store#0/non-literal' => 1,
            'in:function:store#0/value:1' => 1,
            'in:function:store#0/value:3' => 1,
            'in:function:store#1/closure' => 1,
            'in:function:store#1/non-literal' => 1,
            'in:function:store#1/value:4' => 1,
        ],
    ],
]);

it('carries every enclosing call in the call path of a value', function (string $code, array $expected): void {
    $statements = new ParserFactory()->createForHostVersion()->parse('<?php ' . $code);

    expect(TokenCollector::collect($statements))->toEqual($expected);
})->with([
    'map in a call passed to the same call' => ['json_encode(json_encode([\'test\' => true]));', [
        'function:json_encode' => 2,
        'in:function:json_encode#0/function:json_encode#0/key:value:\'test\'' => 1,
        'in:function:json_encode#0/function:json_encode#0/value:\'test\'/value:true' => 1,
        'in:function:json_encode#0/non-literal' => 1,
    ],
    ],
    'value in a call an assertion receives' => ['expect(add(1, 2))->toBe(3);', [
        'expect:function:add/call:toBe' => 1,
        'function:add' => 1,
        'function:expect' => 1,
        'in:expect:function:add/call:toBe#0/value:3' => 1,
        'in:function:add#0/value:1' => 1,
        'in:function:add#1/value:2' => 1,
        'read:function:add' => 1,
    ],
    ],
]);

it('counts the token value:[] once per empty array literal, however deeply it is nested', function (string $argument, int $count): void {
    $statements = new ParserFactory()->createForHostVersion()->parse('<?php $tags = ' . $argument . ';');

    expect(TokenCollector::collect($statements)['value:[]'])->toBe($count);
})->with([
    'nested empty array' => ['[[[]]]', 1],
    'one empty array' => ['[]', 1],
    'two empty arrays' => ['[[], []]', 2],
]);

it('gives a list the number of its items, so a repeated item counts', function (string $code, array $expected): void {
    $statements = new ParserFactory()->createForHostVersion()->parse('<?php ' . $code);

    expect(TokenCollector::collect($statements))->toEqual($expected);
})->with([
    'list of one variable read three times' => ['notify([$click, $click, $click]);', [
        'function:notify' => 1,
        'in:function:notify#0/items:variable:click>variable:click' => 3,
        'in:function:notify#0/value:list-item' => 3,
        'in:function:notify#0/value:list-item/element:variable:click' => 3,
    ],
    ],
    'list that unpacks another array' => [
        'notify([...$clicks, $click]);',
        [
            'function:notify' => 1,
            'in:function:notify#0/value:list-item/element:variable:click' => 1,
            'in:function:notify#0/value:list-item/element:variable:clicks' => 1,
        ],
    ],
    'map' => [
        'notify([\'a\' => $click]);',
        ['function:notify' => 1, 'in:function:notify#0/key:value:\'a\'' => 1, 'in:function:notify#0/value:\'a\'/element:variable:click' => 1],
    ],
]);

it('counts how many times a test uses each token', function (): void {
    $statements = new ParserFactory()->createForHostVersion()->parse(<<<'PHP'
        <?php
        $list = Lists::factory()->create();
        $otherList = Lists::factory()->create();
        import(new Batch(), new Batch());
        expect(add(1, 1))->toBe(2);
        PHP);

    expect(TokenCollector::collect($statements))->toBe([
        'in:function:import#0/non-literal' => 1,
        'in:function:import#1/non-literal' => 1,
        'call:create' => 2,
        'call:Lists::factory' => 2,
        'function:import' => 1,
        'new:Batch' => 2,
        'expect:function:add/call:toBe' => 1,
        'function:expect' => 1,
        'function:add' => 1,
        'read:function:add' => 1,
        'in:function:add#0/value:1' => 1,
        'in:function:add#1/value:1' => 1,
        'in:expect:function:add/call:toBe#0/value:2' => 1,
    ]);
});

it('marks a call or new expression in a loop body, whose number of runs the fingerprint cannot count', function (string $code, array $expected): void {
    $statements = new ParserFactory()->createForHostVersion()->parse('<?php ' . $code);

    expect(TokenCollector::collect($statements))->toEqual($expected);
})->with([
    'do while' => ['do { Batch::import(); } while (false);', ['loop:call:Batch::import' => 1, 'value:false' => 1]],
    'for' => ['for ($i = 0; $i < 3; $i++) { $importer->import(); }', ['value:0' => 1, 'value:3' => 1, 'loop:call:import' => 1]],
    'foreach over range' => [
        'foreach (range(1, 3) as $i) { import(new Batch()); }',
        [
            'function:range' => 1,
            'in:function:import#0/non-literal' => 1,
            'in:function:range#0/value:1' => 1,
            'in:function:range#1/value:3' => 1,
            'loop:function:import' => 1,
            'loop:new:Batch' => 1,
        ],
    ],
    'literals in a loop body' => [
        'foreach ($ids as $id) { store([\'id\' => 5], null); }',
        [
            'in:function:store#0/key:value:\'id\'' => 1,
            'in:function:store#0/value:\'id\'/value:5' => 1,
            'in:function:store#1/value:null' => 1,
            'loop:function:store' => 1,
        ],
    ],
    'nested loops' => ['foreach ($lists as $list) { foreach ($list as $item) { import(); } }', ['loop:function:import' => 1]],
    'while' => ['while (true) { Batch::import(); }', ['value:true' => 1, 'loop:call:Batch::import' => 1]],
]);

it('counts a token of a dataset row together with the same token of the test body and its modifiers', function (): void {
    $fingerprints = fingerprintsOf(<<<'PHP'
        <?php
        it('adds', function (int $value): void {
            expect(add($value))->toBe(add(1));
        })->with(['one' => [1]])->group('math')->group('math');
        PHP);

    $row = $fingerprints['it adds › one'];

    expect([$row['in:function:add#0/value:1'], $row['call:group'], $row['call:group#0/value:\'math\'']])->toBe([2, 2, 2]);
});

it('gives a map of literals a dataset row passes the argument position of the call it reaches', function (): void {
    $fingerprints = fingerprintsOf(<<<'PHP'
        <?php
        it('lists the changed keys', function (array $previous, array $current): void {
            changedKeys($previous, $current);
        })->with([
            'a key was added' => [['listId' => 1], ['listId' => 1, 'store' => 'shop']],
            'a key was removed' => [['listId' => 1, 'store' => 'shop'], ['listId' => 1]],
        ]);
        PHP);

    expect($fingerprints['it lists the changed keys › a key was added'])->toEqual([
        'function:changedKeys' => 1,
        'in:function:changedKeys#0/value:\'listId\'/value:1' => 1,
        'in:function:changedKeys#0/key:value:\'listId\'' => 1,
        'in:function:changedKeys#1/value:\'listId\'/value:1' => 1,
        'in:function:changedKeys#1/key:value:\'listId\'' => 1,
        'in:function:changedKeys#1/value:\'store\'/value:\'shop\'' => 1,
        'in:function:changedKeys#1/key:value:\'store\'' => 1,
        'in:function:changedKeys#1/keys:value:\'listId\'>value:\'store\'' => 1,
    ]);
});

it('counts a literal a test assigns once to a local variable where the test reads the variable', function (string $body, array $expected): void {
    $fingerprints = fingerprintsOf('<?php it(\'notifies\', function (string $parameter): void { ' . $body . ' });');

    expect($fingerprints['it notifies'])->toEqual($expected);
})->with([
    'parameter the test assigns a literal' => [
        '$parameter = \'a\'; notify($parameter);',
        ['function:notify' => 1, 'in:function:notify#0/non-literal' => 1, 'value:\'a\'' => 1],
    ],
    'variable a closure captures by reference' => [
        '$email = \'a\'; $notify = function () use (&$email): void { notify($email); };',
        ['function:notify' => 1, 'in:function:notify#0/non-literal' => 1, 'in:function:notify#0/variable:email' => 1, 'value:\'a\'' => 1],
    ],
    'variable a closure captures by value' => [
        '$email = \'a\'; $notify = function () use ($email): void { notify($email); };',
        ['function:notify' => 1, 'in:function:notify#0/value:\'a\'' => 1],
    ],
    'variable assigned a list with an object and read twice' => [
        '$contacts = [new Contact()]; notify($contacts); notify($contacts);',
        [
            'function:notify' => 2,
            'in:function:notify#0/non-literal' => 2,
            'in:function:notify#0/variable:contacts' => 2,
            'new:Contact' => 1,
            'value:list-item' => 1,
        ],
    ],
    'variable assigned a literal once' => ['$email = \'a\'; notify($email);', ['function:notify' => 1, 'in:function:notify#0/value:\'a\'' => 1]],
    'variable assigned a literal twice' => [
        '$email = \'a\'; $email = \'b\'; notify($email);',
        [
            'function:notify' => 1,
            'in:function:notify#0/non-literal' => 1,
            'in:function:notify#0/variable:email' => 1,
            'value:\'a\'' => 1,
            'value:\'b\'' => 1,
        ],
    ],
    'variable assigned a map and read once' => [
        '$options = [\'a\' => 1]; notify($options);',
        ['function:notify' => 1, 'in:function:notify#0/key:value:\'a\'' => 1, 'in:function:notify#0/value:\'a\'/value:1' => 1],
    ],
    'variable assigned an array with a key and read twice' => [
        '$data = [\'id\' => 5]; notify($data); notify($data);',
        ['function:notify' => 2, 'in:function:notify#0/key:value:\'id\'' => 2, 'in:function:notify#0/value:\'id\'/value:5' => 2],
    ],
    'variable assigned an object' => [
        '$contact = new Contact(); notify($contact);',
        ['function:notify' => 1, 'in:function:notify#0/non-literal' => 1, 'new:Contact' => 1],
    ],
    'variable the test appends to' => [
        '$emails = []; $emails[] = \'a\'; notify($emails);',
        [
            'function:notify' => 1,
            'in:function:notify#0/non-literal' => 1,
            'in:function:notify#0/variable:emails' => 1,
            'value:[]' => 1,
            'value:\'a\'' => 1,
        ],
    ],
    'variable the test never reads' => ['$email = \'a\'; notify();', ['function:notify' => 1, 'value:\'a\'' => 1]],
]);

it('gives a call result a test assigns once to a local variable the tokens of the call passed where the test first reads it', function (
    string $assigned,
    string $inline,
): void {
    $fingerprints = fingerprintsOf(
        '<?php it(\'assigned\', function (): void { ' . $assigned . ' }); it(\'inline\', function (): void { ' . $inline . ' });',
    );

    expect($fingerprints['it assigned'])->toEqual($fingerprints['it inline']);
})->with([
    'call result read once' => ['$email = sprintf(\'email@%s\', $domain); notify($email);', 'notify(sprintf(\'email@%s\', $domain));'],
    'call result read twice' => [
        '$user = create([\'role\' => \'admin\']); login($user); expect($user->fresh())->toBeTrue();',
        'login(create([\'role\' => \'admin\'])); expect($user->fresh())->toBeTrue();',
    ],
]);

it('keeps the tokens of a call result without a path when the test first reads its variable in a loop body', function (): void {
    $fingerprints = fingerprintsOf(
        '<?php it(\'sends\', function (): void { $client = client([\'a\' => 1]); foreach ($ids as $id) { $client->send($id); } });',
    );

    expect($fingerprints['it sends'])->toEqual([
        'function:client' => 1,
        'in:function:client#0/value:\'a\'/value:1' => 1,
        'in:function:client#0/key:value:\'a\'' => 1,
        'in:call:send#0/non-literal' => 1,
        'in:call:send#0/variable:id' => 1,
        'loop:call:send' => 1,
    ]);
});

it('fingerprints Pest tests, their dataset rows and chained modifiers', function (): void {
    $fingerprints = fingerprintsOf(<<<'PHP'
        <?php
        it('adds', function (int $sum): void {
            expect(add())->toBe($sum);
        })->with(['small' => [3], 'large' => [30], 4])->group('math');
        test('rejects', function (): void {
            fail();
        })->throws(InvalidArgumentException::class, 'Broken');
        it('reads a shared dataset', fn () => null)->with('shared');
        describe('ignored', fn () => null);
        it($dynamic, fn () => null);
        $object->it('ignored');
        PHP);

    expect(array_keys($fingerprints))->toBe(['it adds › small', 'it adds › large', 'it adds › (4)', 'rejects', 'it reads a shared dataset'])
        ->and(array_keys($fingerprints['it adds › small']))->toEqualCanonicalizing(
            [
                'function:expect',
                'expect:function:add/call:toBe',
                'function:add',
                'read:function:add',
                'call:group',
                'call:group#0/value:\'math\'',
                'in:expect:function:add/call:toBe#0/value:3',
            ],
        )
        ->and(array_keys($fingerprints['rejects']))->toEqualCanonicalizing(
            ['function:fail', 'call:throws', 'call:throws#0/const:InvalidArgumentException::class', 'call:throws#1/value:\'Broken\''],
        );
});

it('names a dataset row without a key the way Pest names it', function (string $row, array $testCases): void {
    $fingerprints = fingerprintsOf("<?php\nit('adds', fn (mixed \$value) => add(\$value))->with([{$row}]);");

    expect(array_keys($fingerprints))->toBe($testCases);
})->with([
    'array with keys and more than three items' => ['[[\'k\' => 1, 2, 3, 4, 5]]', ['it adds › ([1, 2, 3, …])']],
    'boolean' => ['TRUE', ['it adds › (true)']],
    'constant' => ['PHP_INT_MAX', ['it adds']],
    'empty object' => ['(object) []', ['it adds']],
    'float' => ['345.67', ['it adds › (345.67)']],
    'integer' => ['12', ['it adds › (12)']],
    'negated constant' => ['-PHP_INT_MAX', ['it adds']],
    'negative number' => ['-3', ['it adds › (-3)']],
    'null' => ['null', ['it adds › (null)']],
    'row of several values' => ['[\'vip\', \'12\', \'345.67\']', ['it adds › (\'vip\', \'12\', \'345.67\')']],
    'string longer than forty characters' => [
        '\'a very long string that is longer than forty characters for sure\'',
        ['it adds › (\'a very long string that is lo…r sure\')'],
    ],
    'string with a line break' => ['"line\nbreak"', ['it adds']],
    'string with a quote' => ['"it\'s"', ['it adds › (\'it\'s\')']],
    'unpacked values' => ['[...$values]', ['it adds']],
    'value of a call' => ['value()', ['it adds']],
]);

it('fingerprints a first-class-callable throws() as the bare call', function (): void {
    $fingerprints = fingerprintsOf('<?php test(\'rejects\', function (): void { fail(); })->throws(...);');

    expect($fingerprints['rejects'])->toBe(['function:fail' => 1, 'call:throws' => 1]);
});

it('keeps a bare throws call as an expected exception only when an argument of the same call follows it', function (
    array $expected,
    string ...$tokens,
): void {
    expect(PestFingerprints::expectedExceptionTokens(array_values($tokens)))->toBe($expected);
})->with([
    'a call of a body and its argument' => [[], 'call:throws', 'in:call:throws#0/const:E::class', 'function:validate'],
    'a call of another kind than the argument' => [['call:throwsIf#0/source:$a'], 'call:throws', 'call:throwsIf#0/source:$a'],
    'a call without an argument' => [[], 'call:throws', 'function:validate'],
    'a test-level call and its argument' => [
        ['call:throws', 'call:throws#0/const:E::class'],
        'call:throws',
        'call:throws#0/const:E::class',
        'function:validate',
    ],
]);

it('names a test-level modifier once, from the tokens of its arguments only', function (array $expected, string ...$tokens): void {
    expect(PestFingerprints::testModifierCalls(array_values($tokens)))->toBe($expected);
})->with([
    'a call of a modifier name in a body' => [[], 'call:group', 'in:call:group#0/value:\'a\''],
    'a named argument' => [['wip()'], 'call:wip#note/value:\'Check it.\''],
    'a test-level call of no modifier' => [[], 'call:throws#0/const:E::class', 'function:validate'],
    'two arguments of one modifier' => [['issue()'], 'call:issue#0/value:12', 'call:issue#1/value:13'],
    'two modifiers' => [['group()', 'issue()'], 'call:group#0/value:\'a\'', 'in:function:validate#0/value:\'\'', 'call:issue#0/value:12'],
]);

it('fingerprints PHPUnit tests and their data providers', function (): void {
    $fingerprints = fingerprintsOf(<<<'PHP'
        <?php
        final class GreeterTest extends TestCase
        {
            #[DataProvider('names')]
            public function testGreets(string $name): void { greet($name); }
            public static function names(): iterable { yield 'jane' => ['Jane']; yield 'john' => ['John']; }

            /** @dataProvider ages */
            public function testAges(int $age): void { age($age); }
            public static function ages(): array { return ['adult' => [30]]; }

            #[Test]
            public function greetsAStranger(): void { greet(''); }

            /** @test */
            public function greetsNobody(): void { greet(null); }

            #[DataProvider('missing')]
            public function testMissingProvider(): void {}

            public function testDynamicProvider(): void {}
            public static function dynamic(): array { return self::rows(); }

            public function helper(): void {}
            private function testPrivate(): void {}
        }
        PHP);

    expect(array_keys($fingerprints))->toBe(
        ['testGreets › jane', 'testGreets › john', 'testAges › adult', 'greetsAStranger', 'greetsNobody', 'testMissingProvider', 'testDynamicProvider'],
    )
        ->and(array_keys($fingerprints['testGreets › john']))->toEqualCanonicalizing(['function:greet', 'in:function:greet#0/value:\'John\''])
        ->and(array_keys($fingerprints['testAges › adult']))->toEqualCanonicalizing(['function:age', 'in:function:age#0/value:30']);
});

it('reports what a test asserts beyond the tests that cover it', function (): void {
    $root = fixturePath('pest');
    $cache = new FingerprintCache($root);

    expect($cache->difference('tests/CalculatorTest.php :: it adds two numbers › negative numbers', ['tests/CalculatorTest.php :: it adds one and two']))
        ->toBe(['in:call:add#0/value:-1', 'in:call:add#1/value:-2', 'in:expect:new:Calculator/call:add/call:toBe#0/value:-3'])
        ->and(
            $cache->difference('tests/CalculatorTest.php :: it adds two numbers › small numbers', ['tests/CalculatorTest.php :: it adds one and two']),
        )->toBe(
            [],
        )
        ->and($cache->difference('tests/MissingTest.php :: it works', []))->toBeNull()
        ->and($cache->difference('tests/CalculatorTest.php :: it adds one and two', ['tests/CalculatorTest.php :: it is unknown']))->toBeNull();
});

it('measures what a test asserts beyond each covering test, never beyond their union', function (string $first, string $second): void {
    $project = temporaryDirectory();
    mkdir($project . '/tests');
    file_put_contents($project . '/tests/DispatchTest.php', <<<'PHP'
        <?php
        it('dispatches to the first address', function (): void {
            dispatch('a', 1, 'z');
        });
        it('dispatches to the second address', function (): void {
            dispatch('b', 2);
        });
        it('dispatches the first address with the second value', function (): void {
            dispatch('a', 2, 'z');
        });
        PHP);
    $cache = new FingerprintCache($project);

    $differsBy = $cache->difference('tests/DispatchTest.php :: it dispatches the first address with the second value', [$first, $second]);

    expect($differsBy)->toBe(['in:function:dispatch#1/value:2']);
})->with([
    'smallest difference first' => [
        'tests/DispatchTest.php :: it dispatches to the first address',
        'tests/DispatchTest.php :: it dispatches to the second address',
    ],
    'smallest difference last' => [
        'tests/DispatchTest.php :: it dispatches to the second address',
        'tests/DispatchTest.php :: it dispatches to the first address',
    ],
]);

it('reports every token of a test when no test covers it', function (): void {
    $project = temporaryDirectory();
    mkdir($project . '/tests');
    file_put_contents($project . '/tests/DispatchTest.php', <<<'PHP'
        <?php
        it('dispatches', function (): void {
            dispatch('a');
        });
        PHP);

    $differsBy = new FingerprintCache($project)->difference('tests/DispatchTest.php :: it dispatches', []);

    expect($differsBy)->toEqualCanonicalizing(['function:dispatch', 'in:function:dispatch#0/value:\'a\'']);
});

it('fingerprints Pest tests in a namespace, inside describe blocks and with a shared dataset', function (): void {
    $fingerprints = fingerprintsOf(<<<'PHP'
        <?php
        namespace Probe\Tests;

        dataset('numbers', ['one' => [1], 'two' => [2]]);
        dataset($dynamic, []);

        describe('adding', function (): void {
            it('adds', function (int $value): void {
                expect($value)->toBeInt();
            })->with('numbers');

            describe('nested', function (): void {
                test('deep', fn () => true);
            });
        });

        describe('arrow', fn () => null);
        it('uses an unknown dataset', fn () => null)->with('unknown');
        PHP);

    expect(array_keys($fingerprints))->toBe([
        '`adding` → it adds › one',
        '`adding` → it adds › two',
        '`adding` → `nested` → deep',
        'it uses an unknown dataset',
    ])
        ->and($fingerprints['`adding` → it adds › two'])->toHaveKey('in:function:expect#0/value:2');
});

it('names the other tests that use the named dataset of a dataset row', function (): void {
    $project = temporaryDirectory();
    mkdir($project . '/tests');
    file_put_contents($project . '/tests/RowsTest.php', <<<'PHP'
        <?php
        dataset('rows', ['a' => [1], 'b' => [2]]);
        dataset('single', ['c' => [3]]);

        describe('reading', function (): void {
            it('reads', fn (int $row) => expect($row)->toBeInt())->with('rows');
        });
        it('writes', fn (int $row) => expect($row)->toBeInt())->with('rows')->group('write');
        it('is alone', fn (int $row) => expect($row)->toBeInt())->with('single');
        it('has its own rows', fn (int $row) => expect($row)->toBeInt())->with(['d' => [4]]);
        it('has no rows', fn () => true);
        PHP);
    $cache = new FingerprintCache($project);

    expect($cache->sharedDataset('tests/RowsTest.php :: `reading` → it reads › a'))->toEqual(new SharedDataset('rows', ['it writes']))
        ->and($cache->sharedDataset('tests/RowsTest.php :: it writes › b'))->toEqual(new SharedDataset('rows', ['`reading` → it reads']))
        ->and($cache->sharedDataset('tests/RowsTest.php :: it is alone › c'))->toBeNull()
        ->and($cache->sharedDataset('tests/RowsTest.php :: it has its own rows › d'))->toBeNull()
        ->and($cache->sharedDataset('tests/RowsTest.php :: it has no rows'))->toBeNull()
        ->and($cache->sharedDataset('tests/MissingTest.php :: it reads › a'))->toBeNull();
});

it('names a test that uses a named dataset after another dataset as a user of that dataset', function (): void {
    $project = temporaryDirectory();
    mkdir($project . '/tests');
    file_put_contents($project . '/tests/RowsTest.php', <<<'PHP'
        <?php
        dataset('rows', ['a' => [1]]);
        dataset('sizes', ['s' => [2]]);

        it('reads', fn (int $row) => expect($row)->toBeInt())->with('rows');
        it('combines', fn (int $size, int $row) => expect($size + $row)->toBeInt())->with('sizes')->with('rows');
        it('mixes', fn (int $size, int $row) => expect($size + $row)->toBeInt())->with(['x' => [3]])->with('rows')->with('rows');
        PHP);
    $cache = new FingerprintCache($project);

    expect($cache->sharedDataset('tests/RowsTest.php :: it reads › a'))
        ->toEqual(new SharedDataset('rows', ['it combines', 'it mixes']))
        ->and($cache->sharedDataset('tests/RowsTest.php :: it combines › s'))->toBeNull();
});

it('names a test that passes a named dataset as any argument of one with call as a user of that dataset', function (): void {
    $project = temporaryDirectory();
    mkdir($project . '/tests');
    file_put_contents($project . '/tests/RowsTest.php', <<<'PHP'
        <?php
        dataset('rows', ['a' => [1]]);
        dataset('sizes', ['s' => [2]]);

        it('reads', fn (int $row) => expect($row)->toBeInt())->with('rows');
        it('combines', fn (int $size, int $row) => expect($size + $row)->toBeInt())->with('sizes', 'rows');
        PHP);
    $cache = new FingerprintCache($project);

    expect($cache->sharedDataset('tests/RowsTest.php :: it reads › a'))
        ->toEqual(new SharedDataset('rows', ['it combines']))
        ->and($cache->sharedDataset('tests/RowsTest.php :: it combines › s'))->toBeNull();
});

function declaresSingleTestCase(string $code): bool
{
    $project = temporaryDirectory();
    file_put_contents($project . '/ProbeTest.php', $code);

    return ContractFingerprints::declaresSingleTestCase($project . '/ProbeTest.php');
}

it('recognises a file that declares exactly one test case and no dataset', function (string $code): void {
    expect(declaresSingleTestCase($code))->toBeTrue();
})->with([
    'a Pest it' => ['<?php it(\'works\', function (): void { expect(1)->toBe(1); });'],
    'a Pest test inside describe' => ['<?php describe(\'group\', function (): void { it(\'works\', fn () => expect(1)->toBe(1)); });'],
    'a Pest test that reads the test case' => ['<?php it(\'works\', function (): void { test()->assertTrue(true); });'],
    'a Pest test with modifiers' => ['<?php test(\'works\', fn () => expect(1)->toBe(1))->group(\'fast\')->skip(false);'],
    'a PHPUnit method with the Test attribute' => ['<?php class ProbeTest { #[Test] public function works(): void {} }'],
    'a PHPUnit test method' => ['<?php class ProbeTest { public function testWorks(): void {} public function helper(): void {} }'],
    'a PHPUnit test that expects a mock call with arguments' => [
        '<?php class ProbeTest { public function testWorks(): void { $mock->shouldReceive("run")->with(1)->once(); mock(Foo::class)->with(2); } }',
    ],
]);

it('keeps a file in the coverage run when it may run more than one test case', function (string $code): void {
    expect(declaresSingleTestCase($code))->toBeFalse();
})->with([
    'a file that does not parse' => ['<?php it('],
    'a Pest describe block with a dataset' => ['<?php describe(\'g\', function (): void { it(\'a\', fn () => null); })->with([1, 2]);'],
    'a Pest test beside a loop that generates tests' => [
        '<?php it(\'a\', fn () => null); '
        . 'foreach ([1, 2] as $value) { it(\'b\' . $value, fn () => null); }',
    ],
    'a Pest test generated in a loop' => ['<?php foreach ([1, 2] as $value) { it(\'a\' . $value, fn () => null); }'],
    'a Pest test with a computed description' => ['<?php it($description, fn () => null);'],
    'a Pest test with a dataset' => ['<?php it(\'a\', fn (int $value) => null)->with([1, 2]);'],
    'a Pest test with a dataset it cannot resolve' => ['<?php it(\'a\', fn (int $value) => null)->with(fn () => [1, 2]);'],
    'a Pest test with a shared dataset' => ['<?php it(\'a\', fn (int $value) => null)->with(\'numbers\');'],
    'a Pest test with one dataset row' => ['<?php it(\'a\', fn (int $value) => null)->with([\'one\' => [1]]);'],
    'a PHPUnit test with an external data provider' => [
        '<?php class ProbeTest { #[DataProviderExternal(Rows::class, \'rows\')] public function testA(int $value): void {} }',
    ],
    'a PHPUnit test with the DataProvider attribute' => [
        '<?php class ProbeTest { #[DataProvider(\'rows\')] public function testA(int $value): void {} '
        . 'public static function rows(): array { return [[1], [2]]; } }',
    ],
    'a PHPUnit test with the dataProvider tag' => [
        '<?php class ProbeTest { /** @dataProvider rows */ public function testA(int $value): void {} '
        . 'public static function rows(): array { return [[1], [2]]; } }',
    ],
    'a PHPUnit test with the TestWith attribute' => [
        '<?php class ProbeTest { #[TestWith([1])] #[TestWith([2])] public function testA(int $value): void {} }',
    ],
    'a PHPUnit test with the testWith tag' => ['<?php class ProbeTest { /** @testWith [1] */ public function testA(int $value): void {} }'],
    'a repeated Pest test' => ['<?php it(\'a\', fn () => null)->repeat(3);'],
    'no test case' => ['<?php $value = 1;'],
    'two Pest tests' => ['<?php it(\'a\', fn () => null); it(\'b\', fn () => null);'],
    'two Pest tests with one description' => ['<?php it(\'a\', fn () => null); it(\'a\', fn () => null);'],
    'two PHPUnit test methods' => ['<?php class ProbeTest { public function testA(): void {} public function testB(): void {} }'],
]);

it('keeps a file that does not exist in the coverage run', function (): void {
    expect(ContractFingerprints::declaresSingleTestCase(temporaryDirectory() . '/MissingTest.php'))->toBeFalse();
});

function declaresNoTestCase(string $code): bool
{
    $project = temporaryDirectory();
    file_put_contents($project . '/ProbeTest.php', $code);

    return ContractFingerprints::declaresNoTestCase($project . '/ProbeTest.php');
}

it('recognises a file that declares no test case', function (string $code): void {
    expect(declaresNoTestCase($code))->toBeTrue();
})->with([
    'a class that extends nothing and has no test method' => ['<?php use App\\Name; final class ProbeTest { public function name(): string {} }'],
    'a declaration in a braced namespace' => ['<?php namespace App { enum ProbeTest { case One; } }'],
    'a declaration in a declare block' => ['<?php declare(ticks = 1) { enum ProbeTest { case One; } }'],
    'a function' => ['<?php namespace App; const NAME = \'Jane\'; function name(): string { return NAME; }'],
    'an empty file' => ['<?php'],
    'an enum' => ['<?php declare(strict_types = 1); namespace App; enum ProbeTest: string { case One = \'one\'; }'],
    'an interface' => ['<?php interface ProbeTest { public function name(): string; }'],
    'a trait' => ['<?php trait ProbeTest { public function testName(): void {} }'],
]);

it('keeps a file in the coverage run when it may declare a test case', function (string $code): void {
    expect(declaresNoTestCase($code))->toBeFalse();
})->with([
    'a call in a declare block' => ['<?php declare(ticks = 1) { registerTests(); }'],
    'a call in a namespace' => ['<?php namespace App { registerTests(); }'],
    'a call that may register tests' => ['<?php registerTests();'],
    'a class that may inherit test methods' => ['<?php class ProbeTest extends BaseTest {}'],
    'a class that may use test methods of a trait' => ['<?php class ProbeTest { use SharedTests; }'],
    'a file that does not parse' => ['<?php it('],
    'a file that includes a file with tests' => ['<?php require __DIR__ . \'/shared.php\';'],
    'a Pest architecture test' => ['<?php arch(\'no debug\')->expect(\'App\')->not->toUse([\'dd\']);'],
    'a Pest it' => ['<?php it(\'works\', fn () => null);'],
    'a Pest test generated in a loop' => ['<?php foreach ([1, 2] as $value) { it(\'a\' . $value, fn () => null); }'],
    'a PHPUnit method with the Test attribute' => ['<?php class ProbeTest { #[Test] public function works(): void {} }'],
    'a PHPUnit test method' => ['<?php class ProbeTest { public function testWorks(): void {} }'],
]);

it('asks whether the parent class is a test case only for a file that declares nothing else', function (
    string $code,
    bool $isTestCase,
    bool $declaresNoTestCase,
    bool $asked,
): void {
    $project = temporaryDirectory();
    file_put_contents($project . '/ProbeTest.php', $code);
    $files = new ArrayObject();

    $result = ContractFingerprints::declaresNoTestCase($project . '/ProbeTest.php', function (string $file) use ($files, $isTestCase): bool {
        $files->append($file);

        return !$isTestCase;
    });

    expect($result)->toBe($declaresNoTestCase)
        ->and($files->getArrayCopy())->toBe($asked ? [$project . '/ProbeTest.php'] : []);
})->with([
    'a class whose parent is a test case' => ['<?php final class ProbeTest extends BaseTest {}', true, false, true],
    'a class whose parent is no test case' => ['<?php final class ProbeTest extends ArrayObject {}', false, true, true],
    'a class with a parent beside a call' => ['<?php registerTests(); final class ProbeTest extends ArrayObject {}', false, false, false],
    'a class with a parent that has a test method' => [
        '<?php final class ProbeTest extends ArrayObject { public function testA(): void {} }',
        false,
        false,
        false,
    ],
    'a class with a parent that uses a trait' => [
        '<?php final class ProbeTest extends ArrayObject { use SharedTests; }',
        false,
        false,
        false,
    ],
    'a class without a parent' => ['<?php final class ProbeTest {}', false, true, false],
]);

it('keeps a file that does not exist in the coverage run as one that may declare a test case', function (): void {
    expect(ContractFingerprints::declaresNoTestCase(temporaryDirectory() . '/MissingTest.php'))->toBeFalse();
});

it('gives a non-literal argument of a call that is no assertion the token of its position', function (string $code, array $expected): void {
    $statements = new ParserFactory()->createForHostVersion()->parse('<?php ' . $code);

    expect(TokenCollector::collect($statements))->toEqual($expected);
})->with([
    'call of a variable' => [
        '$store($id);',
        ['function:$store' => 1, 'in:function:$store#0/non-literal' => 1, 'in:function:$store#0/variable:id' => 1],
    ],
    'call that an assertion reads' => [
        'expect(roleOf($user))->toBeTrue();',
        [
            'expect:function:roleOf/call:toBeTrue' => 1,
            'function:expect' => 1,
            'function:roleOf' => 1,
            'in:function:roleOf#0/non-literal' => 1,
            'in:function:roleOf#0/variable:user' => 1,
            'read:function:roleOf' => 1,
            'read:in:function:roleOf#0/non-literal' => 1,
            'read:in:function:roleOf#0/variable:user' => 1,
        ],
    ],
    'call that wraps a variable' => [
        'store(strtoupper($email));',
        [
            'function:store' => 1,
            'function:strtoupper' => 1,
            'in:function:store#0/function:strtoupper#0/non-literal' => 1,
            'in:function:store#0/function:strtoupper#0/variable:email' => 1,
            'in:function:store#0/non-literal' => 1,
        ],
    ],
    'literal, constant, list, map and enum case read' => [
        'store(1, Size::Large, [$id], [\'key\' => $id], Size::Large->value);',
        [
            'function:store' => 1,
            'in:function:store#0/value:1' => 1,
            'in:function:store#1/const:Size::Large' => 1,
            'in:function:store#2/value:list-item' => 1,
            'in:function:store#2/value:list-item/element:variable:id' => 1,
            'in:function:store#3/key:value:\'key\'' => 1,
            'in:function:store#3/value:\'key\'/element:variable:id' => 1,
            'in:function:store#4/const:Size::Large->value' => 1,
        ],
    ],
    'named argument' => [
        'store(enabled: $flag);',
        ['function:store' => 1, 'in:function:store#enabled/non-literal' => 1, 'in:function:store#enabled/variable:flag' => 1],
    ],
    'new expression' => ['store(new Money());', ['function:store' => 1, 'new:Money' => 1, 'in:function:store#0/non-literal' => 1]],
    'Pest assertion' => [
        'expect($actual)->toBe($expected);',
        [
            'expect:variable:actual/call:toBe' => 1,
            'function:expect' => 1,
            'in:expect:variable:actual/call:toBe#0/variable:expected' => 1,
            'in:function:expect#0/variable:actual' => 1,
        ],
    ],
    'PHPUnit assertion' => [
        '$this->assertSame($expected, $actual);',
        [
            'expect:variable:actual/call:assertSame' => 1,
            'in:expect:variable:actual/call:assertSame#0/variable:expected' => 1,
            'in:expect:variable:actual/call:assertSame#1/variable:actual' => 1,
        ],
    ],
    'property' => [
        '$campaign->add($campaign->id);',
        ['call:add' => 1, 'in:call:add#0/non-literal' => 1, 'in:call:add#0/variable:campaign/property:id' => 1],
    ],
    'variable' => ['store($id);', ['function:store' => 1, 'in:function:store#0/non-literal' => 1, 'in:function:store#0/variable:id' => 1]],
]);

it('lists no non-literal or name token of an argument of a call that the token list names already', function (): void {
    $difference = [
        'function:store',
        'in:function:store#0/non-literal',
        'in:function:store#0/property:enShop',
        'loop:call:Batch::import',
        'in:call:Batch::import#1/non-literal',
        'in:call:Batch::import#1/variable:rows',
        'in:function:store#1/function:wrap#0/non-literal',
        'in:function:load#0/non-literal',
        'value:1',
    ];

    expect(NonLiteralArguments::withoutImplied($difference, $difference))->toBe([
        'function:store',
        'loop:call:Batch::import',
        'in:function:store#1/function:wrap#0/non-literal',
        'in:function:load#0/non-literal',
        'value:1',
    ]);
});

it('names the variable or the property that an argument of a call or of an assertion passes', function (string $code, array $expected): void {
    $statements = new ParserFactory()->createForHostVersion()->parse('<?php ' . $code);

    expect(array_keys(TokenCollector::collect($statements)))->toEqualCanonicalizing($expected);
})->with([
    'enum case value in an array passed to a PHPUnit assertion' => [
        '$this->assertSame([Status::Active->value => 1], $result);',
        [
            'expect:variable:result/call:assertSame',
            'in:expect:variable:result/call:assertSame#0/key:const:Status::Active->value',
            'in:expect:variable:result/call:assertSame#0/const:Status::Active->value/value:1',
            'in:expect:variable:result/call:assertSame#1/variable:result',
        ],
    ],
    'enum case value in an operator passed to the code under test' => [
        'connect(Status::Active->value . $suffix);',
        [
            'function:connect',
            'in:function:connect#0/non-literal',
            'in:function:connect#0/operator:concat',
            'in:function:connect#0/operator:concat#1/operand:variable:suffix',
            'const:Status::Active->value',
        ],
    ],
    'nullsafe property passed to the code under test' => [
        'connect($shop?->url);',
        ['function:connect', 'in:function:connect#0/non-literal', 'in:function:connect#0/variable:shop/property:url'],
    ],
    'property as an array key passed to a Pest assertion' => [
        'expect(linksOf())->toBe([$subscriber->email => [\'a\' => 1]]);',
        [
            'expect:function:linksOf/call:toBe',
            'function:expect',
            'function:linksOf',
            'in:expect:function:linksOf/call:toBe#0/element:variable:subscriber/property:email',
            'in:expect:function:linksOf/call:toBe#0/variable:subscriber/property:email/key:value:\'a\'',
            'in:expect:function:linksOf/call:toBe#0/variable:subscriber/property:email/value:\'a\'/value:1',
            'read:function:linksOf',
        ],
    ],
    'property as an array key with a property of another object as its value' => [
        'store([$a->id => $b->id]);',
        [
            'function:store',
            'in:function:store#0/element:variable:a/property:id',
            'in:function:store#0/variable:a/property:id/element:variable:b/property:id',
        ],
    ],
    'property cast passed to the code under test' => [
        'connect((int) $this->enShop);',
        [
            'function:connect',
            'in:function:connect#0/non-literal',
            'in:function:connect#0/variable:this/property:enShop',
            'in:function:connect#0/cast:int',
        ],
    ],
    'property interpolated in a string passed to the code under test' => [
        'store("tag_{$campaign->name}");',
        [
            'function:store',
            'in:function:store#0/non-literal',
            'in:function:store#0/operator:interpolatedstring',
            'in:function:store#0/operator:interpolatedstring#0/value:\'tag_\'',
            'in:function:store#0/operator:interpolatedstring#1/operand:variable:campaign/property:name',
            'value:\'tag_\'',
        ],
    ],
    'property joined to a string passed to a PHPUnit assertion' => [
        '$this->assertSame(\'a\' . $x->title, $y);',
        [
            'expect:variable:y/call:assertSame',
            'in:expect:variable:y/call:assertSame#0/operator:concat',
            'in:expect:variable:y/call:assertSame#0/operator:concat#0/value:\'a\'',
            'in:expect:variable:y/call:assertSame#0/operator:concat#1/operand:variable:x/property:title',
            'in:expect:variable:y/call:assertSame#1/variable:y',
            'value:\'a\'',
        ],
    ],
    'property of a call result passed to the code under test' => [
        'connect($shop->current()->url);',
        ['call:current', 'function:connect', 'in:function:connect#0/non-literal', 'in:function:connect#0/property:url'],
    ],
    'property of a property passed to the code under test' => [
        'connect($this->shop->url);',
        ['function:connect', 'in:function:connect#0/non-literal', 'in:function:connect#0/variable:this/property:shop/property:url'],
    ],
    'property of a variable passed by name' => [
        'articlesFor(articleId: $article->post_id);',
        [
            'function:articlesFor',
            'in:function:articlesFor#articleId/non-literal',
            'in:function:articlesFor#articleId/variable:article/property:post_id',
        ],
    ],
    'property passed to the code under test' => [
        'connect($this->enShop);',
        ['function:connect', 'in:function:connect#0/non-literal', 'in:function:connect#0/variable:this/property:enShop'],
    ],
    'static property of a class held in a variable passed to the code under test' => [
        'connect($class::$enShop);',
        ['function:connect', 'in:function:connect#0/non-literal', 'in:function:connect#0/variable:class/property:enShop'],
    ],
    'static property passed to the code under test' => [
        'connect(self::$enShop);',
        ['function:connect', 'in:function:connect#0/non-literal', 'in:function:connect#0/property:self::enShop'],
    ],
    'variable and an element read joined by operators inside an array passed to the code under test' => [
        'store([\'k\' => $a . $b], $rows[0] . \'x\');',
        [
            'function:store',
            'in:function:store#0/key:value:\'k\'',
            'in:function:store#0/value:\'k\'/operator:concat',
            'in:function:store#0/value:\'k\'/operator:concat#0/element:operand:variable:a',
            'in:function:store#0/value:\'k\'/operator:concat#1/element:operand:variable:b',
            'in:function:store#1/non-literal',
            'in:function:store#1/operator:concat',
            'in:function:store#1/operator:concat#0/operand:element:variable:rows',
            'in:function:store#1/operator:concat#1/value:\'x\'',
            'value:0',
            'value:\'x\'',
        ],
    ],
    'variable and property joined by operators passed to the code under test' => [
        'store($prefix . $campaign->title . \'_\');',
        [
            'function:store',
            'in:function:store#0/non-literal',
            'in:function:store#0/operator:concat',
            'in:function:store#0/operator:concat#0/operator:concat',
            'in:function:store#0/operator:concat#0/operator:concat#0/operand:variable:prefix',
            'in:function:store#0/operator:concat#0/operator:concat#1/operand:variable:campaign/property:title',
            'in:function:store#0/operator:concat#1/value:\'_\'',
            'value:\'_\'',
        ],
    ],
    'variable and property passed to a PHPUnit assertion' => [
        '$this->assertSame($this->redisConnection, $connection);',
        [
            'expect:variable:connection/call:assertSame',
            'in:expect:variable:connection/call:assertSame#0/variable:this/property:redisConnection',
            'in:expect:variable:connection/call:assertSame#1/variable:connection',
        ],
    ],
    'variable in a nested array passed to a PHPUnit assertion' => [
        '$this->assertSame([\'a\' => [\'b\' => $id]], $result);',
        [
            'expect:variable:result/call:assertSame',
            'in:expect:variable:result/call:assertSame#0/value:\'a\'/value:\'b\'/element:variable:id',
            'in:expect:variable:result/call:assertSame#0/key:value:\'a\'',
            'in:expect:variable:result/call:assertSame#0/value:\'a\'/key:value:\'b\'',
            'in:expect:variable:result/call:assertSame#1/variable:result',
        ],
    ],
    'variable inside a short ternary passed to the code under test' => [
        'store($name ?: \'none\');',
        [
            'function:store',
            'in:function:store#0/non-literal',
            'in:function:store#0/operator:ternary',
            'in:function:store#0/operator:ternary#0/operand:variable:name',
            'in:function:store#0/operator:ternary#2/value:\'none\'',
            'value:\'none\'',
        ],
    ],
    'variable passed to a Pest assertion' => [
        'expect(linksOf($account))->toContain($canvaUserId);',
        [
            'expect:function:linksOf/call:toContain',
            'function:expect',
            'function:linksOf',
            'in:expect:function:linksOf/call:toContain#0/variable:canvaUserId',
            'in:function:linksOf#0/non-literal',
            'in:function:linksOf#0/variable:account',
            'read:function:linksOf',
            'read:in:function:linksOf#0/non-literal',
            'read:in:function:linksOf#0/variable:account',
        ],
    ],
    'variables and a property inside a ternary passed to the code under test' => [
        'store($primary ? $this->enShop : $fallback);',
        [
            'function:store',
            'in:function:store#0/non-literal',
            'in:function:store#0/operator:ternary',
            'in:function:store#0/operator:ternary#0/operand:variable:primary',
            'in:function:store#0/operator:ternary#1/operand:variable:this/property:enShop',
            'in:function:store#0/operator:ternary#2/operand:variable:fallback',
        ],
    ],
    'variables inside a unary operator passed to the code under test' => [
        'store(-$debit, +$credit, !$active, ~$mask);',
        [
            'function:store',
            'in:function:store#0/non-literal',
            'in:function:store#0/operator:unaryminus',
            'in:function:store#0/operator:unaryminus#0/operand:variable:debit',
            'in:function:store#1/non-literal',
            'in:function:store#1/operator:unaryplus',
            'in:function:store#1/operator:unaryplus#0/operand:variable:credit',
            'in:function:store#2/non-literal',
            'in:function:store#2/operator:booleannot',
            'in:function:store#2/operator:booleannot#0/operand:variable:active',
            'in:function:store#3/non-literal',
            'in:function:store#3/operator:bitwisenot',
            'in:function:store#3/operator:bitwisenot#0/operand:variable:mask',
        ],
    ],
]);

it('tells an assertion from the code under test by the call a name token belongs to', function (string $token, bool $isAssertion): void {
    expect(TokenCollector::isAssertionToken($token))->toBe($isAssertion);
})->with([
    'operator in an argument of an assertion' => ['in:expect:function:f/call:toBe#0/operator:ternary', true],
    'property of an object passed to an assertion' => ['in:expect:function:linksOf/call:toContain#0/variable:a/property:id', true],
    'variable passed to an assertion' => ['in:expect:function:linksOf/call:toContain#0/variable:canvaUserId', true],
    'variable passed to the code under test whose name starts like an assertion' => ['in:function:store#0/variable:expected', false],
]);

it('gives a cast a token for its type next to the tokens of its expression', function (string $code, array $expected): void {
    $statements = new ParserFactory()->createForHostVersion()->parse('<?php ' . $code);

    expect(array_keys(TokenCollector::collect($statements)))->toEqualCanonicalizing($expected);
})->with([
    'float cast written as double' => ['(double) \'1.5\';', ['cast:float', 'in:cast:float/value:\'1.5\'']],
    'integer cast written as integer' => ['(integer) \'5\';', ['cast:int', 'in:cast:int/value:\'5\'']],
    'object cast of a map passed to the code under test' => [
        'store((object) [\'code\' => null]);',
        [
            'function:store',
            'in:function:store#0/non-literal',
            'in:function:store#0/cast:object',
            'in:function:store#0/cast:object/key:value:\'code\'',
            'in:function:store#0/cast:object/value:\'code\'/value:null',
        ],
    ],
    'string cast as the subject of an assertion' => [
        'expect((string) $response->body())->toBe(\'x\');',
        [
            'function:expect',
            'expect:cast:string/variable:response/call:body/call:toBe',
            'in:expect:cast:string/variable:response/call:body/call:toBe#0/value:\'x\'',
            'in:function:expect#0/cast:string',
            'read:in:function:expect#0/cast:string',
            'call:body',
            'read:call:body',
        ],
    ],
]);

it('orders the casts in a list by their source, like other composite elements', function (string $code, string $orderToken): void {
    $statements = new ParserFactory()->createForHostVersion()->parse('<?php ' . $code);

    expect(TokenCollector::collect($statements))->toHaveKey($orderToken, 1);
})->with([
    'float cast printed as the type its cast token names' => ['store([(float) $a, (int) $b]);', 'in:function:store#0/items:(float) $a>(int) $b'],
    'object and integer casts' => ['store([(object) [\'a\' => 1], (int) $id]);', 'in:function:store#0/items:(object) [\'a\' => 1]>(int) $id'],
]);

it('names a row whose name repeats in its dataset the way Pest numbers it (#180)', function (): void {
    $fingerprints = fingerprintsOf(
        "<?php\nit('checks', function (string \$value): void {\n    expect(check(\$value))->toBeTrue();\n})->with(['a', 'a', 'b', 'a']);\n",
    );

    expect(array_keys($fingerprints))->toBe([
        'it checks › (\'a\') #1',
        'it checks › (\'a\') #2',
        'it checks › (\'b\')',
        'it checks › (\'a\') #3',
    ]);
});

it('leaves a combined row unresolved when its row name repeats in its dataset (#180)', function (): void {
    $fingerprints = fingerprintsOf(
        "<?php\nit('checks', function (string \$value, int \$limit): void {\n    expect(check(\$value, \$limit))->toBeTrue();\n})"
            . "->with(['a', 'a', 'b'])->with(['one' => [1]]);\n",
    );

    expect(array_keys($fingerprints))->toBe(['it checks › (\'b\') / dataset "one']);
});

it('names a PHPUnit data provider row without a string key by the counter PHPUnit uses (#182)', function (string $provider, array $expected): void {
    $fingerprints = fingerprintsOf(<<<PHP
        <?php
        final class ProbeTest extends PHPUnit\Framework\TestCase
        {
            public static function rows(): iterable
            {
                {$provider}
            }

            #[PHPUnit\Framework\Attributes\DataProvider('rows')]
            public function testRows(int \$value): void
            {
                \$this->assertSame(1, check(\$value));
            }
        }
        PHP);

    expect(array_keys($fingerprints))->toBe($expected);
})->with([
    'a key the analysis cannot read stops the counter' => [
        'return [[1], self::KEY => [2], [3]];',
        ['testRows › 0'],
    ],
    'array with keys of every kind' => [
        'return [[1], \'named\' => [2], [3], 7 => [4], \'8\' => [5]];',
        ['testRows › 0', 'testRows › named', 'testRows › 1', 'testRows › 2', 'testRows › 3'],
    ],
    'generator of top-level yields' => [
        "yield [1];\n        yield 'named' => [2];\n        yield [3];",
        ['testRows › 0', 'testRows › named', 'testRows › 1'],
    ],
    'generator with a loop' => [
        "foreach ([1, 2] as \$value) {\n            yield [\$value];\n        }",
        ['testRows'],
    ],
]);

/**
 * @return list<string>
 */
function fingerprintClassesExcept(string ...$exempt): array
{
    $paths = glob(dirname(__DIR__, 2) . '/src/Fingerprint/*.php');

    if ($paths === false || $paths === []) {
        throw new RuntimeException('No class found in src/Fingerprint.');
    }

    return array_values(array_diff(array_map(static fn (string $path): string => basename($path, '.php'), $paths), $exempt));
}

/**
 * @param \Closure(\PhpParser\Node): bool $matches
 * @return list<int>
 */
function matchingLinesOf(string $class, Closure $matches): array
{
    $path = dirname(__DIR__, 2) . '/src/Fingerprint/' . $class . '.php';
    $source = file_get_contents($path);

    if ($source === false) {
        throw new RuntimeException('Cannot read ' . $path);
    }

    $statements = new ParserFactory()->createForHostVersion()->parse($source) ?? [];

    return array_values(array_map(static fn (Node $node): int => $node->getStartLine(), new NodeFinder()->find($statements, $matches)));
}

function callsFunction(Node $node, string ...$functions): bool
{
    return $node instanceof FuncCall && $node->name instanceof Name && in_array($node->name->toLowerString(), $functions, strict: true);
}

it('resolves dataset rows without evaluating, loading or reflecting a name of the analysed source (#184)', function (string $class): void {
    expect(matchingLinesOf($class, static fn (Node $node): bool => $node instanceof Eval_
        || $node instanceof Include_
        || callsFunction($node, 'call_user_func', 'iterator_to_array', 'constant', 'defined', 'class_exists', 'enum_exists', 'function_exists')
        || ($node instanceof StaticCall && $node->name instanceof Identifier && in_array($node->name->toLowerString(), ['from', 'tryfrom'], strict: true))
        || (($node instanceof New_ || $node instanceof StaticCall) && $node->class instanceof Name
            && str_starts_with($node->class->getLast(), 'Reflection'))))->toBe([]);
})->with(static fn (): array => fingerprintClassesExcept('AssertionSubject'));

it(
    'opens no file but the parsed test file and the root-bounded project class declarations while it resolves dataset rows (#184)',
    function (string $class): void {
        expect(matchingLinesOf($class, static fn (Node $node): bool => $node instanceof Include_
            || callsFunction(
                $node,
                'file_get_contents',
                'fopen',
                'file',
                'readfile',
                'parse_ini_file',
                'simplexml_load_file',
                'glob',
                'scandir',
                'opendir',
            )
            || ($node instanceof New_ && $node->class instanceof Name && in_array($node->class->getLast(), ['SplFileObject', 'Finder'], strict: true))))
            ->toBe([]);
    },
)->with(static fn (): array => fingerprintClassesExcept('ContractFingerprints', 'ClassDeclarations'));
