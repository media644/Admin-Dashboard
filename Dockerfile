# The booking system and admin dashboard as a container, for Vercel (Container
# preset) or any Docker host. FrankenPHP is PHP with the Caddy web server built in.
FROM dunglas/frankenphp:1-php8.4-alpine

# opcache keeps the PHP files ready to run instead of reading them again on every request;
# the files inside a container never change, so it doesn't look for changes either
RUN install-php-extensions pdo_pgsql pdo_mysql opcache \
 && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
 && printf 'upload_max_filesize=5M\npost_max_size=6M\nexpose_php=0\n' > "$PHP_INI_DIR/conf.d/uploads.ini" \
 && printf 'opcache.enable=1\nopcache.validate_timestamps=0\nopcache.memory_consumption=64\nopcache.max_accelerated_files=2000\n' > "$PHP_INI_DIR/conf.d/zz-speed.ini"

WORKDIR /app
# the base image comes with a sample site; nothing but the folders below belongs here
RUN rm -rf /app/public
COPY Caddyfile /etc/caddy/Caddyfile
# a mistake in the web server's settings stops the build here, and the live version stays up
RUN frankenphp validate --config /etc/caddy/Caddyfile --adapter caddyfile
COPY admin ./admin
COPY api ./api
COPY app ./app
COPY storage ./storage

# Vercel sits in front and sets the forwarded headers (visitor IP, https) itself.
ENV PORT=80 TRUST_PROXY=1
CMD ["frankenphp", "run", "--config", "/etc/caddy/Caddyfile"]
