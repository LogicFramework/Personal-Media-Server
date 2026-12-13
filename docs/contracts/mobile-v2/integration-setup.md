# Isolated integration setup for the Android app

Two independent servers, A and B, and one local mail catcher, all disposable. Nothing here touches the
development stack, its volumes, its `.env`, or any media. Run from the repository root.

Each Compose *project name* (`-p`) has its own volumes, so each server has its own SQLite file, instance
ID, keys and accounts. They share only the code (bind mount, read-only use) and the built image.

## What the app must use as the server address

The address a client uses must equal the server's `app.baseURL`, because invitation and native sign-in
links are built from it.

| Client | Address of server A | Address of server B |
|---|---|---|
| Browser on this computer | `http://a.localhost:7891` | `http://b.localhost:7892` |
| Android emulator | `http://10.0.2.2:7891` | `http://10.0.2.2:7892` |

Browsers keep cookies per host name, not per port, so A and B must have different host names in a browser
(`a.localhost`, `b.localhost`). The stacks listen on 127.0.0.1 only, so a physical phone cannot reach them; use the emulator. Plain HTTP is accepted only for local and private addresses.

## Start

```powershell
# Mail catcher: SMTP on 127.0.0.1:1026, web and API on http://127.0.0.1:8026
docker run -d --name smoke-mailpit -p 127.0.0.1:8026:8025 -p 127.0.0.1:1026:1025 axllent/mailpit:v1.21.8

# Server A and server B (an empty env file keeps the development .env out of them)
New-Item -ItemType File -Force $env:TEMP\empty.env | Out-Null
$env:PMS_BASE_URL = 'http://a.localhost:7891/'; $env:PMS_HTTP_PORT = '7891'; $env:PMS_UI_PREVIEW = 'false'
docker compose -p pmsa -f compose.yaml -f tools/integration/compose.base-url.yaml --env-file $env:TEMP\empty.env up -d --no-build --wait php nginx
$env:PMS_BASE_URL = 'http://b.localhost:7892/'; $env:PMS_HTTP_PORT = '7892'
docker compose -p pmsb -f compose.yaml -f tools/integration/compose.base-url.yaml --env-file $env:TEMP\empty.env up -d --no-build --wait php nginx
```

Use `compose.yaml` alone, never `compose.override.yaml`, so no network share is mounted. Set `PMS_BASE_URL` to
the address from the table before each `up`.

## First administrator and mail

For each server (`pmsa`, `pmsb`; keep `PMS_HTTP_PORT` and `PMS_BASE_URL` set as above):

```powershell
docker compose -p pmsa -f compose.yaml -f tools/integration/compose.base-url.yaml --env-file $env:TEMP\empty.env exec -T -u www-data php php spark migrate --all
docker compose -p pmsa -f compose.yaml -f tools/integration/compose.base-url.yaml --env-file $env:TEMP\empty.env exec -T -u www-data php php spark pms:setup:code
```

Open `/setup` of that server, type the code, a disposable username, an email address, and a disposable
password. Then **Administration > Mail and security**: server `host.docker.internal`, port `1026`,
encryption *None*, any sender address; **Send test message**. Messages appear at `http://127.0.0.1:8026`.

The same email address may be used on both servers: they are independent accounts (both may even get the
same numeric ID).

## Walk the contract

1. `GET /api/v1/server` on each server: `contract_revision` 2, different `instance_id`.
2. **Administration > Invitations**: create an email invitation (or a one-use link) and read the link from the
   mail catcher.
3. `GET /api/v1/invitations/{token}` (preview; consumes nothing), `POST /api/v1/auth/code/start`
   (`purpose: invitation`), read the code from the mail, `POST /api/v1/auth/code/verify`: one call accepts the
   invitation and returns the credentials.
4. `POST /api/v1/auth/refresh` rotates both tokens; the old access token stops working; the old refresh
   token answers `refresh_conflict` for 30 seconds and revokes the device after that.
5. The token of server A on server B: 401. `POST /api/v1/auth/refresh` of A on B: `invalid_refresh_token`.
6. Native browser sign-in: `POST /api/v1/auth/native/start`, open the returned `authorization_url` in a
   browser signed in on that server, approve, poll `POST /api/v1/auth/native/token` with the PKCE verifier.

Schemas and sanitized examples are in `schemas/` and `examples/`; `ContractV2Test` compares them with the
real responses.

## Stop and remove (only what was started here)

```powershell
docker compose -p pmsa -f compose.yaml -f tools/integration/compose.base-url.yaml --env-file $env:TEMP\empty.env down -v
docker compose -p pmsb -f compose.yaml -f tools/integration/compose.base-url.yaml --env-file $env:TEMP\empty.env down -v
docker rm -f smoke-mailpit
```

`down -v` here removes only the volumes of the throwaway projects `pmsa` and `pmsb`. Never run it with the
default project name `pms` unless you mean to reset the development database.
