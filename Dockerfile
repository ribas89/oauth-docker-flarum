# syntax=docker/dockerfile:1

ARG ALPINE_VERSION=3.23

FROM tianon/gosu:latest AS gosu

FROM crazymax/alpine-s6:${ALPINE_VERSION}-2.2.0.3

COPY --from=gosu /gosu /usr/local/bin/

# =====================================================
# Alpine packages and PHP 8.4
# =====================================================

RUN apk --update --no-cache add \
    bash \
    curl \
    jq \
    libgd \
    mysql-client \
    mariadb-connector-c \
    nginx \
    php84 \
    php84-cli \
    php84-ctype \
    php84-curl \
    php84-dom \
    php84-exif \
    php84-fileinfo \
    php84-fpm \
    php84-gd \
    php84-gmp \
    php84-iconv \
    php84-intl \
    php84-json \
    php84-mbstring \
    php84-opcache \
    php84-openssl \
    php84-pdo \
    php84-pdo_mysql \
    php84-pecl-uuid \
    php84-phar \
    php84-session \
    php84-simplexml \
    php84-sodium \
    php84-tokenizer \
    php84-xml \
    php84-xmlwriter \
    php84-zip \
    php84-zlib \
    shadow \
    tar \
    tzdata \
  && rm -rf /tmp/* /var/www/*

# =====================================================
# Environment
# =====================================================

ENV S6_BEHAVIOUR_IF_STAGE2_FAILS="2" \
    TZ="UTC" \
    PUID="1000" \
    PGID="1000" \
    COMPOSER_NO_INTERACTION="1"

# =====================================================
# Install Composer (original method)
# =====================================================

RUN curl -sSL https://getcomposer.org/installer | php -- \
        --install-dir=/usr/bin \
        --filename=composer

# =====================================================
# Local Flarum
# =====================================================

# COPY repos/flarum/ /opt/flarum/

COPY repos/flarum-v2.0.0-rc.8-no-public-dir-php8.4.zip /tmp/flarum.zip

RUN apk add --no-cache unzip \
    && unzip -q /tmp/flarum.zip -d /opt/flarum \
    && rm /tmp/flarum.zip

# =====================================================
# Restore standard Flarum public directory
# =====================================================

RUN <<'SH'
set -eu

cd /opt/flarum

test -f index.php
test -f site.php
test -d assets

mkdir -p public

mv index.php public/index.php
mv assets public/assets

# Move public web server files when present.

for file in .htaccess web.config favicon.ico robots.txt; do
    if [ -f "$file" ]; then
        mv "$file" public/
    fi
done

# Restore Flarum's original bootstrap path.

sed -i \
    "s|require './site.php'|require '../site.php'|" \
    public/index.php

# Restore Flarum's original public path.

sed -i \
    "s|'public' => __DIR__,|'public' => __DIR__.'/public',|" \
    site.php

# Validate configuration.

grep -Fq "require '../site.php'" public/index.php
grep -Fq "'public' => __DIR__.'/public'," site.php

test -d public/assets

SH

# =====================================================
# Local extensions
# =====================================================

COPY repos/extensions/ /opt/local-extensions/

# =====================================================
# User and permissions
# =====================================================

RUN addgroup -g ${PGID} flarum \
  && adduser -D -h /opt/flarum \
       -u ${PUID} -G flarum -s /bin/sh flarum \
  && chown -R flarum:flarum \
       /opt/flarum \
       /opt/local-extensions

# =====================================================
# Register local extensions dynamically
# =====================================================

RUN <<'SH'
set -eu

cd /opt/flarum

# Validate the restored Flarum structure.

test -f public/index.php
test -f site.php
test -d public/assets
test -f composer.json
test -f composer.lock
test -f vendor/autoload.php

gosu flarum php <<'PHP'
<?php

$rootFile = '/opt/flarum/composer.json';

$root = json_decode(
    file_get_contents($rootFile),
    true,
    512,
    JSON_THROW_ON_ERROR
);

# =====================================================
# Discover local extensions
# =====================================================

$manifests = glob(
    '/opt/local-extensions/*/*/composer.json'
) ?: [];

sort($manifests);

if (!$manifests) {
    throw new RuntimeException(
        'No local extensions found'
    );
}

$local = [];

foreach ($manifests as $file) {

    $extension = json_decode(
        file_get_contents($file),
        true,
        512,
        JSON_THROW_ON_ERROR
    );

    $name = $extension['name'] ?? '';

    if (!$name) {
        throw new RuntimeException(
            "Missing package name: $file"
        );
    }

    if (isset($local[$name])) {
        throw new RuntimeException(
            "Duplicate local package: $name"
        );
    }

    $local[$name] = [
        'file' => $file,
        'data' => $extension
    ];

    echo "Local extension: $name\n";
}

# =====================================================
# Ignore version constraints between local extensions
# =====================================================

foreach ($local as $name => $package) {

    $extension = $package['data'];

    foreach ($extension['require'] ?? [] as $dependency => $constraint) {

        if (isset($local[$dependency])) {

            echo "Local dependency: $name -> $dependency\n";

            # Accept any version of another local extension.
            # External PHP dependency constraints remain unchanged.

            $extension['require'][$dependency] = '*';
        }
    }

    # Modify only the copied extension metadata.
    # Original host files remain unchanged.

    if ($extension !== $package['data']) {
        file_put_contents(
            $package['file'],
            json_encode(
                $extension,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
            ) . "\n"
        );
    }

    # Accept any version/stability of local packages.
    # No hardcoded extension versions.

    $root['require'][$name] = '@dev';
}

# =====================================================
# Composer repositories
# =====================================================

# Local extensions take priority over Packagist.
# Packagist remains enabled for external PHP libraries.

$root['repositories'] = [
    [
        'type' => 'path',
        'url' => '/opt/local-extensions/*/*',
        'canonical' => true,
        'options' => [
            'symlink' => true,
            'reference' => 'config'
        ]
    ]
];

ksort($root['require']);

file_put_contents(
    $rootFile,
    json_encode(
        $root,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
    ) . "\n"
);

file_put_contents(
    '/tmp/local-extensions.txt',
    implode("\n", array_keys($local)) . "\n"
);

PHP

# =====================================================
# Install local extensions and missing dependencies
# =====================================================

set --

while IFS= read -r package; do
    set -- "$@" "$package"
done < /tmp/local-extensions.txt

gosu flarum composer update "$@" \
    --with-dependencies \
    --minimal-changes \
    --no-dev \
    --no-scripts \
    --no-plugins \
    --no-interaction \
    --no-progress \
    --prefer-dist

# =====================================================
# Regenerate Composer autoload
# =====================================================

gosu flarum composer dump-autoload \
    --no-dev \
    --no-scripts \
    --no-plugins \
    --optimize

# =====================================================
# Verify PHP dependencies
# =====================================================

gosu flarum composer check-platform-reqs --no-dev

# =====================================================
# Cleanup
# =====================================================

gosu flarum composer clear-cache

rm -f /tmp/local-extensions.txt

SH

# =====================================================
# Original runtime configuration
# =====================================================

COPY rootfs /

EXPOSE 8000

WORKDIR /opt/flarum

VOLUME [ "/data" ]

ENTRYPOINT [ "/init" ]