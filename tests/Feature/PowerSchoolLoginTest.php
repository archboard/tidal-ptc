<?php

use App\Enums\UserType;
use App\Http\Controllers\Auth\PowerSchoolOpenIdLoginController;
use App\Models\User;
use App\SisProviders\PowerSchoolProvider;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Http;

use function Pest\Laravel\mock;
use function Pest\Laravel\partialMock;

beforeEach(function () {
    $this->tenant->update(['sis_config' => [
        'url' => 'https://ps.test',
        'client_id' => 'ps-client',
        'client_secret' => 'ps-secret',
    ]]);
});

function powerSchoolUser(UserType $type, int $dcid): User
{
    return User::factory()->for(test()->tenant)->create([
        'user_type' => $type,
        'sis_key' => $type->getSisKeyFromSisId($dcid),
    ]);
}

function expectSisSync(User $user): void
{
    $provider = mock(PowerSchoolProvider::class);
    $provider->shouldReceive('configured')->andReturnTrue();
    $provider->shouldReceive('syncUser')->once()->withArgs(fn (User $synced) => $synced->is($user));
}

function acceptOpenIdSignature(): void
{
    // Verifying the signature calls PowerSchool outside Laravel's HTTP client
    partialMock(PowerSchoolOpenIdLoginController::class)
        ->shouldAllowMockingProtectedMethods()
        ->shouldReceive('authVerified')->once()->andReturnTrue();
}

function openIdAssertionUrl(string $server, array $attributes = []): string
{
    $fields = [
        'op_endpoint' => "$server/oid/op",
        'claimed_id' => "$server/oid/guardian/1",
        'identity' => "$server/oid/guardian/1",
        'return_to' => url('/auth/powerschool/openid/verify'),
        'response_nonce' => now()->toIso8601ZuluString().'abc',
    ];

    $types = ['usertype' => 'type', 'dcid' => 'id', 'usersDCID' => 'usersDCID', 'email' => 'email'];

    foreach ($attributes as $name => $value) {
        $fields["ext1.type.$name"] = "http://powerschool.com/entity/{$types[$name]}";
        $fields["ext1.value.$name"] = $value;
    }

    $fields += ['ns' => 'http://specs.openid.net/auth/2.0', 'mode' => 'id_res', 'signed' => implode(',', array_keys($fields)), 'sig' => 'sig'];

    return '/auth/powerschool/openid/verify?'.http_build_query(
        array_combine(array_map(fn (string $name) => "openid.$name", array_keys($fields)), $fields)
    );
}

it('logs in with OpenID Connect through the tenant PowerSchool server', function () {
    $user = powerSchoolUser(UserType::staff, 42);
    expectSisSync($user);

    $privateKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    $rsa = openssl_pkey_get_details($privateKey)['rsa'];
    $idToken = null;
    Http::preventStrayRequests();
    Http::fake([
        'https://ps.test/oauth2/.well-known/openid-configuration' => Http::response([
            'issuer' => 'https://ps.test/oauth2',
            'authorization_endpoint' => 'https://ps.test/oauth2/authorize.action',
            'token_endpoint' => 'https://ps.test/oauth2/token.action',
            'jwks_uri' => 'https://ps.test/oauth2/jwks',
            'scopes_supported' => ['openid', 'email'],
        ]),
        'https://ps.test/oauth2/token.action' => function () use (&$idToken) {
            return Http::response(['id_token' => $idToken]);
        },
        'https://ps.test/oauth2/jwks' => Http::response(['keys' => [[
            'kty' => 'RSA', 'kid' => 'k1', 'use' => 'sig', 'alg' => 'RS256',
            'n' => JWT::urlsafeB64Encode($rsa['n']), 'e' => JWT::urlsafeB64Encode($rsa['e']),
        ]]]),
    ]);

    $location = $this->get('/auth/powerschool/oidc/authenticate')->headers->get('Location');
    parse_str(parse_url($location, PHP_URL_QUERY), $query);
    $idToken = JWT::encode([
        'iss' => 'https://ps.test/oauth2',
        'aud' => 'ps-client',
        'sub' => 'teacher-42',
        'iat' => time(),
        'exp' => time() + 60,
        'nonce' => $query['nonce'],
        'persona' => 'teacher',
        'ps_dcid' => 42,
        'email' => 'Ada@Example.com',
    ], $privateKey, 'RS256', 'k1');

    $this->get('/auth/powerschool/oidc?'.http_build_query(['code' => 'code-1', 'state' => $query['state']]))
        ->assertRedirect('/');

    expect($location)->toStartWith('https://ps.test/oauth2/authorize.action?')
        ->and($query['client_id'])->toBe('ps-client')
        ->and($user->fresh()->email)->toBe('ada@example.com');
    $this->assertAuthenticatedAs($user);
});

it('logs in a guardian with the attributes PowerSchool signed over OpenID', function () {
    $user = powerSchoolUser(UserType::guardian, 7);
    expectSisSync($user);
    acceptOpenIdSignature();

    $this->get(openIdAssertionUrl('https://ps.test', [
        'usertype' => 'guardian',
        'dcid' => '7',
        'email' => 'Parent@Example.com',
    ]))->assertRedirect('/');

    $this->assertAuthenticatedAs($user);
    expect($user->fresh()->email)->toBe('parent@example.com');
});

it('logs in staff over OpenID by usersDCID and not dcid', function () {
    $user = powerSchoolUser(UserType::staff, 42);
    powerSchoolUser(UserType::staff, 7);
    acceptOpenIdSignature();

    $this->get(openIdAssertionUrl('https://ps.test', [
        'usertype' => 'staff',
        'dcid' => '7',
        'usersDCID' => '42',
        'email' => 'ada@example.com',
    ]))->assertRedirect('/');

    $this->assertAuthenticatedAs($user);
});

it('refuses OpenID sign-in without the id for the user type', function (UserType $type, array $attributes) {
    powerSchoolUser($type, 7);
    acceptOpenIdSignature();

    $this->get(openIdAssertionUrl('https://ps.test', $attributes))->assertForbidden();

    $this->assertGuest();
    $this->assertDatabaseCount('users', 1);
})->with([
    'staff without usersDCID' => [UserType::staff, ['usertype' => 'staff', 'dcid' => '7']],
    'staff with a blank usersDCID' => [UserType::staff, ['usertype' => 'staff', 'dcid' => '7', 'usersDCID' => '']],
    'guardian without dcid' => [UserType::guardian, ['usertype' => 'guardian', 'usersDCID' => '7']],
]);

it('refuses OpenID from a server other than the tenant PowerSchool', function (string $url) {
    $this->get($url)->assertForbidden();

    $this->assertGuest();
})->with([
    'starting sign-in' => fn () => '/auth/powerschool/openid?'.http_build_query(['openid_identifier' => 'https://evil.test/oid/guardian/1']),
    'returning from sign-in' => fn () => openIdAssertionUrl('https://evil.test', ['usertype' => 'guardian', 'dcid' => '7']),
]);
