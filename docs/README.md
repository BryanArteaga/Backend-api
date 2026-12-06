# Práctica 4.1 — Arquitecturas de ejecución y aislamiento de procesos

**Estudiante:** Bryan Arteaga  
**Asignatura:** IS-803  
**Grupo:** 03  
**Tema:** 4.1 Arquitecturas de ejecución y aislamiento de procesos  
**Fecha:** 5 de diciembre de 2026  
**Repositorio:** `Backend-api` (rama `practica-4.1`)

> Este documento es el informe de la práctica. Por indicación de la entrega, toda la documentación se mantiene en Markdown dentro de `docs/`; el PDF se obtiene a partir de este archivo. Las evidencias manuales, con comandos y salidas, están en `docs/EVIDENCIAS_PRUEBAS_MANUALES.md`.

## 1. Descripción

El objetivo fue contenerizar la API Laravel del repositorio, verificar el endpoint `GET /api/health`, construir una imagen Docker reproducible y arrancar dos contenedores de esa misma imagen con puertos distintos en el equipo anfitrión. Después se detuvo una instancia y se comprobó que la otra seguía respondiendo, para demostrar el aislamiento de procesos, puertos y ciclo de vida.

La imagen se llama `is803-api:v1`. Los contenedores son `api-a` (host `8000`) y `api-b` (host `8001`). Ambos escuchan en el puerto `8000` dentro de su propio contenedor.

## 2. Requisitos y entorno usado

| Herramienta | Versión observada |
|---|---|
| Docker Engine | 29.10.1 |
| PHP del anfitrión | 8.5.13 |
| Composer | 2.10.3 |
| Laravel | 13.31.0 |
| curl | incluido en el sistema |

La aplicación se ejecutó fuera del contenedor con `php artisan serve` y dentro del contenedor con la imagen `php:8.4-cli`. El anfitrión tiene PHP 8.5, pero la imagen usa 8.4 porque es la versión compatible más cercana al requisito del proyecto, como se explica en la sección 4.

## 3. Estructura de los entregables

| Archivo | Función |
|---|---|
| `Dockerfile` | Define la imagen de laboratorio, las extensiones, Composer, el puerto y el comando de arranque. |
| `.dockerignore` | Excluye secretos, dependencias del anfitrión, logs, bases locales y artefactos de desarrollo del contexto de build. |
| `.env.docker.example` | Plantilla de variables de entorno con valores ficticios; no contiene secretos reales. |
| `.gitignore` | Incluye `.env.docker` para que el archivo con la clave real no se versione. |
| `routes/api.php` | Contiene la ruta pública `GET /api/health`. |
| `docs/README.md` | Este informe. |
| `docs/EVIDENCIAS_PRUEBAS_MANUALES.md` | Único archivo de evidencias manuales, con comandos y salidas. |

## 4. Verificación del backend fuera del contenedor

Primero se comprobó que el proyecto no tenía la ruta `/api/health`. Se agregó en `routes/api.php`, sin autenticación y con la forma exacta solicitada:

```php
Route::get('/health', function () {
    return response()->json(['status' => 'ok'], 200);
});
```

La ruta se verificó con:

```bash
php artisan route:list --path=api/health
php artisan serve --host=127.0.0.1 --port=8000
curl -sS -i http://127.0.0.1:8000/api/health
```

Resultado observado:

```text
 HTTP/1.1 200 OK
 Host: 127.0.0.1:8000
 Connection: close
 X-Powered-By: PHP/8.5.13
 Cache-Control: no-cache, private
 Date: Sun, 06 Dec 2026 04:11:31 GMT
 Content-Type: application/json
 Access-Control-Allow-Origin: *

 {"status":"ok"}
```

El servidor local se detuvo después de la prueba para liberar el puerto `8000` antes de arrancar los contenedores.

## 5. Elección de la imagen base

`composer.json` exige `php: ^8.3` y Laravel 13.31.0 también declara `php: ^8.3`. La guía sugiere `php:8.3-cli`, pero esa imagen no sirve con el `composer.lock` actual:

```text
composer.json require.php: ^8.3
symfony/console v8.1.6 exige php >=8.4.1
laravel/framework v13.31.0 php ^8.3
```

El lock resuelve `symfony/console v8.1.6`, que requiere PHP `>= 8.4.1`; además hay 16 paquetes con esa misma exigencia. Por eso se eligió `php:8.4-cli`, la versión más cercana compatible. La imagen final reportó PHP 8.4.28 en la cabecera `X-Powered-By`.

Extensiones instaladas:

- `pdo_pgsql`: el `.env` local del proyecto usa `DB_CONNECTION=pgsql`.
- `pdo_sqlite`: `.env.example` y el `.env.docker` de laboratorio usan SQLite, lo que permite que los contenedores no dependan de un servidor externo.
- No se instaló `pdo_mysql` porque ninguna configuración del repositorio usa MySQL.

Dependencias del sistema: `libpq-dev` para PostgreSQL, `libsqlite3-dev` para SQLite y `unzip` para que Composer pueda extraer paquetes. Composer se copia desde la imagen oficial `composer:2`.

## 6. Dockerfile comentado

```dockerfile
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
```

## 7. Cómo se instalan las dependencias

Las dependencias de PHP se instalan en dos capas:

1. **Sistema:** `apt-get` instala `libpq-dev`, `libsqlite3-dev` y `unzip`.
2. **PHP:** `docker-php-ext-install` compila `pdo_pgsql` y `pdo_sqlite`.
3. **Aplicación:** `composer install --no-dev --optimize-autoloader --prefer-dist` se ejecuta dentro de `/app`.

La decisión de ejecutar Composer dentro de la imagen evita que `vendor/` dependa de la máquina anfitriona y hace que la imagen sea reproducible. `--no-dev` excluye PHPUnit, Pest, Pint y otras herramientas de desarrollo. No se copia el `vendor/` local porque `.dockerignore` lo excluye.

## 8. Puerto expuesto y arranque

`EXPOSE 8000` documenta el puerto interno. El comando de arranque es:

```dockerfile
CMD ["php", "artisan", "serve", "--host=0.0.0.0", "--port=8000"]
```

`--host=0.0.0.0` es necesario para que el servidor acepte conexiones desde fuera del contenedor. `artisan serve` es un servidor de laboratorio; en producción se debe usar PHP-FPM con Nginx, FrankenPHP u otro servidor preparado para concurrencia y seguridad.

Los dos contenedores usan el mismo puerto interno `8000`, pero se publican en puertos distintos del anfitrión:

- `api-a`: `-p 8000:8000`
- `api-b`: `-p 8001:8000`

## 9. Variables de entorno

La imagen no incluye `.env` ni claves. La plantilla `.env.docker.example` contiene valores ficticios y deja `APP_KEY` vacía. El archivo real se genera así, sin mostrar la clave:

```bash
cp .env.docker.example .env.docker
php artisan key:generate --env=docker
```

`--env=docker` hace que Laravel use `.env.docker` como archivo de entorno y escriba allí la clave. `.env.docker` está en `.gitignore`, por lo que no se versiona.

En ejecución, las variables se pasan con `--env-file .env.docker`. Las principales son:

| Variable | Uso en la práctica |
|---|---|
| `APP_ENV=production` | Entorno de ejecución del contenedor. |
| `APP_KEY` | Clave generada localmente; no se documenta ni se versiona. |
| `APP_DEBUG=false` | Evita mostrar detalles internos en las respuestas. |
| `DB_CONNECTION=sqlite` | Base autocontenida para el laboratorio. |
| `DB_DATABASE=/app/database/database.sqlite` | Ruta interna de la base SQLite. |
| `SESSION_DRIVER=file`, `CACHE_STORE=file` | Evitan que `/api/health` dependa de la base. |
| `LOG_CHANNEL=stderr` | Laravel usa el canal `stderr` de `config/logging.php` (`php://stderr`); los logs se ven con `docker logs api-a`. |
| `APP_INSTANCE=lab` | Marcador opcional; no altera la respuesta de `/api/health`. |

`/api/health` no consulta la base de datos ni la sesión, así que responde aunque no exista el archivo SQLite. Esto es intencional para que la prueba de salud mida disponibilidad del proceso HTTP y no la configuración de persistencia.

## 10. Exclusiones del contexto de build (`.dockerignore`)

| Patrón | Justificación |
|---|---|
| `.env`, `.env.*` | Evitan enviar el entorno local, `.env.docker` y cualquier variante con secretos. Las variables se pasan con `--env-file`. |
| `.git`, `.gitignore`, `.gitattributes` | Metadatos de Git que no se necesitan para ejecutar la aplicación. |
| `vendor` | Se reconstruye dentro de la imagen con Composer; copiar el del anfitrión rompe la reproducibilidad. |
| `node_modules` | Dependencias de JavaScript del anfitrión; la API no las necesita para `artisan serve`. |
| `tests`, `phpunit.xml` | La práctica no usa pruebas automatizadas y no se requieren en la imagen. |
| `docs`, `README.md`, `.editorconfig`, `.npmrc` | Documentación y configuración de desarrollo; `.npmrc` podría contener configuración de registro. |
| `public/build`, `public/hot` | Artefactos de compilación de Vite y archivo de recarga en caliente, propios del desarrollo. |
| `storage/logs/*` | Logs locales del anfitrión; el contenedor usa `LOG_CHANNEL=stderr` y la imagen no debe incluir logs. |
| `database/*.sqlite` | Bases de datos locales con posibles datos; los datos no se empaquetan. |
| `bootstrap/cache/*.php` | Cachés generadas que se reconstruyen al instalar dependencias. |
| `auth.json`, `*.pem`, `*.key`, `*.p12`, `*.pfx`, `id_rsa*`, `credentials*`, `secrets*`, `.aws`, `.ssh`, `.docker` | Patrones de archivos que podrían contener credenciales o claves privadas. |

`.env.docker` no se lista por separado porque `.env.*` ya lo excluye.

## 11. Construcción de la imagen

```bash
docker build -t is803-api:v1 .
docker images is803-api:v1
```

Resultado observado:

```text
Successfully built b01456c025a6
Successfully tagged is803-api:v1

IMAGE          ID             DISK USAGE   CONTENT SIZE   EXTRA
is803-api:v1   b01456c025a6        872MB          208MB
```

La imagen contiene `vendor/` generado dentro del contenedor y no contiene `.env` ni `.env.docker`.

## 12. Verificación de que la imagen no contiene secretos

```bash
docker run --rm is803-api:v1 ls -la /app
docker run --rm is803-api:v1 sh -c 'find /app -maxdepth 1 -name ".env*" -print'
docker run --rm is803-api:v1 sh -c 'test ! -e /app/.env && test ! -e /app/.env.docker && echo "OK: sin .env ni .env.docker en la imagen"'
```

Resultado observado:

```text
total 372
drwxr-xr-x  1 root root   4096 Dec  6 04:13 .
drwxr-xr-x  1 root root   4096 Dec  6 04:14 ..
-rw-r--r--  1 root root    783 Dec  6 04:12 .dockerignore
-rw-r--r--  1 root root   2329 Dec  6 04:12 Dockerfile
drwxr-xr-x  5 root root   4096 Aug 25 16:26 app
-rwxr-xr-x  1 root root    425 Aug 25 16:26 artisan
drwxr-xr-x  1 root root   4096 Aug 25 16:26 bootstrap
-rw-r--r--  1 root root   2713 Sep  8 16:10 composer.json
-rw-r--r--  1 root root 310255 Sep  8 16:10 composer.lock
drwxr-xr-x  2 root root   4096 Sep  8 16:10 config
drwxr-xr-x  5 root root   4096 Sep  8 16:28 database
-rw-r--r--  1 root root    461 Aug 25 16:26 package.json
drwxr-xr-x  2 root root   4096 Aug 25 16:26 public
drwxr-xr-x  5 root root   4096 Aug 25 16:26 resources
drwxr-xr-x  2 root root   4096 Sep  8 16:10 routes
drwxr-xr-x  5 root root   4096 Aug 25 16:26 storage
drwxr-xr-x 28 root root   4096 Dec  6 04:13 vendor
-rw-r--r--  1 root root    632 Aug 25 16:26 vite.config.js

OK: sin .env ni .env.docker en la imagen
```

El comando `find` no imprimió ninguna ruta, lo que confirma que no hay archivos `.env*` en la raíz de `/app`.

## 13. Dos contenedores desde la misma imagen

```bash
docker run -d --name api-a -p 8000:8000 --env-file .env.docker is803-api:v1
docker run -d --name api-b -p 8001:8000 --env-file .env.docker is803-api:v1
docker ps --filter name=api- --format 'table {{.Names}}\t{{.ID}}\t{{.Image}}\t{{.Status}}\t{{.Ports}}'
```

Resultado observado:

```text
NAMES     CONTAINER ID   IMAGE          STATUS         PORTS
api-b     c9a691b04cb6   is803-api:v1   Up 3 seconds   0.0.0.0:8001->8000/tcp, [::]:8001->8000/tcp
api-a     3e4352450100   is803-api:v1   Up 3 seconds   0.0.0.0:8000->8000/tcp, [::]:8000->8000/tcp
```

## 14. Consulta de `/api/health` antes de detener nada

```bash
curl -sS -i http://localhost:8000/api/health
curl -sS -i http://localhost:8001/api/health
```

Resultado observado:

```text
HTTP/1.1 200 OK
Host: localhost:8000
Connection: close
X-Powered-By: PHP/8.4.28
Cache-Control: no-cache, private
Date: Sun, 06 Dec 2026 04:14:49 GMT
Content-Type: application/json
Access-Control-Allow-Origin: *

{"status":"ok"}
```

```text
HTTP/1.1 200 OK
Host: localhost:8001
Connection: close
X-Powered-By: PHP/8.4.28
Cache-Control: no-cache, private
Date: Sun, 06 Dec 2026 04:14:49 GMT
Content-Type: application/json
Access-Control-Allow-Origin: *

{"status":"ok"}
```

Ambas instancias respondieron `200` con el mismo cuerpo `{"status":"ok"}`.

## 15. Cómo se distinguieron las dos instancias

No se cambió la forma del JSON de `/api/health`. La distinción se hizo por metadatos de Docker:

```bash
docker ps --filter name=api- --format 'table {{.Names}}\t{{.ID}}\t{{.Image}}\t{{.Status}}\t{{.Ports}}'
docker port api-a
docker port api-b
docker inspect -f '{{.Name}} | ID={{.Id}} | IP={{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}} | Ports={{json .NetworkSettings.Ports}}' api-a api-b
docker top api-a -o pid,cmd
docker top api-b -o pid,cmd
```

Resultado observado:

```text
8000/tcp -> 0.0.0.0:8000
8000/tcp -> [::]:8000
8000/tcp -> 0.0.0.0:8001
8000/tcp -> [::]:8001

/api-a | ID=3e435245010004d19043d1654ac95c1271c1b5731ca8b3ec8fc3a18acae69a9a | IP=172.17.0.2 | Ports={"8000/tcp":[{"HostIp":"0.0.0.0","HostPort":"8000"},{"HostIp":"::","HostPort":"8000"}]}
/api-b | ID=c9a691b04cb6bda2d206e0ef8640f9f6c06ea79796a0ac6e37f18fb78c696107 | IP=172.17.0.3 | Ports={"8000/tcp":[{"HostIp":"0.0.0.0","HostPort":"8001"},{"HostIp":"::","HostPort":"8001"}]}

PID                 CMD
29537               php artisan serve --host=0.0.0.0 --port=8000
29636               /usr/local/bin/php -S 0.0.0.0:8000 /app/vendor/laravel/framework/src/Illuminate/Foundation/Console/../resources/server.php
PID                 CMD
29626               php artisan serve --host=0.0.0.0 --port=8000
29672               /usr/local/bin/php -S 0.0.0.0:8000 /app/vendor/laravel/framework/src/Illuminate/Foundation/Console/../resources/server.php
```

| Instancia | Contenedor | ID corto | Puerto del anfitrión | Puerto interno | IP interna | Procesos |
|---|---|---|---|---|---|---|
| A | `api-a` | `3e4352450100` | `8000` | `8000/tcp` | `172.17.0.2` | PIDs 29537 y 29636 |
| B | `api-b` | `c9a691b04cb6` | `8001` | `8000/tcp` | `172.17.0.3` | PIDs 29626 y 29672 |

Cada contenedor tiene su propio ID, su propia dirección IP, su propio proceso `artisan serve` y su propio mapeo de puertos. El nombre, el ID, el puerto del anfitrión y `docker inspect` permiten identificar cuál es cuál sin modificar la respuesta de la API. Si se quisiera añadir un marcador, se podría usar `-e APP_INSTANCE=api-a` o `-e APP_INSTANCE=api-b`; no se hizo porque no era necesario y la respuesta debía permanecer idéntica.

## 16. Detener `api-b` y comprobar el aislamiento

```bash
docker stop api-b
docker ps -a --filter name=api- --format 'table {{.Names}}\t{{.ID}}\t{{.Status}}\t{{.Ports}}'
curl -sS -i http://localhost:8000/api/health
curl -sS -i http://localhost:8001/api/health
```

Resultado observado:

```text
api-b
```

```text
NAMES     CONTAINER ID   STATUS                                PORTS
api-b     c9a691b04cb6   Exited (137) Less than a second ago   
api-a     3e4352450100   Up 21 seconds                         0.0.0.0:8000->8000/tcp, [::]:8000->8000/tcp
```

`api-a` siguió respondiendo:

```text
HTTP/1.1 200 OK
Host: localhost:8000
Connection: close
X-Powered-By: PHP/8.4.28
Cache-Control: no-cache, private
Date: Sun, 06 Dec 2026 04:15:03 GMT
Content-Type: application/json
Access-Control-Allow-Origin: *

{"status":"ok"}
```

`api-b` falló porque ya no había ningún proceso escuchando en el puerto publicado `8001`:

```text
curl: (7) Failed to connect to localhost port 8001 after 1 ms: Could not connect to server
```

El código de salida de `curl` fue `7` (no se pudo conectar). El contenedor quedó con `Exited (137)`. Se confirmó con `docker inspect` y con `/proc/1` que `php artisan serve` es el PID 1 del contenedor. Docker envía `SIGTERM` al PID 1, pero `artisan serve` no tiene registrado un manejador para esa señal: Laravel solo instala el trap de señales si la extensión `pcntl` está disponible, y la imagen no la incluye. Además, en Linux el PID 1 no aplica por sí solo la acción por defecto de `SIGTERM`. Docker espera el tiempo de gracia (10 s por defecto) y luego envía `SIGKILL`, que no se puede capturar; de ahí el código `128 + 9 = 137`. Esto no afectó a `api-a`. Mejora opcional: instalar `pcntl`, usar `docker run --init` o un entrypoint que reenvíe señales; no se cambió el Dockerfile.

Esto demuestra el aislamiento: cada contenedor tiene su propio proceso, su propio espacio de red, su propio puerto interno y su propio ciclo de vida. Detener `api-b` no detuvo el proceso de `api-a` ni afectó su puerto `8000`. La imagen compartida tampoco se modificó.

## 17. Reiniciar `api-b`

```bash
docker start api-b
docker ps --filter name=api- --format 'table {{.Names}}\t{{.ID}}\t{{.Status}}\t{{.Ports}}'
curl -sS -i http://localhost:8001/api/health
```

Resultado observado:

```text
api-b
```

```text
NAMES     CONTAINER ID   STATUS              PORTS
api-b     c9a691b04cb6   Up 3 seconds        0.0.0.0:8001->8000/tcp, [::]:8001->8000/tcp
api-a     3e4352450100   Up About a minute   0.0.0.0:8000->8000/tcp, [::]:8000->8000/tcp
```

```text
HTTP/1.1 200 OK
Host: localhost:8001
Connection: close
X-Powered-By: PHP/8.4.28
Cache-Control: no-cache, private
Date: Sun, 06 Dec 2026 04:16:28 GMT
Content-Type: application/json
Access-Control-Allow-Origin: *

{"status":"ok"}
```

La respuesta regresó porque el contenedor conserva su sistema de archivos escribible y su configuración de ejecución entre `stop` y `start`. La imagen, en cambio, es inmutable: no guarda el estado de ejecución, los procesos ni los cambios hechos en la capa escribible de un contenedor. Un contenedor es una instancia ejecutable de la imagen; se puede detener, arrancar, reiniciar o eliminar sin modificar la imagen original.

## 18. Variables de entorno y persistencia

**Por qué no se meten en la imagen.** Una imagen se comparte y se puede inspeccionar con `docker history`, `docker inspect` o extrayendo sus capas. Si se copiara `.env` dentro, la `APP_KEY`, contraseñas de base de datos o tokens quedarían grabados en una capa y podrían filtrarse. Por eso el Dockerfile no copia `.env`, `.dockerignore` lo excluye y las variables se pasan en tiempo de ejecución.

**Por qué se usa `--env-file`.** `docker run --env-file .env.docker` inyecta las variables en el proceso del contenedor sin modificar la imagen. El mismo artefacto `is803-api:v1` se puede ejecutar en desarrollo, laboratorio o producción cambiando únicamente el archivo de entorno. La clave real generada con `php artisan key:generate --env=docker` vive solo en `.env.docker`, que está ignorado por Git.

**Qué pasa con la base de datos y los logs si se elimina el contenedor.** La base SQLite (`database/database.sqlite`) y las sesiones o caché de archivos se escriben en la capa escribible del contenedor y se pierden al ejecutar `docker rm`. Con `LOG_CHANNEL=stderr`, valor de `.env.docker.example` y canal definido en `config/logging.php` con `php://stderr`, Laravel no escribe `storage/logs/laravel.log`: envía sus logs a la salida de error del contenedor. El servidor embebido también escribe sus trazas de acceso en esa salida. Docker las captura con su driver de logs y se consultan con `docker logs api-a` o `docker logs -f api-a`; sobreviven a `stop`/`start`, pero con el driver `json-file` por defecto se eliminan al hacer `docker rm`. La imagen no contiene esos datos y no se entera de los cambios. En esta práctica no se montaron volúmenes porque el objetivo era demostrar el ciclo de vida y el aislamiento, y `/api/health` no depende de datos persistentes.

Para ver los logs del contenedor:

```bash
docker logs api-a
docker logs -f api-a
docker logs --tail 100 api-a
```

No se escribe en `storage/logs` mientras se mantenga `LOG_CHANNEL=stderr`. Para conservar logs en archivo habría que cambiar a un canal `single` o `daily`, montar `storage/logs` y asumir esa configuración; no se hizo porque la plantilla y el canal `stderr` del repositorio ya coinciden.

**Volúmenes que harían falta en un caso real.** Para conservar datos habría que montar, como mínimo:

| Dato | Volumen sugerido | Motivo |
|---|---|---|
| Base SQLite | `-v api-db:/app/database` | Conservar `database.sqlite` al recrear el contenedor. |
| Logs | Driver de logs de Docker (por ejemplo, `journald`, `syslog` o `fluentd`) | Con `LOG_CHANNEL=stderr` no se escribe en `storage/logs`; para persistirlos tras `docker rm` se usa un driver externo. Montar `storage/logs` solo tendría sentido si se cambia a un canal de archivo. |
| Archivos subidos | `-v api-storage:/app/storage/app` | Persistir archivos de la aplicación. |
| Sesiones/caché de archivos | `-v api-framework:/app/storage/framework` | Mantener sesiones y caché si se usan drivers de archivo. |

Si se usara PostgreSQL o MySQL externos, la persistencia correspondería al servidor de base de datos o a su propio volumen, no al contenedor de la API. Con `LOG_CHANNEL=stderr` los logs ya se envían a la salida del contenedor; para conservarlos más allá de `docker rm` se debe configurar un driver de logs externo o cambiar a un canal de archivo y montar `storage/logs`.

## 19. Diagrama de la práctica

```text
Equipo anfitrión
┌──────────────────────────────────────────────────────────────┐
│  localhost:8000                  localhost:8001              │
│       │                               │                      │
│       ▼                               ▼                      │
│  ┌─────────────┐                 ┌─────────────┐             │
│  │  api-a      │                 │  api-b      │             │
│  │ 172.17.0.2  │                 │ 172.17.0.3  │             │
│  │ :8000       │                 │ :8000       │             │
│  │ artisan     │                 │ artisan     │             │
│  └──────┬──────┘                 └──────┬──────┘             │
│         └──────────────┬────────────────┘                    │
│                        ▼                                     │
│              imagen inmutable is803-api:v1                    │
│              (código + vendor, sin .env)                      │
└──────────────────────────────────────────────────────────────┘
```

## 20. Decisiones técnicas y dificultades

- **PHP 8.4 en lugar de 8.3.** La guía sugería `php:8.3-cli`, pero el lock resuelve `symfony/console v8.1.6`, que exige PHP `>= 8.4.1`. Se documentó el motivo y se usó `php:8.4-cli`.
- **Dos extensiones de base de datos.** El `.env` local usa PostgreSQL y `.env.example` usa SQLite. Se instalaron `pdo_pgsql` y `pdo_sqlite` para cubrir ambos casos; el contenedor de laboratorio usa SQLite para no depender de un servidor externo.
- **Composer dentro de la imagen.** Se ejecutó `composer install --no-dev --optimize-autoloader` en el build para que `vendor/` no dependa del anfitrión. Esto también permitió verificar que la imagen funciona sin el `vendor/` local.
- **Sin secretos en la imagen.** `.env` y `.env.*` están en `.dockerignore`; la plantilla `.env.docker.example` no contiene valores reales. La comprobación con `ls` y `find` confirmó la ausencia de `.env` y `.env.docker`.
- **Sin volúmenes en esta práctica.** Se explicó qué se perdería y qué volúmenes harían falta, pero no se montaron porque `/api/health` no usa base de datos y los logs se consultan con `docker logs`; el objetivo era el aislamiento.
- **Sin pruebas automatizadas.** La práctica se verificó manualmente con `curl` y comandos de Docker, como pedía el enunciado.
- **Repositorio sin Git inicial.** La carpeta no tenía `.git`; se inicializó un repositorio local en la rama `practica-4.1` con un commit de línea base para poder trabajar de forma ordenada. No se modificó código existente salvo la ruta `/api/health` y los archivos de la práctica.
- **Dificultad de la clave.** `php artisan key:generate --env=docker` se ejecutó sobre `.env.docker` y se comprobó que `.env` local no cambiara; la clave no se mostró en ningún momento.
- **Alcance de laboratorio.** La imagen corre como `root` y usa `artisan serve`. Para producción se recomienda un usuario no privilegiado, PHP-FPM detrás de Nginx o FrankenPHP, OPcache y un `HEALTHCHECK`; nada de eso era necesario para demostrar el aislamiento pedido.

## 21. Limpieza y estado final

No se eliminaron imágenes ni contenedores. Al terminar, `api-a` queda en ejecución y `api-b` también quedó arrancado después de la prueba de reinicio. El estado final se obtiene con:

```bash
docker ps --filter name=api- --format 'table {{.Names}}\t{{.ID}}\t{{.Image}}\t{{.Status}}\t{{.Ports}}'
```

Las evidencias completas de los comandos y las salidas están en `docs/EVIDENCIAS_PRUEBAS_MANUALES.md`. Para una limpieza manual posterior, los comandos serían:

```bash
docker stop api-a api-b
docker rm api-a api-b
docker rmi is803-api:v1
```

No se ejecutaron para conservar las evidencias y dejar `api-a` en ejecución.

## 22. Correspondencia con la guía y el enunciado

| Requisito | Dónde se cumple |
|---|---|
| Backend funciona fuera del contenedor | Sección 4 y evidencias, fase 1. |
| `GET /api/health` devuelve `{"status":"ok"}` | `routes/api.php`, sección 4. |
| Imagen base y justificación | Sección 5. |
| Extensiones necesarias y Composer | Secciones 5 y 7. |
| `WORKDIR /app`, copia del código y `composer install` dentro de la imagen | Dockerfile y sección 7. |
| `EXPOSE 8000` y `CMD` de laboratorio | Sección 8. |
| Variables y secretos fuera de la imagen | Secciones 9 y 12. |
| `.dockerignore` justificado | Sección 10. |
| `.env.docker.example` y `.gitignore` | Sección 9. |
| Build y `docker images` | Sección 11. |
| Verificación de ausencia de `.env` | Sección 12. |
| Dos contenedores con puertos distintos | Sección 13. |
| Health en ambos puertos antes de detener | Sección 14. |
| Distinción de instancias sin cambiar el JSON | Sección 15. |
| Detener una instancia y comprobar la otra | Sección 16. |
| Reiniciar y comprobar que responde | Sección 17. |
| Variables, persistencia y volúmenes | Sección 18. |
| Limpieza documentada y `api-a` en ejecución | Sección 21. |
| Evidencias manuales con comandos y salidas | `docs/EVIDENCIAS_PRUEBAS_MANUALES.md`. |
| Informe con nombre, Dockerfile, comandos, respuestas y explicación | Este documento. |

## 23. Contribución individual

La práctica fue realizada de forma individual por **Bryan Arteaga**. Todas las actividades —verificación local, diseño del Dockerfile, construcción de la imagen, ejecución de los dos contenedores, pruebas de salud, detención y reinicio, y documentación— corresponden a su trabajo.

El repositorio quedó en la rama `practica-4.1`. Este entorno no tenía un remoto configurado; la URL del repositorio se debe agregar al publicarlo.
