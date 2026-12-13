ARG PHP_IMAGE=php:8.5-fpm-trixie
ARG FRIENDICA_VERSION=2026.08-rc

# Builds the larpnet_matrix addon's own chat client (Preact + matrix-js-sdk,
# served same-origin by the addon itself -- see addon/larpnet_matrix/CLAUDE.md).
# Separate, self-contained stage: only this addon's client/ directory is
# needed as build context, so a change anywhere else in the repo doesn't
# invalidate npm install's cache layer.
FROM node:20-alpine AS matrix-client-builder
WORKDIR /build
COPY addon/larpnet_matrix/client/package.json addon/larpnet_matrix/client/package-lock.json ./
RUN npm ci
COPY addon/larpnet_matrix/client/ ./
RUN npm run build

# The friendica base layer (PHP runtime + extensions + upstream entrypoint)
# is built here from friendica/docker's 2026.08-rc/fpm Dockerfile (vendored
# at commit eb90b55, support files in docker/friendica-base/) instead of
# FROM friendica:<tag>-fpm, so a PHP security release only has to wait for
# docker-library's php image, not for Friendica's own image to be rebuilt
# on top of it. Pin PHP_IMAGE to an exact patch (e.g. php:8.5.13-fpm-trixie)
# to force a specific release.
#
# Upstream's friendica:2026.08-rc-fpm also shipped without any Friendica
# sources under /usr/src/friendica (a publishing bug in the 2026.08
# pre-release wave), so /usr/src/friendica is built from this repo below
# either way.
#
# build.sh/.github/workflows/build.yml parse the literal
# "ARG FRIENDICA_VERSION=" line to derive the release tag.
FROM ${PHP_IMAGE} AS base
ARG FRIENDICA_VERSION

# entrypoint.sh and cron.sh dependencies
# larpnet: `apt-get upgrade` first, so Debian security updates land with the
# next build instead of waiting for docker-library to rebuild the php image
# (the Security workflow's image scan fails on fixable ones).
RUN set -ex; \
    \
    apt-get update; \
    apt-get upgrade -y; \
    apt-get install -y --no-install-recommends \
        rsync \
        bzip2 \
# For mail() support
        msmtp \
        tini \
    ;

# larpnet: no gosu. Its releases are built with an old Go (dozens of stdlib
# CVEs in the image scan), and the containers run as 1006 now anyway. The
# legacy root path drops to www-data with util-linux's setpriv instead (see
# entrypoint.sh/cron.sh), which Debian keeps patched.

# install the PHP extensions we need
# see https://friendi.ca/resources/requirements/
RUN set -ex; \
    \
    savedAptMark="$(apt-mark showmanual)"; \
    \
    apt-get update; \
    apt-get install -y --no-install-recommends \
        mariadb-client \
        bash \
        libpng-dev \
        libjpeg62-turbo-dev \
        libtool \
        libmagick++-dev \
        libmemcached-dev \
        zlib1g-dev \
        libssl-dev \
        libgraphicsmagick1-dev \
        libfreetype6-dev \
        libwebp-dev \
        librsvg2-2 \
        libzip-dev \
        libldap2-dev \
        libgmp-dev \
        libmagickcore-7.q16-10-extra \
        gettext \
    ; \
    \
    debMultiarch="$(dpkg-architecture --query DEB_BUILD_MULTIARCH)"; \
    \
    docker-php-ext-configure gd \
        --with-freetype \
        --with-jpeg \
        --with-webp \
    ; \
    docker-php-ext-configure ldap \
        --with-libdir=lib/$debMultiarch/ \
    ;\
    docker-php-ext-install -j "$(nproc)" \
        pdo_mysql \
        gd \
        exif \
        zip \
        ctype \
        pcntl \
        ldap \
        gmp \
        intl \
    ; \
# larpnet: OPcache is compiled into PHP itself since 8.5 (installing it as
# an extension there fails); still a shared extension on 8.4 and older.
    php -m | grep -q '^Zend OPcache$' || docker-php-ext-install opcache; \
    \
# larpnet: upstream pecl-installs these, but pecl.php.net was down (HTTP 500)
# during the PHP2Shell release, so build the same versions from their
# GitHub release tags instead, pinned by sha256. Upstream's redis zstd/lz4
# configureoptions never took effect (no compression in the old image), so
# they're dropped.
    docker-php-source extract; \
    for ext in \
        "apcu 0e60ba9d0fa4021c57a70c071f3d8f71de236275d084e560d5959fec4edd8c32 https://github.com/krakjoe/apcu/archive/refs/tags/v5.1.28.tar.gz" \
        "memcached 10b98a0fdc3ce9ab823db59e8935f068de87e374728871a1efacdadd8c7807d1 https://github.com/php-memcached-dev/php-memcached/archive/refs/tags/v3.4.0.tar.gz" \
        "redis cb8f81df1a275599e4f8ddcfec7e1f65ed1953e6f5673649149fd680ebff4cad https://github.com/phpredis/phpredis/archive/refs/tags/6.3.0.tar.gz" \
        "imagick b0e9279ddf6e75a8c6b4068e16daec0475427dbca7ce2e144e30a51a88aa5ddc https://github.com/Imagick/imagick/archive/refs/tags/3.8.1.tar.gz" \
    ; do \
        set -- $ext; \
        curl -fsSL "$3" -o "/tmp/$1.tar.gz"; \
        echo "$2  /tmp/$1.tar.gz" | sha256sum -c -; \
        mkdir -p "/usr/src/php/ext/$1"; \
        tar -xzf "/tmp/$1.tar.gz" -C "/usr/src/php/ext/$1" --strip-components=1; \
        rm "/tmp/$1.tar.gz"; \
    done; \
# pecl's packaging normally fills in imagick's version placeholder
    sed -i 's/@PACKAGE_VERSION@/3.8.1/' /usr/src/php/ext/imagick/php_imagick.h; \
    docker-php-ext-install -j "$(nproc)" \
        apcu \
        memcached \
        redis \
        imagick \
    ; \
    docker-php-source delete; \
    \
# reset apt-mark's "manual" list so that "purge --auto-remove" will remove all build dependencies
    apt-mark auto '.*' > /dev/null; \
    apt-mark manual $savedAptMark; \
    ldd "$(php -r 'echo ini_get("extension_dir");')"/*.so \
        | awk '/=>/ { so = $(NF-1); if (index(so, "/usr/local/") == 1) { next }; gsub("^/(usr/)?", "", so); print so }' \
        | sort -u \
        | xargs -r dpkg-query -S \
        | cut -d: -f1 \
        | sort -u \
        | xargs -rt apt-mark manual; \
    \
    apt-get purge -y --auto-remove -o APT::AutoRemove::RecommendsImportant=false; \
    rm -rf /var/lib/apt/lists/*

# set recommended PHP.ini settings
ENV PHP_MEMORY_LIMIT=512M
ENV PHP_UPLOAD_LIMIT=512M
RUN set -ex; \
    { \
        echo 'opcache.enable=1' ; \
        echo 'opcache.interned_strings_buffer=8'; \
        echo 'opcache.max_accelerated_files=10000'; \
        echo 'opcache.memory_consumption=128'; \
        echo 'opcache.save_comments=1'; \
        echo 'opcache.revalidte_freq=60'; \
        echo 'opcache.jit=tracing'; \
        echo 'opcache.jit_buffer_size=32M'; \
    } > /usr/local/etc/php/conf.d/opcache-recommended.ini; \
    \
    { \
        echo sendmail_path = "/usr/bin/msmtp -t"; \
    } > /usr/local/etc/php/conf.d/sendmail.ini; \
    \
    echo 'apc.enable_cli=1' >> /usr/local/etc/php/conf.d/docker-php-ext-apcu.ini; \
    \
    { \
        echo 'memory_limit=${PHP_MEMORY_LIMIT}'; \
        echo 'upload_max_filesize=${PHP_UPLOAD_LIMIT}'; \
        echo 'post_max_size=${PHP_UPLOAD_LIMIT}'; \
    } > /usr/local/etc/php/conf.d/friendica.ini; \
    ln -s /usr/local/etc/php/php.ini-production /usr/local/etc/php/php.ini

# larpnet: the entrypoint writes runtime PHP settings (Redis sessions, the
# non-root msmtp sendmail_path) here instead of into conf.d, which only root
# can write. The leading ":" appends this directory to the compiled-in
# conf.d rather than replacing it.
ENV PHP_INI_SCAN_DIR=":/tmp/larpnet/php-conf.d"

RUN set -ex; \
    echo access.format = '"%{REMOTE_ADDR}e - %u %t \"%m %r\" %s"' >> /usr/local/etc/php-fpm.d/docker.conf;

RUN set -ex; \
    mkdir -p -m 775 /var/www/data; \
    chown -R www-data:www-data /var/www/data

VOLUME /var/www/html
VOLUME /var/www/data

# 39 = LOG_PID | LOG_ODELAY | LOG_CONS | LOG_PERROR
ENV FRIENDICA_SYSLOG_FLAGS=39
ENV FRIENDICA_VERSION="${FRIENDICA_VERSION}"


RUN set -ex; \
    fetchDeps=" \
      gnupg \
    "; \
    apt-get update; \
    apt-get install -y --no-install-recommends $fetchDeps;

COPY docker/friendica-base/*.sh docker/friendica-base/upgrade.exclude /
COPY docker/friendica-base/config/* /usr/src/friendica/config/

ENTRYPOINT ["/entrypoint-dev.sh"]
CMD ["php-fpm"]

FROM base AS builder
ENV COMPOSER_ALLOW_SUPERUSER=1
RUN apt-get update \
 && apt-get install -y --no-install-recommends git unzip \
 && rm -rf /var/lib/apt/lists/*
COPY . /usr/src/friendica/
# docker/friendica-base/ is only build input for the base stage above.
RUN rm -rf /usr/src/friendica/docker
# Upstream keeps community addons in a separate repo; the official image
# normally supplies them, so pull the branch matching our core version and
# merge it in (our own larpnet_* addons, already copied above, are untouched).
# advancedcontentfilter is dropped: it's not enabled on larpnet, and its
# bundled vendor/ (symfony/expression-language) carries known
# vulnerabilities that the Security workflow's image scan flags. To enable
# it, remove it from this rm and update its vendor/ first.
RUN git clone --depth 1 --branch "${FRIENDICA_VERSION}" https://github.com/friendica/friendica-addons.git /tmp/friendica-addons \
 && cp -r /tmp/friendica-addons/. /usr/src/friendica/addon/ \
 && rm -rf /tmp/friendica-addons /usr/src/friendica/addon/advancedcontentfilter
RUN cd /usr/src/friendica && php bin/composer.phar install --no-dev --optimize-autoloader

FROM base

# Compose runs this image as 1006:1006 (larpnet-config's docker-compose.yaml,
# the host's `larpnet` user that owns the volumes). Give that UID a passwd
# entry so tools that look the user up (Friendica's System::getUser() for log
# context, msmtp) find a name instead of failing.
RUN groupadd -g 1006 larpnet \
 && useradd -u 1006 -g 1006 -M -d /var/www -s /usr/sbin/nologin larpnet

# Wrapper entrypoint: copies larpnet-patched files on every start,
# since the Friendica entrypoint only rsyncs on version upgrades.
COPY larpnet-entrypoint.sh /larpnet-entrypoint.sh
RUN chmod +x /larpnet-entrypoint.sh
ENTRYPOINT ["/larpnet-entrypoint.sh"]
CMD ["php-fpm"]

COPY --from=builder /usr/src/friendica /usr/src/friendica

# Publicly-servable build identifier (see "Checking what's actually
# deployed" in CLAUDE.md) -- just a short git commit sha and a UTC build
# timestamp, nothing sensitive. GIT_SHA is passed by CI/build.sh; a local
# `docker build` with no --build-arg falls back to "unknown" rather than
# failing or guessing.
ARG GIT_SHA=unknown

# Debian security updates again, on every commit. The `apt-get upgrade` in the
# base stage sits in a cached layer: larpnet-test builds reuse their GitHub
# Actions cache (scoped per branch), so that layer kept an old openssl for
# weeks while cold-cache release builds were up to date (Security workflow,
# 2026-12-04). Being after `ARG GIT_SHA`, this layer reruns for every new
# commit, and it's cheap: nothing gets recompiled.
RUN set -ex; \
    apt-get update; \
    apt-get upgrade -y; \
    rm -rf /var/lib/apt/lists/*

RUN printf 'git_sha=%s\nbuilt_at=%s\n' "$GIT_SHA" "$(date -u +%Y-%m-%dT%H:%M:%SZ)" \
      > /usr/src/friendica/build-version.txt

# Custom theme
COPY view/theme/larpnet /usr/src/friendica/view/theme/larpnet

# Custom addons
COPY addon/larpnet_banner    /usr/src/friendica/addon/larpnet_banner
COPY addon/larpnet_calendar  /usr/src/friendica/addon/larpnet_calendar
COPY addon/larpnet_wifi      /usr/src/friendica/addon/larpnet_wifi
COPY addon/larpnet_fcm       /usr/src/friendica/addon/larpnet_fcm
COPY addon/larpnet_apns      /usr/src/friendica/addon/larpnet_apns
COPY addon/larpnet_matrix    /usr/src/friendica/addon/larpnet_matrix
COPY --from=matrix-client-builder /build/dist /usr/src/friendica/addon/larpnet_matrix/client/dist
# larpnet-patched upstream addon file (search engine allowlist). Must come
# after the friendica-addons clone in the builder stage, which would
# otherwise overwrite it.
COPY addon/blockbot/blockbot.php /usr/src/friendica/addon/blockbot/blockbot.php

# Core patches
COPY src/Protocol/ActivityPub/Transmitter.php     /usr/src/friendica/src/Protocol/ActivityPub/Transmitter.php
COPY src/Worker/Notifier.php                      /usr/src/friendica/src/Worker/Notifier.php
COPY src/Content/Item.php                         /usr/src/friendica/src/Content/Item.php
COPY src/Core/ACL.php                             /usr/src/friendica/src/Core/ACL.php
COPY src/Worker/NtfyPush.php                      /usr/src/friendica/src/Worker/NtfyPush.php
COPY src/Worker/NtfyPushMail.php                  /usr/src/friendica/src/Worker/NtfyPushMail.php
COPY src/Worker/FcmPush.php                       /usr/src/friendica/src/Worker/FcmPush.php
COPY src/Worker/ApnsPush.php                      /usr/src/friendica/src/Worker/ApnsPush.php
COPY src/Model/LarpnetPush.php                    /usr/src/friendica/src/Model/LarpnetPush.php
COPY src/Model/Mail.php                           /usr/src/friendica/src/Model/Mail.php
COPY src/Model/Subscription.php                   /usr/src/friendica/src/Model/Subscription.php
COPY src/Model/Item.php                           /usr/src/friendica/src/Model/Item.php
COPY src/Model/Profile.php                        /usr/src/friendica/src/Model/Profile.php
COPY src/Model/Contact.php                        /usr/src/friendica/src/Model/Contact.php
COPY src/Model/Event.php                          /usr/src/friendica/src/Model/Event.php
COPY src/Module/Profile/Contacts.php               /usr/src/friendica/src/Module/Profile/Contacts.php
COPY src/Content/Widget/ContactBlock.php          /usr/src/friendica/src/Content/Widget/ContactBlock.php
COPY src/Module/Contact.php                       /usr/src/friendica/src/Module/Contact.php
COPY src/Module/BaseProfile.php                   /usr/src/friendica/src/Module/BaseProfile.php
COPY src/Module/Settings/Attachments.php          /usr/src/friendica/src/Module/Settings/Attachments.php
COPY src/Content/Conversation/PostTemplateBuilder.php /usr/src/friendica/src/Content/Conversation/PostTemplateBuilder.php
COPY src/Content/Conversation/ConversationRenderer.php /usr/src/friendica/src/Content/Conversation/ConversationRenderer.php
COPY src/Content/Conversation/LarpnetSubview.php /usr/src/friendica/src/Content/Conversation/LarpnetSubview.php
COPY src/Module/Item/Compose.php                  /usr/src/friendica/src/Module/Item/Compose.php
COPY src/Module/Item/Display.php                  /usr/src/friendica/src/Module/Item/Display.php
COPY src/Module/Post/Share.php                    /usr/src/friendica/src/Module/Post/Share.php
COPY src/Module/Privacy/PermissionTooltip.php     /usr/src/friendica/src/Module/Privacy/PermissionTooltip.php
COPY src/Module/Manifest.php                      /usr/src/friendica/src/Module/Manifest.php
COPY src/App/Page.php                             /usr/src/friendica/src/App/Page.php
COPY src/Module/Api/Mastodon/Accounts/UpdateCredentials.php /usr/src/friendica/src/Module/Api/Mastodon/Accounts/UpdateCredentials.php
COPY src/Factory/Api/Mastodon/Conversation.php               /usr/src/friendica/src/Factory/Api/Mastodon/Conversation.php
COPY src/Factory/Api/Mastodon/Status.php                     /usr/src/friendica/src/Factory/Api/Mastodon/Status.php
COPY src/Module/Directory.php                                /usr/src/friendica/src/Module/Directory.php
COPY src/Module/Api/Twitter/DirectMessagesEndpoint.php       /usr/src/friendica/src/Module/Api/Twitter/DirectMessagesEndpoint.php
COPY src/Module/Api/Mastodon/LarpnetPushConfig.php           /usr/src/friendica/src/Module/Api/Mastodon/LarpnetPushConfig.php
COPY src/Module/Api/Mastodon/Statuses.php                    /usr/src/friendica/src/Module/Api/Mastodon/Statuses.php
COPY src/Module/Api/Mastodon/Timelines/PublicTimeline.php    /usr/src/friendica/src/Module/Api/Mastodon/Timelines/PublicTimeline.php
COPY src/Object/Api/Mastodon/Status.php                      /usr/src/friendica/src/Object/Api/Mastodon/Status.php
COPY static/routes.config.php                                /usr/src/friendica/static/routes.config.php
COPY view/lang/pl/strings.php                                /usr/src/friendica/view/lang/pl/strings.php
COPY src/Module/OAuth/Acknowledge.php                /usr/src/friendica/src/Module/OAuth/Acknowledge.php
COPY src/Security/Authentication.php                         /usr/src/friendica/src/Security/Authentication.php
COPY src/Module/Conversation/Timeline.php                    /usr/src/friendica/src/Module/Conversation/Timeline.php
COPY src/Module/Conversation/Community.php                   /usr/src/friendica/src/Module/Conversation/Community.php

# Polls (local voting/creation only, not federated)
COPY static/dbstructure.config.php                           /usr/src/friendica/static/dbstructure.config.php
COPY mod/item.php                                            /usr/src/friendica/mod/item.php
COPY src/Model/Post/Question.php                             /usr/src/friendica/src/Model/Post/Question.php
COPY src/Model/Post/QuestionOptionVote.php                   /usr/src/friendica/src/Model/Post/QuestionOptionVote.php
COPY src/Factory/Api/Mastodon/Poll.php                       /usr/src/friendica/src/Factory/Api/Mastodon/Poll.php
COPY src/Module/Api/Mastodon/Polls/Votes.php                 /usr/src/friendica/src/Module/Api/Mastodon/Polls/Votes.php
COPY src/Object/Api/Mastodon/InstanceV2/Polls.php            /usr/src/friendica/src/Object/Api/Mastodon/InstanceV2/Polls.php
COPY src/Module/Api/Mastodon/InstanceV2.php                  /usr/src/friendica/src/Module/Api/Mastodon/InstanceV2.php
COPY src/Module/Api/Mastodon/Instance.php                    /usr/src/friendica/src/Module/Api/Mastodon/Instance.php
COPY src/Module/Item/Vote.php                                /usr/src/friendica/src/Module/Item/Vote.php
COPY src/Content/Conversation/StatusEditor.php               /usr/src/friendica/src/Content/Conversation/StatusEditor.php
COPY src/Module/Home.php                                     /usr/src/friendica/src/Module/Home.php
COPY src/Util/Network.php                                    /usr/src/friendica/src/Util/Network.php
COPY src/Util/ParseUrl.php                                   /usr/src/friendica/src/Util/ParseUrl.php

# SEO (search engine access, meta tags, sitemap)
COPY src/Util/LarpnetSeo.php                                 /usr/src/friendica/src/Util/LarpnetSeo.php
COPY src/Module/LarpnetSitemap.php                           /usr/src/friendica/src/Module/LarpnetSitemap.php
COPY src/Module/RobotsTxt.php                                /usr/src/friendica/src/Module/RobotsTxt.php
COPY src/Module/WellKnown/LarpnetAppLinks.php                /usr/src/friendica/src/Module/WellKnown/LarpnetAppLinks.php
COPY src/Module/LarpnetOpenLink.php                          /usr/src/friendica/src/Module/LarpnetOpenLink.php
COPY src/Module/Profile/Profile.php                          /usr/src/friendica/src/Module/Profile/Profile.php
COPY src/Module/Profile/Conversations.php                    /usr/src/friendica/src/Module/Profile/Conversations.php
COPY src/Module/Register.php                                 /usr/src/friendica/src/Module/Register.php
COPY src/Core/L10n.php                                    /usr/src/friendica/src/Core/L10n.php
COPY src/Module/LostPass.php                               /usr/src/friendica/src/Module/LostPass.php
COPY src/Module/LarpnetWelcome.php                         /usr/src/friendica/src/Module/LarpnetWelcome.php
COPY view/templates/larpnet_welcome.tpl                    /usr/src/friendica/view/templates/larpnet_welcome.tpl
COPY src/Module/LarpnetHiddenPosts.php                     /usr/src/friendica/src/Module/LarpnetHiddenPosts.php
COPY view/templates/larpnet_hidden_posts.tpl               /usr/src/friendica/view/templates/larpnet_hidden_posts.tpl
COPY src/Model/LarpnetRegistration.php                      /usr/src/friendica/src/Model/LarpnetRegistration.php
COPY src/Model/LarpnetRegistrationRisk.php                  /usr/src/friendica/src/Model/LarpnetRegistrationRisk.php
COPY src/Util/LarpnetTurnstile.php                          /usr/src/friendica/src/Util/LarpnetTurnstile.php
COPY src/Security/LarpnetAttestation/Cbor.php               /usr/src/friendica/src/Security/LarpnetAttestation/Cbor.php
COPY src/Security/LarpnetAttestation/AppAttest.php          /usr/src/friendica/src/Security/LarpnetAttestation/AppAttest.php
COPY src/Security/LarpnetAttestation/PlayIntegrity.php      /usr/src/friendica/src/Security/LarpnetAttestation/PlayIntegrity.php
COPY src/Security/LarpnetAttestation/Attestation.php        /usr/src/friendica/src/Security/LarpnetAttestation/Attestation.php
COPY src/Module/Api/Mastodon/LarpnetRegistration.php        /usr/src/friendica/src/Module/Api/Mastodon/LarpnetRegistration.php
COPY src/Module/LarpnetRegisterVerify.php                   /usr/src/friendica/src/Module/LarpnetRegisterVerify.php
COPY view/templates/larpnet_register_verify.tpl             /usr/src/friendica/view/templates/larpnet_register_verify.tpl
COPY src/Module/Admin/Site.php                               /usr/src/friendica/src/Module/Admin/Site.php
COPY view/templates/profile/profile.tpl                      /usr/src/friendica/view/templates/profile/profile.tpl
COPY view/templates/item/compose.tpl                         /usr/src/friendica/view/templates/item/compose.tpl
COPY view/templates/content/question.tpl                     /usr/src/friendica/view/templates/content/question.tpl
COPY view/templates/email/html.tpl                            /usr/src/friendica/view/templates/email/html.tpl
COPY view/templates/email/notify/html.tpl                     /usr/src/friendica/view/templates/email/notify/html.tpl
COPY view/templates/email/notify/text.tpl                     /usr/src/friendica/view/templates/email/notify/text.tpl
COPY view/templates/email/system/html.tpl                     /usr/src/friendica/view/templates/email/system/html.tpl
COPY view/templates/email/system/text.tpl                     /usr/src/friendica/view/templates/email/system/text.tpl
COPY src/Util/EMailer/MailBuilder.php                         /usr/src/friendica/src/Util/EMailer/MailBuilder.php
COPY src/Util/EMailer/NotifyMailBuilder.php                   /usr/src/friendica/src/Util/EMailer/NotifyMailBuilder.php
COPY src/Util/EMailer/SystemMailBuilder.php                   /usr/src/friendica/src/Util/EMailer/SystemMailBuilder.php
COPY src/Security/PasswordReset/ResetLinkSender.php           /usr/src/friendica/src/Security/PasswordReset/ResetLinkSender.php
