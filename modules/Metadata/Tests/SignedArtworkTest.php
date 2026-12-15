<?php

declare(strict_types=1);

namespace Modules\Metadata\Tests;

use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Test\TestResponse;
use Config\Encryption;
use Modules\Browse\Tests\Support\ApiTestCase;
use Modules\Catalog\Services\NoArtwork;
use Modules\Identity\Services\AccountService;

/**
 * Pictures for apps: an address signed for one account and one picture, served
 * without a sign-in and checked again on every request.
 *
 * @internal
 */
final class SignedArtworkTest extends ApiTestCase
{
    public function testASignedAddressDeliversThePicture(): void
    {
        $movie = $this->movie('Heat');
        $this->picture($movie['id'], 'poster');
        $address = $this->addressOf($movie['id'], $this->ana);

        $this->assertStringStartsWith('/artwork/pmsa_', $address);

        foreach (['GET', 'HEAD'] as $method) {
            $response = $this->picked($address, $method);

            $response->assertStatus(200);
            $this->assertStringStartsWith('/_cache/artwork/', $this->headerOf($response, 'X-Accel-Redirect'));
            $this->assertSame('image/png', $this->headerOf($response, 'Content-Type'));
            // Signed at noon, the address is good for 36 hours.
            $this->assertSame('private, max-age=86400', $this->headerOf($response, 'Cache-Control'));
            $this->assertSame('*', $this->headerOf($response, 'Access-Control-Allow-Origin'));
            $this->assertSame([], $response->response()->getCookies());
            $this->assertSame([], $this->tokenSession);
        }
    }

    public function testACopyIsNotKeptLongerThanTheAddressWorks(): void
    {
        $movie = $this->movie('Heat');
        $this->picture($movie['id'], 'poster');
        $address = $this->addressOf($movie['id'], $this->ana);

        // From noon on the 5th to a hundred seconds before the 7th.
        $this->travel(36 * 3600 - 100);

        $this->assertSame('private, max-age=100', $this->headerOf($this->picked($address), 'Cache-Control'));
    }

    public function testAnAuthorizationHeaderIsNotLookedAt(): void
    {
        $movie = $this->movie('Heat');
        $this->picture($movie['id'], 'poster');
        $address = $this->addressOf($movie['id'], $this->ana);

        $this->bearer('nonsense', 'GET', ltrim($address, '/'))->assertStatus(200);
    }

    public function testAnotherLibrarysPictureIs404(): void
    {
        $theirs     = $this->movie('Hard Day', $this->bobs);
        $image      = $this->picture($theirs['id'], 'poster');
        $collection = $this->collection('Hard Collection', [$theirs['id']]);
        $cover      = $this->collectionPicture($collection, 'poster');

        foreach ([$image, $cover] as $id) {
            $this->assertNoPicture($this->signed($id, $this->ana));
            $this->picked($this->signed($id, $this->bob))->assertStatus(200);
            $this->picked($this->signed($id, $this->admin))->assertStatus(200);
        }
    }

    public function testAccessIsCheckedAgain(): void
    {
        $movie  = $this->movie('Heat');
        $own    = $this->signed($this->picture($movie['id'], 'poster'), $this->ana);
        $theirs = $this->movie('Hard Day', $this->bobs);
        $image  = $this->picture($theirs['id'], 'poster');
        $shared = $this->signed($image, $this->ana);

        service('accessGrants')->add((int) $this->ana->id, [['scope' => 'library', 'scope_id' => $this->bobs->id]], null, null, 'test');
        $this->picked($shared)->assertStatus(200);

        foreach (service('accessGrants')->all((int) $this->ana->id) as $grant) {
            if ($grant['scope'] === 'library' && (int) $grant['scope_id'] === $this->bobs->id) {
                service('accessGrants')->revoke((int) $this->admin->id, (int) $grant['id']);
            }
        }

        $this->assertNoPicture($shared);

        $this->picked($own)->assertStatus(200);
        service('accounts')->disable((int) $this->admin->id, (int) $this->ana->id);
        $this->assertNoPicture($own);
    }

    public function testTheAdministratorRoleIsReadNow(): void
    {
        $second = $this->createAccount('second', AccountService::ROLE_ADMIN);
        $theirs = $this->movie('Hard Day', $this->bobs);
        $signed = $this->signed($this->picture($theirs['id'], 'poster'), $this->admin);

        $this->picked($signed)->assertStatus(200);
        service('accounts')->setRole((int) $second->id, (int) $this->admin->id, AccountService::ROLE_MEMBER);

        $this->assertNoPicture($signed);
    }

    public function testASuspendedAdministratorsAddressStopsWorking(): void
    {
        $second = $this->createAccount('second', AccountService::ROLE_ADMIN);
        $movie  = $this->movie('Heat');
        $signed = $this->signed($this->picture($movie['id'], 'poster'), $second);

        $this->picked($signed)->assertStatus(200);
        service('members')->suspend((int) $this->admin->id, (int) $second->id);

        $this->assertNoPicture($signed);
    }

    public function testBadValuesAre404WithCors(): void
    {
        $movie = $this->movie('Heat');
        $image = $this->picture($movie['id'], 'poster');
        $good  = $this->signed($image, $this->ana);
        $last  = str_ends_with($good, '0') ? '1' : '0';

        foreach (
            [
            '/artwork/x',
            '/artwork/pmsa_',
            "/artwork/{$image}",
            '/artwork/pmsa_' . str_repeat('9', 30) . "_{$this->ana->id}_9999999999_" . str_repeat('a', 64),
            substr($good, 0, -1) . $last,
            // Signed, but for nothing that exists.
            $this->signed(999999, $this->ana),
            '/artwork/' . service('artworkSignature')->sign($image, 999999),
            ] as $address
        ) {
            $this->assertNoPicture($address);
        }

        $this->picked($good)->assertStatus(200);
        $this->travel(36 * 3600);
        $this->assertNoPicture($good);
    }

    public function testAPictureThatIsNoLongerStoredIs404(): void
    {
        $movie = $this->movie('Heat');
        $good  = $this->signed($this->picture($movie['id'], 'poster'), $this->ana);

        service('artworkStore')->delete($this->db->table('images')->get()->getRowArray()['local_name']);

        $this->assertNoPicture($good);
    }

    public function testWithoutAKeyThereIsNoAddressAndNothingIsServed(): void
    {
        $movie = $this->movie('Heat');
        $good  = $this->signed($this->picture($movie['id'], 'poster'), $this->ana);

        config(Encryption::class)->key = '';
        // ApiTestCase sets a key once, in setUp; the service is made anew per request.
        $this->assertNoPicture($good);
        $this->assertNull(service('titleArtwork')->signed('/images/1', (int) $this->ana->id));
    }

    public function testOnlyThePicturesOfTheCatalogAreSigned(): void
    {
        $artwork = service('titleArtwork');

        foreach (['', '/images/', '/images/x', '/images/1/2', '/images/-1', "/images/1\n", 'images/1', '/assets/img/1.png', 'https://example.test/images/1'] as $address) {
            $this->assertNull($artwork->signed($address, (int) $this->ana->id), $address);
        }

        $this->assertNull((new NoArtwork())->signed('/images/1', (int) $this->ana->id));
    }

    public function testPreflightNeedsNoSignIn(): void
    {
        $response = $this->anonymous('OPTIONS', 'artwork/anything');

        $response->assertStatus(204);
        $this->assertSame('*', $this->headerOf($response, 'Access-Control-Allow-Origin'));
        $this->assertSame([], $response->response()->getCookies());
    }

    public function testImagesStillNeedsASession(): void
    {
        $movie = $this->movie('Heat');
        $image = $this->picture($movie['id'], 'poster');

        $this->anonymous('GET', "images/{$image}")->assertRedirectTo(site_url('login'));
        $this->bearer($this->device($this->ana), 'GET', "images/{$image}")->assertRedirectTo(site_url('login'));
    }

    private function signed(int $imageId, User $account): string
    {
        return (string) service('titleArtwork')->signed('/images/' . $imageId, (int) $account->id);
    }

    /** As the API will: the address the catalog gives, signed for the account. */
    private function addressOf(int $titleId, User $account): string
    {
        $artwork = service('titleArtwork');

        return (string) $artwork->signed($artwork->urls([$titleId], 'poster')[$titleId], (int) $account->id);
    }

    private function picked(string $address, string $method = 'GET'): TestResponse
    {
        return $this->anonymous($method, ltrim($address, '/'));
    }

    private function assertNoPicture(string $address): void
    {
        $response = $this->picked($address);

        $response->assertStatus(404);
        $this->assertSame('*', $this->headerOf($response, 'Access-Control-Allow-Origin'), $address);
        $this->assertFalse($response->response()->hasHeader('X-Accel-Redirect'), $address);
        $this->assertSame([], $response->response()->getCookies(), $address);
    }

    private function headerOf(TestResponse $response, string $name): string
    {
        return $response->response()->getHeaderLine($name);
    }
}
