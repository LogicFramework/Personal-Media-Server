<?php

declare(strict_types=1);

namespace Modules\Browse\Tests\Support;

use CodeIgniter\Shield\Entities\User;
use Config\Encryption;
use Config\Services;
use Modules\Identity\Tests\Support\SendsDeviceRequests;

/**
 * The API as an app with a device token uses it, with pictures to hand out.
 */
abstract class ApiTestCase extends BrowseTestCase
{
    use SendsDeviceRequests;

    /** A 1x1 PNG. */
    private const PIXEL = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        parent::setUp();

        config(Encryption::class)->key = str_repeat('k', 32);
    }

    protected function freshServices(): void
    {
        parent::freshServices();

        foreach (['settings', 'artworkStore', 'artworkSignature', 'artworkAccess'] as $name) {
            Services::resetSingle($name);
        }
    }

    /** The token of a new device of this account, with its main profile selected. */
    protected function device(User $account, string $platform = 'webos'): string
    {
        $token = service('devices')->create($account, 'Television', $platform, false, '10.0.0.7')->token;
        $this->freshServices();
        $profile = $this->profiles[(int) $account->id]->id;
        $this->bearer($token, 'POST', "api/v1/profiles/{$profile}/select", [])->assertStatus(200);

        return $token;
    }

    /** @return int the id of a stored picture of a title, which is then matched */
    protected function picture(int $titleId, string $kind): int
    {
        $this->describe($titleId, ['metadata_status' => 'matched']);

        return $this->image("title-{$titleId}-{$kind}", ['title_id' => $titleId], $kind);
    }

    /** @return int the id of a stored picture of a collection */
    protected function collectionPicture(int $collectionId, string $kind): int
    {
        return $this->image("collection-{$collectionId}-{$kind}", ['collection_id' => $collectionId], $kind);
    }

    /**
     * @param array<array-key, mixed> $object
     */
    protected function assertDocumented(array $object, string $schema): void
    {
        $document = json_decode((string) file_get_contents(ROOTPATH . 'docs/openapi.yaml'), true, 512, JSON_THROW_ON_ERROR);

        $this->assertArrayHasKey($schema, $document['components']['schemas']);
        $this->assertEqualsCanonicalizing(array_keys($document['components']['schemas'][$schema]['properties']), array_keys($object), $schema);
    }

    /**
     * @param array<string, int> $owner
     */
    private function image(string $key, array $owner, string $kind): int
    {
        $file = service('artworkStore')->write($key, (string) base64_decode(self::PIXEL, true));
        $this->db->table('images')->insert($owner + [
            'kind'       => $kind,
            'local_name' => $file['name'],
            'width'      => $file['width'],
            'height'     => $file['height'],
            'fetched_at' => '2026-12-01 00:00:00+00',
        ]);

        return (int) $this->db->insertID();
    }
}
