<p align="center"><a href="https://github.com/crazy-max/docker-flarum" target="_blank"><img height="128" src="https://raw.githubusercontent.com/crazy-max/docker-flarum/master/.github/docker-flarum.jpg"></a></p>

## What is different with this fork?

This fork focuses on simplifying Flarum deployment and customization, with locally bundled extensions, an integrated scheduler, external authentication and automatic multilingual content translation.

### Local Flarum and extensions

Flarum and its extensions are bundled directly within the repository.

* Automatic discovery and installation of local extensions.
* Support for custom, modified and development versions of extensions.
* No requirement to publish custom extensions to Packagist.
* Flexible dependency resolution between bundled extensions.
* Improved Docker build and initialization process.

Extensions can be modified directly in the repository and deployed by rebuilding the Docker image.

External dependencies may still require access to Packagist during the build.

### Integrated cron scheduler

The Flarum scheduler runs directly inside the main Docker container by default, eliminating the need for a dedicated cron container.

The scheduler can be configured through the following environment variables:

| Variable | Default | Description |
|----------|---------|-------------|
| `CRON_ENABLED` | `1` | Enable or disable the scheduler |
| `CRON_SCHEDULE` | `* * * * *` | Scheduler execution frequency |

### OAuth and single sign-on

Includes the following authentication extensions:

* FoF OAuth.
* Generic OAuth.
* Third-party login only.

The Generic OAuth extension has been modified to automatically synchronize user nicknames and avatars with the external identity provider on every successful login.

This is particularly useful for Authentik and Steam-based authentication.

### Webhooks

Includes FoF Webhooks for integration with external services and applications.

### Automatic translation

Includes a heavily modified version of the [Ani-Nya i18n](https://github.com/u0-ani-nya) extension.

* Automatically translates discussions and posts into the visitor's selected language.
* Supports multiple translation providers, including self-hosted OpenAI-compatible APIs and LibreTranslate.
* Automatically falls back to LibreTranslate when OpenAI encounters temporary failures or rate limits.
* Caches translations in the database to reduce API usage.
* Allows administrators to pre-translate forum content.

### Language packs

The following languages are included:

* English.
* Brazilian Portuguese.
* Spanish.

Additional language packs can be added through the local extension system.


### compose.yml

```yaml
services:
  db:
    image: mariadb:10.11
    restart: unless-stopped
    command:
      - --character-set-server=utf8mb4
      - --collation-server=utf8mb4_unicode_ci
    environment:
      TZ: ${TZ}
      MARIADB_RANDOM_ROOT_PASSWORD: "yes"
      MARIADB_DATABASE: ${DB_NAME}
      MARIADB_USER: ${DB_USER}
      MARIADB_PASSWORD: ${DB_PASSWORD}
    volumes:
      - ./db:/var/lib/mysql

  flarum:
    image: ghcr.io/ribas89/oauth-docker-flarum:latest
    restart: unless-stopped
    depends_on:
      - db
    ports:
      - "127.0.0.1:8000:8000"
    env_file:
      - .env
    environment:
      DB_HOST: db
    volumes:
      - ./data:/data
```

### .env

```dotenv
# General
TZ=UTC
PUID=1000
PGID=1000

# Database
DB_NAME=flarum
DB_USER=flarum
DB_PASSWORD=change_me
DB_PORT=3306
DB_PREFIX=flarum_

# Flarum
FLARUM_BASE_URL=http://localhost:8000
FLARUM_FORUM_TITLE=Flarum
FLARUM_DEBUG=false
FLARUM_ANNOUNCEMENTS_DISABLED=false

# PHP
MEMORY_LIMIT=256M
UPLOAD_MAX_SIZE=16M
OPCACHE_MEM_SIZE=128

# Integrated scheduler
CRON_ENABLED=1
CRON_SCHEDULE="* * * * *"
```

## About

Docker image for [Flarum](https://flarum.org/), the next-generation forum software that makes online discussion fun.

Based on the original [crazy-max/docker-flarum](https://github.com/crazy-max/docker-flarum) project.

## Build

Build the Docker image locally:

```bash
docker build -t flarum:local .
```

Alternatively, build and start the container using Docker Compose:

```bash
docker compose up -d --build
```

## Repository structure

```text
repos/
├── flarum/
└── extensions/
    └── <vendor>/
        └── <package>/
```

* `repos/flarum/` contains the bundled Flarum installation.
* `repos/extensions/` contains locally maintained extensions.

## Adding or modifying extensions

Place the extracted extension source code under:

```text
repos/extensions/<vendor>/<package>/
```

Each extension must contain a valid `composer.json` file.

Rebuild the Docker image:

```bash
docker compose up -d --build
```

Local extensions are automatically discovered and installed during the build process.

## Persistent data

The `/data` volume contains persistent application data, including assets, storage and additional extension configuration.

The database must be persisted separately.

## Configuration

Most configuration options remain compatible with the original Docker project.

Refer to the [upstream documentation](https://github.com/crazy-max/docker-flarum) for environment variables, Docker Compose examples, reverse proxy configuration and deployment instructions.

## Credits

* [CrazyMax](https://github.com/crazy-max)
* [Flarum](https://github.com/flarum)
* [FriendsOfFlarum](https://github.com/FriendsOfFlarum)
* [Flarum Language Packs](https://github.com/flarum-lang)
* [Luzzardik](https://github.com/luzzardik)
* [Ani-Nya](https://github.com/u0-ani-nya)

## License

The original Docker project is licensed under the MIT License.

Bundled extensions and their modifications remain subject to their respective licenses.