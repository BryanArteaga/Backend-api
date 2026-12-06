# Evidencias de pruebas manuales — Práctica 4.1 (IS-803)

**Estudiante:** Bryan Arteaga
**Práctica:** 4.1 Arquitecturas de ejecución y aislamiento de procesos
**Grupo:** 03
**Fecha:** 5 de diciembre de 2026

Este es el único archivo de evidencias de la práctica. Todas las comprobaciones se hicieron a mano con `curl` y comandos de Docker; no se escribieron pruebas automatizadas ni scripts de prueba. Las líneas `[CAPTURA: ...]` indican dónde el estudiante puede insertar una captura de pantalla; las salidas ya están copiadas como texto para que la práctica se pueda repetir sin depender de imágenes.

## 0. Entorno de ejecución

```bash
$ docker --version
Docker version 29.10.1, build tag v29.10.1

$ php -v | head -1
PHP 8.5.13 (cli) (built: Nov 19 2026 23:28:16) (NTS)

$ composer --version
Composer version 2.10.3 2026-08-27 13:34:23
PHP version 8.5.13 (/usr/bin/php8.5)

$ git branch --show-current
practica-4.1
```

[CAPTURA: terminal con las versiones de Docker, PHP, Composer y la rama del repositorio]

## 1. Verificación del backend fuera del contenedor

### 1.1. Estado inicial de las rutas

Antes de agregar la ruta, `route:list` mostraba únicamente las rutas existentes:

```bash
$ php artisan route:list --path=api
  GET|HEAD api/estado .. routes/api.php:10
  GET|HEAD api/user .. routes/api.php:6
  Showing [2] routes
```

### 1.2. Ruta agregada

Se agregó en `routes/api.php` la ruta pública, sin autenticación:

```php
Route::get('/health', function () {
    return response()->json(['status' => 'ok'], 200);
});
```

Verificación de que Laravel la registra:

```bash
$ php artisan route:list --path=api/health
  GET|HEAD api/health .. routes/api.php:7
  Showing [1] routes
```

### 1.3. Servidor local y respuesta

```bash
$ php artisan serve --host=127.0.0.1 --port=8000
 INFO Server running on [http://127.0.0.1:8000].
 Press Ctrl+C to stop the server
```

En otra terminal:

```bash
$ curl -sS -i http://127.0.0.1:8000/api/health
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

El servidor local se detuvo después de esta prueba para liberar el puerto `8000` antes de arrancar `api-a`.

[CAPTURA: terminal con `php artisan serve` y el `curl` local devolviendo 200 y `{"status":"ok"}`]

## 2. Comprobación de la versión de PHP y de la imagen base

`composer.json` exige PHP `^8.3`, pero el lock tiene paquetes que exigen una versión mayor:

```bash
$ php -r '$c=json_decode(file_get_contents("composer.json"),true); echo "composer.json require.php: ".$c["require"]["php"]."\n";'
composer.json require.php: ^8.3

$ php -r '$l=json_decode(file_get_contents("composer.lock"),true); foreach($l["packages"] as $p){ if($p["name"]==="symfony/console") echo $p["version"]." exige php ".$p["require"]["php"]."\n"; }'
v8.1.6 exige php >=8.4.1
```

Por eso no se usó `php:8.3-cli`. La imagen elegida fue `php:8.4-cli` y dentro del contenedor se comprobó:

```bash
$ docker run --rm php:8.4-cli php -r 'echo PHP_VERSION, PHP_EOL;'
8.4.28
```

También se comprobó que las dependencias de la imagen están satisfechas y que `--no-dev` excluyó PHPUnit:

```bash
$ docker run --rm is803-api:v1 php -r 'echo PHP_VERSION, PHP_EOL;'
8.4.28

$ docker run --rm is803-api:v1 sh -c 'test -d vendor/phpunit && echo "PHPUnit presente" || echo "PHPUnit ausente (--no-dev)"'
PHPUnit ausente (--no-dev)

$ docker run --rm is803-api:v1 composer check-platform-reqs --no-dev
Checking non-dev platform requirements for packages in the vendor dir
composer-runtime-api 2.2.2      success
ext-ctype            *          success provided by symfony/polyfill-ctype
ext-dom              20031129   success
ext-fileinfo         8.4.28     success
ext-filter           8.4.28     success
ext-hash             8.4.28     success
ext-iconv            8.4.28     success
ext-json             8.4.28     success
ext-libxml           8.4.28     success
ext-mbstring         *          success provided by symfony/polyfill-mbstring
ext-openssl          8.4.28     success
ext-pcre             8.4.28     success
ext-session          8.4.28     success
ext-tokenizer        8.4.28     success
php                  8.4.28     success
```

[CAPTURA: salida de `php -v` dentro de la imagen y de `composer check-platform-reqs`]

## 3. Preparación de variables de entorno

La plantilla `.env.docker.example` deja `APP_KEY` vacía y no contiene secretos reales:

```bash
$ grep -nE '^APP_KEY=' .env.docker.example
8:APP_KEY=
```

El archivo real se generó localmente con:

```bash
$ cp .env.docker.example .env.docker
$ php artisan key:generate --env=docker
 INFO Application key set successfully.
```

La clave no se muestra en este documento. Se comprobó que `.env` local no cambió y que `.env.docker` está ignorado por Git:

```bash
$ git check-ignore -v .env.docker
.gitignore:6:.env.docker	.env.docker
```

[CAPTURA: terminal con `git check-ignore` confirmando que `.env.docker` está ignorado; no capturar el contenido de la clave]

## 4. Construcción de la imagen

[CAPTURA: Dockerfile completo con sus comentarios y .dockerignore en el editor]

```bash
$ docker build -t is803-api:v1 .
DEPRECATED: The legacy builder is deprecated and will be removed in a future release.
            Install the buildx component to build images with BuildKit:
            https://docs.docker.com/go/buildx/

Sending build context to Docker daemon  798.7kB
Step 1/10 : FROM php:8.4-cli
8.4-cli: Pulling from library/php
...
Digest: sha256:150f2510d8d74a01a9dffa2fcaf1ec59050b9b8d6cf5c29ffa32b668f4fa0f01
Status: Downloaded newer image for php:8.4-cli
 ---> 150f2510d8d7
Step 2/10 : RUN apt-get update     && apt-get install -y --no-install-recommends         libpq-dev         libsqlite3-dev         unzip     && rm -rf /var/lib/apt/lists/*
...
Step 3/10 : RUN docker-php-ext-install -j"$(nproc)" pdo_pgsql pdo_sqlite
...
Step 4/10 : COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
...
Step 5/10 : ENV COMPOSER_ALLOW_SUPERUSER=1     COMPOSER_NO_INTERACTION=1
...
Step 6/10 : WORKDIR /app
...
Step 7/10 : COPY . /app
...
Step 8/10 : RUN composer install --no-dev --optimize-autoloader --prefer-dist     && mkdir -p storage/logs storage/framework/cache storage/framework/sessions storage/framework/views bootstrap/cache
...
Installing dependencies from lock file
Package operations: 77 installs, 0 updates, 0 removals
  - Installing doctrine/inflector (2.1.0): Extracting archive
  - Installing doctrine/lexer (3.0.1): Extracting archive
  - Installing dragonmantank/cron-expression (v3.6.0): Extracting archive
  ...
  - Installing laravel/framework (v13.31.0): Extracting archive
  - Installing laravel/sanctum (v4.3.3): Extracting archive
  - Installing laravel/tinker (v3.0.2): Extracting archive
Generating optimized autoload files
> Illuminate\Foundation\ComposerScripts::postAutoloadDump
> @php artisan package:discover --ansi
 INFO Discovering packages.
  laravel/sanctum ................................ DONE
  laravel/tinker ................................. DONE
  nesbot/carbon .................................. DONE
  nunomaduro/termwind ............................ DONE
54 packages you are using are looking for funding.
Step 9/10 : EXPOSE 8000
...
Step 10/10 : CMD ["php", "artisan", "serve", "--host=0.0.0.0", "--port=8000"]
...
Successfully built b01456c025a6
Successfully tagged is803-api:v1
```

La salida anterior está resumida con `...` en las líneas repetitivas de descarga y en la lista completa de paquetes. El build terminó con código `0`.

La imagen quedó registrada:

```bash
$ docker images is803-api:v1
IMAGE          ID             DISK USAGE   CONTENT SIZE   EXTRA
is803-api:v1   b01456c025a6        872MB          208MB
```

[CAPTURA: `docker build` terminando en `Successfully tagged is803-api:v1` y `docker images` mostrando la imagen]

## 5. Verificación de que la imagen no contiene secretos

```bash
$ docker run --rm is803-api:v1 ls -la /app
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
```

No aparece `.env` ni `.env.docker`. Se confirmó con una búsqueda explícita:

```bash
$ docker run --rm is803-api:v1 sh -c 'find /app -maxdepth 1 -name ".env*" -print'
```

La búsqueda no imprimió ninguna ruta. La comprobación final también pasó:

```bash
$ docker run --rm is803-api:v1 sh -c 'test ! -e /app/.env && test ! -e /app/.env.docker && echo "OK: sin .env ni .env.docker en la imagen"'
OK: sin .env ni .env.docker en la imagen
```

[CAPTURA: `ls -la /app` dentro del contenedor mostrando que no existe `.env`]

## 6. Arranque de los dos contenedores

```bash
$ docker run -d --name api-a -p 8000:8000 --env-file .env.docker is803-api:v1
3e435245010004d19043d1654ac95c1271c1b5731ca8b3ec8fc3a18acae69a9a

$ docker run -d --name api-b -p 8001:8000 --env-file .env.docker is803-api:v1
c9a691b04cb6bda2d206e0ef8640f9f6c06ea79796a0ac6e37f18fb78c696107
```

Estado de los contenedores:

```bash
$ docker ps --filter name=api- --format 'table {{.Names}}\t{{.ID}}\t{{.Image}}\t{{.Status}}\t{{.Ports}}'
NAMES     CONTAINER ID   IMAGE          STATUS         PORTS
api-b     c9a691b04cb6   is803-api:v1   Up 3 seconds   0.0.0.0:8001->8000/tcp, [::]:8001->8000/tcp
api-a     3e4352450100   is803-api:v1   Up 3 seconds   0.0.0.0:8000->8000/tcp, [::]:8000->8000/tcp
```

[CAPTURA: `docker ps` con `api-a` y `api-b` en ejecución y sus puertos]

## 7. `/api/health` antes de detener nada

```bash
$ curl -sS -i http://localhost:8000/api/health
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

```bash
$ curl -sS -i http://localhost:8001/api/health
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

Ambas respondieron `200` con el cuerpo exacto `{"status":"ok"}`.

[CAPTURA: dos terminales o una sola con los dos `curl` devolviendo 200]

## 8. Distinción de las dos instancias

No se cambió el JSON de `/api/health`. La identificación se hizo con el nombre, el ID, el puerto del anfitrión, la IP interna y los procesos:

```bash
$ docker port api-a
8000/tcp -> 0.0.0.0:8000
8000/tcp -> [::]:8000

$ docker port api-b
8000/tcp -> 0.0.0.0:8001
8000/tcp -> [::]:8001
```

```bash
$ docker inspect -f '{{.Name}} | ID={{.Id}} | IP={{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}} | Ports={{json .NetworkSettings.Ports}}' api-a api-b
/api-a | ID=3e435245010004d19043d1654ac95c1271c1b5731ca8b3ec8fc3a18acae69a9a | IP=172.17.0.2 | Ports={"8000/tcp":[{"HostIp":"0.0.0.0","HostPort":"8000"},{"HostIp":"::","HostPort":"8000"}]}
/api-b | ID=c9a691b04cb6bda2d206e0ef8640f9f6c06ea79796a0ac6e37f18fb78c696107 | IP=172.17.0.3 | Ports={"8000/tcp":[{"HostIp":"0.0.0.0","HostPort":"8001"},{"HostIp":"::","HostPort":"8001"}]}
```

```bash
$ docker top api-a -o pid,cmd
PID                 CMD
29537               php artisan serve --host=0.0.0.0 --port=8000
29636               /usr/local/bin/php -S 0.0.0.0:8000 /app/vendor/laravel/framework/src/Illuminate/Foundation/Console/../resources/server.php

$ docker top api-b -o pid,cmd
PID                 CMD
29626               php artisan serve --host=0.0.0.0 --port=8000
29672               /usr/local/bin/php -S 0.0.0.0:8000 /app/vendor/laravel/framework/src/Illuminate/Foundation/Console/../resources/server.php
```

Resumen:

| Instancia | Nombre | ID corto | Puerto anfitrión | Puerto interno | IP interna |
|---|---|---|---|---|---|
| A | `api-a` | `3e4352450100` | `8000` | `8000/tcp` | `172.17.0.2` |
| B | `api-b` | `c9a691b04cb6` | `8001` | `8000/tcp` | `172.17.0.3` |

Cada contenedor tiene procesos propios y un mapeo de puertos propio. La respuesta de la API es idéntica en ambos para no alterar el contrato de `/api/health`.

[CAPTURA: salida de `docker inspect` o de `docker port` para las dos instancias]

### 8.1. Comprobación de PID 1

```bash
$ docker inspect -f '{{.Name}} State.Pid={{.State.Pid}} Status={{.State.Status}}' api-b
/api-b State.Pid=31518 Status=running
```

El `State.Pid` anterior es el PID del proceso en el anfitrión. Ese número cambia cada vez que el contenedor se arranca; el valor `31518` corresponde a la ejecución posterior al reinicio de la sección 10, mientras que la tabla de la sección 8 se tomó antes de detener `api-b`. Dentro del contenedor se confirmó que el proceso es el PID 1:

```bash
$ docker exec api-b sh -c 'cat /proc/1/cmdline | tr "\0" " "; echo; grep -E "^(Name|Pid|PPid):" /proc/1/status'
php artisan serve --host=0.0.0.0 --port=8000
Name:	php
Pid:	1
PPid:	0
```

También se comprobó que la imagen no tiene la extensión `pcntl`:

```bash
$ docker exec api-b php -m | grep -i pcntl || echo 'pcntl NO está instalado'
pcntl NO está instalado
```

`php artisan serve` es el PID 1 y no registra el trap de `SIGTERM` porque Laravel solo lo instala cuando `pcntl` está disponible. Como PID 1 tampoco aplica por sí solo la acción por defecto de `SIGTERM`, Docker espera el tiempo de gracia y envía `SIGKILL`, lo que produce el código `137`.

### 8.2. Logs por stderr

La plantilla del contenedor y la configuración de Laravel coinciden en usar `stderr`:

```bash
$ grep -n '^LOG_CHANNEL=' .env.docker.example
21:LOG_CHANNEL=stderr

$ grep -n -A8 "'stderr' =>" config/logging.php
105:        'stderr' => [
106-            'driver' => 'monolog',
107-            'level' => env('LOG_LEVEL', 'debug'),
108-            'handler' => StreamHandler::class,
109-            'handler_with' => [
110-                'stream' => 'php://stderr',
111-            ],
112-            'formatter' => env('LOG_STDERR_FORMATTER'),
113-            'processors' => [PsrLogMessageProcessor::class],
```

Los logs se consultan con `docker logs`:

```bash
$ docker logs api-a 2>&1 | head -12

   INFO  Server running on [http://0.0.0.0:8000].

  Press Ctrl+C to stop the server

  2026-12-06 04:14:44 /health ...................................... ~ 0.06ms
  2026-12-06 04:14:49 /api/health .................................. ~ 0.18ms
  2026-12-06 04:15:03 /api/health .................................. ~ 0.09ms
  2026-12-06 04:15:14 /health ...................................... ~ 0.06ms
  2026-12-06 04:15:44 /health ...................................... ~ 0.12ms
  2026-12-06 04:16:14 /health ...................................... ~ 0.11ms
  2026-12-06 04:16:28 /api/health .................................. ~ 0.11ms
```

El directorio `storage/logs` está vacío en el contenedor, lo que confirma que no se está escribiendo `laravel.log`:

```bash
$ docker exec api-a sh -c 'ls -la /app/storage/logs'
total 8
drwxr-xr-x 2 root root 4096 Sep  8 16:09 .
drwxr-xr-x 5 root root 4096 Aug 25 16:26 ..
```

Con el driver `json-file` por defecto, los logs se conservan entre `stop` y `start`, pero se eliminan al hacer `docker rm`; para persistirlos se necesita un driver de logs externo o cambiar a un canal de archivo y montar `storage/logs`.

## 9. Detener `api-b` y comprobar cuál sigue respondiendo

```bash
$ docker stop api-b
api-b
```

Estado posterior:

```bash
$ docker ps -a --filter name=api- --format 'table {{.Names}}\t{{.ID}}\t{{.Status}}\t{{.Ports}}'
NAMES     CONTAINER ID   STATUS                                PORTS
api-b     c9a691b04cb6   Exited (137) Less than a second ago
api-a     3e4352450100   Up 21 seconds                         0.0.0.0:8000->8000/tcp, [::]:8000->8000/tcp
```

`api-a` siguió respondiendo:

```bash
$ curl -sS -i http://localhost:8000/api/health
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

`api-b` ya no respondió:

```bash
$ curl -sS -i http://localhost:8001/api/health
curl: (7) Failed to connect to localhost port 8001 after 1 ms: Could not connect to server

$ echo $?
7
```

El código `7` de `curl` significa que no se pudo establecer la conexión. El contenedor quedó en `Exited (137)` porque `docker stop` envió `SIGTERM` y, al no terminar dentro del tiempo de gracia, Docker lo terminó con `SIGKILL` (`128 + 9 = 137`). Esto no afectó a `api-a`.

[CAPTURA: `docker stop api-b`, `docker ps` con `api-b` detenido y `curl` fallando en 8001 mientras 8000 sigue en 200]

## 10. Reiniciar `api-b`

```bash
$ docker start api-b
api-b

$ docker ps --filter name=api- --format 'table {{.Names}}\t{{.ID}}\t{{.Status}}\t{{.Ports}}'
NAMES     CONTAINER ID   STATUS              PORTS
api-b     c9a691b04cb6   Up 3 seconds        0.0.0.0:8001->8000/tcp, [::]:8001->8000/tcp
api-a     3e4352450100   Up About a minute   0.0.0.0:8000->8000/tcp, [::]:8000->8000/tcp
```

La respuesta regresó:

```bash
$ curl -sS -i http://localhost:8001/api/health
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

También se comprobó que `api-a` seguía respondiendo:

```bash
$ curl -sS -i http://localhost:8000/api/health
HTTP/1.1 200 OK
Host: localhost:8000
Connection: close
X-Powered-By: PHP/8.4.28
Cache-Control: no-cache, private
Date: Sun, 06 Dec 2026 04:16:28 GMT
Content-Type: application/json
Access-Control-Allow-Origin: *

{"status":"ok"}
```

[CAPTURA: `docker start api-b` y los dos `curl` devolviendo 200 después del reinicio]

## 11. Estado final y limpieza

No se eliminaron ni la imagen ni los contenedores. Al terminar, `api-a` está en ejecución y `api-b` también quedó arrancado después de la prueba de reinicio. El estado final se consulta solo para las instancias de la práctica:

```bash
$ docker ps --filter name=api- --format 'table {{.Names}}\t{{.ID}}\t{{.Image}}\t{{.Status}}\t{{.Ports}}'
NAMES     CONTAINER ID   IMAGE          STATUS          PORTS
api-b     c9a691b04cb6   is803-api:v1   Up 48 seconds   0.0.0.0:8001->8000/tcp, [::]:8001->8000/tcp
api-a     3e4352450100   is803-api:v1   Up 2 minutes    0.0.0.0:8000->8000/tcp, [::]:8000->8000/tcp
```

Comandos de limpieza que **no** se ejecutaron, para conservar las evidencias:

```bash
docker stop api-a api-b
docker rm api-a api-b
docker rmi is803-api:v1
```

[CAPTURA: `docker ps` final mostrando solo los contenedores api-a y api-b]

## 12. Repetición completa de la práctica

Resumen de comandos, en orden, para repetirla a mano:

```bash
# 1. Backend local
php artisan route:list --path=api/health
php artisan serve --host=127.0.0.1 --port=8000
curl -sS -i http://127.0.0.1:8000/api/health
# Detener el servidor local antes de continuar.

# 2. Variables de entorno
cp .env.docker.example .env.docker
php artisan key:generate --env=docker

# 3. Imagen
docker build -t is803-api:v1 .
docker images is803-api:v1
docker run --rm is803-api:v1 ls -la /app
docker run --rm is803-api:v1 sh -c 'find /app -maxdepth 1 -name ".env*" -print'

# 4. Dos contenedores
docker run -d --name api-a -p 8000:8000 --env-file .env.docker is803-api:v1
docker run -d --name api-b -p 8001:8000 --env-file .env.docker is803-api:v1
docker ps --filter name=api-

# 5. Salud antes de detener
curl -sS -i http://localhost:8000/api/health
curl -sS -i http://localhost:8001/api/health

# 6. Logs por stderr
docker logs --tail 50 api-a

# 7. Distinguir instancias y comprobar PID 1
docker port api-a
docker port api-b
docker inspect -f '{{.Name}} | ID={{.Id}} | IP={{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}' api-a api-b
docker exec api-b sh -c 'grep -E "^(Name|Pid|PPid):" /proc/1/status'

# 8. Detener y comprobar
docker stop api-b
curl -sS -i http://localhost:8000/api/health
curl -sS -i http://localhost:8001/api/health

# 9. Reiniciar y comprobar
docker start api-b
curl -sS -i http://localhost:8000/api/health
curl -sS -i http://localhost:8001/api/health

# 10. Estado final
docker ps --filter name=api-
```
