# Dockerfile de LABORATORIO para la API Laravel (práctica 4.1, IS-803).
# La imagen solo contiene código y dependencias; las variables y secretos se
# inyectan en tiempo de ejecución con `docker run --env-file .env.docker`.

# Imagen base elegida: PHP 8.4 CLI. La guía sugiere php:8.3-cli, pero el
# composer.lock de este proyecto resuelve symfony/console v8.1.6, que exige
# PHP >= 8.4.1. composer.json pide PHP ^8.3 y Laravel 13.31 admite 8.3+,
# por lo que 8.4 es la versión más cercana compatible.
FROM php:8.4-cli

# Dependencias del sistema necesarias para compilar las extensiones de base de
# datos y para que Composer pueda descomprimir paquetes.
RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        libpq-dev \
        libsqlite3-dev \
        unzip \
    && rm -rf /var/lib/apt/lists/*

# Extensiones PHP:
# - pdo_pgsql: el .env local del proyecto usa DB_CONNECTION=pgsql.
# - pdo_sqlite: el .env.example y el .env.docker de laboratorio usan SQLite,
#   de modo que los contenedores no dependan de un servidor externo.
RUN docker-php-ext-install -j"$(nproc)" pdo_pgsql pdo_sqlite

# Composer se copia desde su imagen oficial; no se guardan credenciales.
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Composer se ejecuta como root dentro de la imagen de laboratorio.
ENV COMPOSER_ALLOW_SUPERUSER=1 \
    COMPOSER_NO_INTERACTION=1

# Directorio de trabajo de la aplicación.
WORKDIR /app

# Se copia el código. .dockerignore deja fuera .env, .env.*, .git, vendor,
# node_modules, logs, bases SQLite y archivos de credenciales.
COPY . /app

# Las dependencias se instalan DENTRO de la imagen para que vendor no dependa
# de la máquina anfitriona. --no-dev omite PHPUnit/Pest y herramientas de
# desarrollo; --optimize-autoloader genera un autoloader apto para ejecución.
RUN composer install --no-dev --optimize-autoloader --prefer-dist \
    && mkdir -p storage/logs storage/framework/cache storage/framework/sessions storage/framework/views bootstrap/cache

# Puerto que usa el servidor embebido de Laravel dentro del contenedor.
EXPOSE 8000

# Servidor SOLO para laboratorio. En producción se debe usar un servidor
# adecuado (por ejemplo, PHP-FPM detrás de Nginx o FrankenPHP) y no artisan serve.
CMD ["php", "artisan", "serve", "--host=0.0.0.0", "--port=8000"]
