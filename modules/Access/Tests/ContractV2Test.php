<?php

declare(strict_types=1);

namespace Modules\Access\Tests;

use Config\Services;
use Modules\Access\Tests\Support\AccessTestCase;
use Modules\Access\Tests\Support\MiniSchema;

/**
 * The published contract and the running server may not drift apart: every example validates
 * against its schema, and real responses validate against the same schemas.
 *
 * @internal
 */
final class ContractV2Test extends AccessTestCase
{
    private MiniSchema $schema;

    protected function setUp(): void
    {
        parent::setUp();

        $this->schema = new MiniSchema(ROOTPATH . 'docs/contracts/mobile-v2');
    }

    public function testEveryExampleMatchesItsSchema(): void
    {
        $index = json_decode((string) file_get_contents(ROOTPATH . 'docs/contracts/mobile-v2/index.json'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(2, $index['contract_revision']);
        $this->assertNotEmpty($index['examples']);

        foreach ($index['examples'] as $entry) {
            $file = ROOTPATH . 'docs/contracts/mobile-v2/examples/' . $entry['name'] . '.json';
            $this->assertFileExists($file);
            $example = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);

            $this->assertSame([], $this->schema->check($example['schema'], $example['response']['body']), $entry['name']);
        }
    }

    public function testExamplesCarryNoRealSecrets(): void
    {
        foreach (glob(ROOTPATH . 'docs/contracts/mobile-v2/examples/*.json') ?: [] as $file) {
            $this->assertDoesNotMatchRegularExpression('/-----BEGIN|AKIA[0-9A-Z]{12}|@gmail\.com/', (string) file_get_contents($file), basename($file));
        }
    }

    public function testServerInfoMatchesTheSchema(): void
    {
        $body = $this->json($this->api('GET', '/api/v1/server'));

        $this->assertSame([], $this->schema->check('server-info.json', $body));
        $this->assertSame(2, $body['contract_revision']);
        $this->assertContains('email_code_login', $body['capabilities']);
    }

    public function testAnUnsupportedContractIsRefused(): void
    {
        $response = $this->api('GET', '/api/v1/server', null, ['X-PMS-Contract' => '9']);

        $this->assertProblem($response, 426, 'unsupported_contract');
        $this->assertSame([], $this->schema->check('problem.json', $this->json($response)));
    }

    public function testInvitationPreviewAndLoginResponsesMatch(): void
    {
        $admin  = $this->admin();
        $invite = service('invitations')->create((int) $admin->id, ['kind' => 'email', 'email' => 'new@example.test', 'scopes' => [['scope' => 'all']]]);

        $preview = $this->api('GET', '/api/v1/invitations/' . $invite['token']);
        $preview->assertStatus(200);
        $this->assertSame([], $this->schema->check('invitation-preview.json', $this->json($preview)));

        $start = $this->api('POST', '/api/v1/auth/code/start', ['email' => 'new@example.test', 'purpose' => 'invitation', 'invitation_token' => $invite['token'], 'client' => ['kind' => 'app']]);
        $start->assertStatus(202);
        $this->assertSame([], $this->schema->check('code-challenge.json', $this->json($start)));
        // The answer is the same whether or not a message went out: only the mail shows the fields were read.
        $this->assertNotNull($this->mail->lastCode('new@example.test'));

        $unknown = $this->api('GET', '/api/v1/invitations/not-a-real-token');
        $this->assertSame([], $this->schema->check('problem.json', $this->json($unknown)));
    }

    /** The mail of a request in this test goes to the fake too, so its codes can be read. */
    protected function freshServices(): void
    {
        parent::freshServices();

        if (isset($this->mail)) {
            Services::injectMock('mailTransport', $this->mail);
        }
    }
}
