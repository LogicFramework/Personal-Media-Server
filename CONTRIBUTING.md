# Contributing

This is a personal project in early development. Issues are welcome; please open one before starting a larger change.

## Setup

Follow [Deployment](docs/DEPLOYMENT.md#docker-compose-development). PHP and Composer run only in the container.

```sh
docker compose up -d --build --wait
docker compose exec php vendor/bin/phpunit
```

## Rules

- Read [CLAUDE.md](CLAUDE.md) for the non-negotiable rules and conventions, and [Architecture](docs/ARCHITECTURE.md) for module boundaries.
- PSR-12, `declare(strict_types=1)`, typed properties and returns. UI text goes through `lang()`.
- Add tests for behavior changes. Database tests run on PostgreSQL.
- A new dependency needs a stated need, a license check and an entry in the license table.
- Update the affected document and add a `CHANGELOG.md` entry.
- Never commit secrets, tokens, `.env` files or media.

## Pull requests

Branch from `main`, keep each pull request focused and fill in the template. Contributions are licensed under the [MIT License](LICENSE).

Participation is governed by the [Code of Conduct](CODE_OF_CONDUCT.md).
