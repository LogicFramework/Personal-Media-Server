<?php

declare(strict_types=1);

namespace Modules\Access\Controllers\Api;

use CodeIgniter\HTTP\ResponseInterface;

/**
 * Browser-assisted sign-in of an app (docs/mobile-contract-v2.md §6). Anonymous.
 */
class NativeApiController extends AccessApiController
{
    public function start(): ResponseInterface
    {
        return $this->handle(function (): ResponseInterface {
            $b = $this->body();

            return $this->response->setStatusCode(201)->setJSON(service('nativeAuth')->start(
                $this->text($b, 'name'),
                $this->text($b, 'platform'),
                $this->text($b, 'state'),
                $this->text($b, 'code_challenge'),
                $this->text($b, 'code_challenge_method'),
                $this->address(),
            ));
        });
    }

    public function token(): ResponseInterface
    {
        return $this->handle(function (): ResponseInterface {
            $b      = $this->body();
            $result = service('nativeAuth')->token($this->text($b, 'device_code'), $this->text($b, 'code_verifier'), $this->address());

            if (isset($result['credentials'])) {
                $account = service('accounts')->get((int) ($result['credentials']['device']->userId));
                $result['credentials'] = service('accessLogin')->credentialsDocument($account, $result['credentials']);
            }

            return $this->response->setStatusCode(isset($result['status']) ? 202 : 200)->setJSON($result);
        });
    }
}
