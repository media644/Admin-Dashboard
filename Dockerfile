# The booking system and admin dashboard as a container, for Vercel (Container
# preset) or any Docker host. FrankenPHP is PHP with the Caddy web server built in.
FROM dunglas/frankenphp:1-php8.4-alpine

RUN install-php-extensions pdo_pgsql pdo_mysql \
 && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

WORKDIR /app
COPY Caddyfile /etc/caddy/Caddyfile
COPY admin ./admin
COPY api ./api
COPY app ./app
COPY storage ./storage

# Vercel sits in front and sets the forwarded headers (visitor IP, https) itself.
ENV PORT=80 TRUST_PROXY=1
CMD ["frankenphp", "run", "--config", "/etc/caddy/Caddyfile"]
