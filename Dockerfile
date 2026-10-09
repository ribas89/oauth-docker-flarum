# syntax=docker/dockerfile:1

ARG FLARUM_VERSION=2.0.0-rc.8
ARG ALPINE_VERSION=3.23

FROM tianon/gosu:latest AS gosu

FROM crazymax/alpine-s6:${ALPINE_VERSION}-2.2.0.3
COPY --from=gosu /gosu /usr/local/bin/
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

ENV S6_BEHAVIOUR_IF_STAGE2_FAILS="2"\
  TZ="UTC" \
  PUID="1000" \
  PGID="1000"

ARG FLARUM_VERSION

RUN mkdir -p /opt/flarum \
  && curl -sSL https://getcomposer.org/installer | php -- \
        --install-dir=/usr/bin \
        --filename=composer \
  && COMPOSER_CACHE_DIR="/tmp" composer create-project \
        "flarum/flarum:${FLARUM_VERSION}" \
        /opt/flarum \
        --stability=beta \
        --prefer-dist \
        --no-interaction \
  && COMPOSER_CACHE_DIR="/tmp" composer require \
        --working-dir=/opt/flarum \
        "fof/webhooks:2.0.0-beta.3" \
        "fof/oauth:2.0.0-rc.1" \
        "luzzardik/flarum-ext-oauth-generic:2.0.3" \
        "luzzardik/flarum-third-party-login-only:2.0.10" \
        "u0-ani-nya/ani-nya_i18n:1.3.5-beta" \
        "flarum-lang/brazilian:2.0.4" \
        "flarum-lang/spanish:2.0.1" \
        --with-all-dependencies \
        --prefer-dist \
        --no-interaction \
  && composer clear-cache \
  && addgroup -g ${PGID} flarum \
  && adduser -D -h /opt/flarum -u ${PUID} -G flarum -s /bin/sh flarum \
  && chown -R flarum:flarum /opt/flarum \
  && rm -rf /root/.composer /tmp/*

COPY rootfs /

EXPOSE 8000
WORKDIR /opt/flarum
VOLUME [ "/data" ]

ENTRYPOINT [ "/init" ]
