# Evidencias manuales — Práctica 4.3 IS-803

Este archivo reúne los comandos exactos y las salidas observadas durante la práctica. No se generaron capturas de pantalla, PDF ni imágenes. Donde la guía pide una captura se deja una marca `[CAPTURA: ...]`.

Todos los comandos se ejecutan desde la raíz del repositorio.

En bash:

```bash
cd "$(git rev-parse --show-toplevel)"
```

En fish:

```fish
cd (git rev-parse --show-toplevel)
```

Los comandos de Docker, NGINX y `curl` son iguales en ambos shells. Donde la sintaxis cambia se muestra el bloque en bash y su equivalente en fish. Las salidas observadas son las de la ejecución documentada y no cambian entre shells.

## 0. Entorno y cliente

- Cliente principal: equipo anfitrión con `curl`.
- Cliente auxiliar para la prueba del puerto de PostgreSQL: contenedor temporal `curlimages/curl:8.10.1` en la red `edge`.
- Rama: `practica-infra-proxy`.
- Docker: 29.10.1.
- Docker Compose: 5.8.1.
- NGINX del proxy y de archivos: 1.27.5.
- PostgreSQL: 16.16.
- Laravel: 13.31.0.
- PHP del backend: 8.4.28.

```bash
$ docker --version
Docker version 29.10.1, build tag v29.10.1

$ docker compose version --short
5.8.1

$ git branch --show-current
practica-infra-proxy
```

[CAPTURA: terminal con las versiones de Docker, Compose y la rama del repositorio]

## 1. Levantamiento del entorno

El compose valida sin errores. `config --quiet` no imprime nada cuando la configuración es correcta:

```bash
$ docker compose -f infra/docker-compose.yml config --quiet
```

Se construyó el backend y se levantaron los servicios:

```bash
$ docker compose -f infra/docker-compose.yml up -d --build
...
Successfully built f8172331ee60
Successfully tagged is803-api:4.3
...
 Container is803-4-3-postgres-1 Healthy
 Container is803-4-3-backend-1 Started
```

Estado y puertos:

```bash
$ docker compose -f infra/docker-compose.yml ps --format 'table {{.Service}}\t{{.Name}}\t{{.Image}}\t{{.Status}}\t{{.Ports}}'
SERVICE    NAME                   IMAGE                STATUS                   PORTS
archivos   is803-4-3-archivos-1   nginx:1.27-alpine    Up 9 minutes             80/tcp
backend    is803-4-3-backend-1    is803-api:4.3        Up About a minute        8000/tcp
postgres   is803-4-3-postgres-1   postgres:16-alpine   Up 9 minutes (healthy)   5432/tcp
proxy      is803-4-3-proxy-1      nginx:1.27-alpine    Up 4 minutes             80/tcp, 0.0.0.0:18080->8080/tcp, [::]:18080->8080/tcp
```

Nombres, redes e IP reales:

```bash
$ for s in proxy backend postgres archivos; do
    id=$(docker compose -f infra/docker-compose.yml ps -q "$s")
    docker inspect -f '{{.Name}} {{range $k,$v := .NetworkSettings.Networks}}{{$k}}={{$v.IPAddress}} {{end}}' "$id"
  done
/is803-4-3-proxy-1 is803-4-3_edge=172.20.0.2 is803-4-3_interna=172.19.0.5
/is803-4-3-backend-1 is803-4-3_interna=172.19.0.4
/is803-4-3-postgres-1 is803-4-3_interna=172.19.0.3
/is803-4-3-archivos-1 is803-4-3_interna=172.19.0.2
```

Equivalente en fish:

```fish
for s in proxy backend postgres archivos
    set id (docker compose -f infra/docker-compose.yml ps -q $s)
    docker inspect -f '{{.Name}} {{range $k,$v := .NetworkSettings.Networks}}{{$k}}={{$v.IPAddress}} {{end}}' $id
end
```

En fish el bucle termina con `end`, no con `do ... done`, y las variables se asignan con `set id (...)`, no con `id=$(...)`.

[CAPTURA: `docker compose ps` con los cuatro servicios y el mapeo 18080->8080 del proxy]

## 2. Backend desde la red interna, antes del proxy

El backend se levantó sin publicar el puerto 8000. Se comprobó desde el contenedor `archivos`, que comparte la red interna y resuelve el nombre `backend`:

```bash
$ docker compose -f infra/docker-compose.yml exec archivos \
    wget -qO- http://backend:8000/api/health
{"status":"ok"}
```

La conexión a PostgreSQL también se comprobó desde el backend:

```bash
$ docker compose -f infra/docker-compose.yml exec backend php artisan db:show

  PostgreSQL ........................................................... 16.16
  Connection ........................................................... pgsql
  Database ........................................................... laravel
  Host .............................................................. postgres
  Port .................................................................. 5432
  Username ........................................................... laravel
  URL ........................................................................
  Open Connections ......................................................... 6
  Tables ................................................................... 0
```

La salida no incluye la contraseña. `Tables: 0` es esperado: la práctica no ejecutó migraciones ni cargó datos.

[CAPTURA: contenedor `archivos` consultando `http://backend:8000/api/health` y `db:show` desde el backend]

## 3. Configuración y validación de NGINX

Archivo montado: `infra/nginx/proxy.conf`.

```nginx
server {
    listen 8080;
    server_name _;

    location /api/ {
        proxy_pass http://backend:8000;

        proxy_http_version 1.1;
        proxy_set_header Host $host;
        proxy_set_header X-Request-ID $request_id;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;

        proxy_connect_timeout 5s;
        proxy_read_timeout 30s;
    }
}
```

Validación dentro del contenedor:

```bash
$ docker compose -f infra/docker-compose.yml exec proxy nginx -t
nginx: the configuration file /etc/nginx/nginx.conf syntax is ok
nginx: configuration file /etc/nginx/nginx.conf test is successful
```

[CAPTURA: archivo `infra/nginx/proxy.conf` y salida de `nginx -t`]

## 4. Recarga y consulta por el proxy

```bash
$ docker compose -f infra/docker-compose.yml exec proxy nginx -s reload
2026/12/06 15:33:34 [notice] 31#31: signal process started
```

```bash
$ curl -sS -i http://localhost:18080/api/health
HTTP/1.1 200 OK
Server: nginx/1.27.5
Date: Sun, 06 Dec 2026 15:33:34 GMT
Content-Type: application/json
Transfer-Encoding: chunked
Connection: keep-alive
Host: localhost
X-Powered-By: PHP/8.4.28
Cache-Control: no-cache, private
Access-Control-Allow-Origin: *

{"status":"ok"}
```

[CAPTURA: `nginx -s reload` y `curl` al proxy devolviendo 200 con `{\"status\":\"ok\"}`]

## 5. Comprobaciones desde el cliente

### 5.1 Acceso permitido al backend por el proxy

```bash
$ curl -sS -o /dev/null -w 'HTTP %{http_code}\n' http://localhost:18080/api/health
HTTP 200
```

### 5.2 Puerto de PostgreSQL no expuesto

PostgreSQL no tiene ningún puerto publicado en el anfitrión:

```bash
$ id=$(docker compose -f infra/docker-compose.yml ps -q postgres)
$ docker inspect -f '{{json .HostConfig.PortBindings}}' "$id"
{}
```

En fish:

```fish
set id (docker compose -f infra/docker-compose.yml ps -q postgres)
docker inspect -f '{{json .HostConfig.PortBindings}}' $id
```

Tampoco está conectado a la red `edge`, que es la que usa el cliente para llegar al proxy:

```bash
$ id=$(docker compose -f infra/docker-compose.yml ps -q postgres)
$ docker inspect -f '{{range $k,$v := .NetworkSettings.Networks}}{{$k}} {{end}}' "$id"
is803-4-3_interna
```

En fish:

```fish
set id (docker compose -f infra/docker-compose.yml ps -q postgres)
docker inspect -f '{{range $k,$v := .NetworkSettings.Networks}}{{$k}} {{end}}' $id
```

La comprobación se hace desde un contenedor `curlimages/curl` conectado únicamente a la red `edge`, contra el nombre de servicio y el puerto interno de PostgreSQL:

```bash
$ docker run --rm --network is803-4-3_edge \
    curlimages/curl:8.10.1 -v --connect-timeout 3 \
    telnet://postgres:5432
* Could not resolve host: postgres
* shutting down connection #0
curl: (6) Could not resolve host: postgres
```

El nombre `postgres` no resuelve desde `edge` porque el servicio solo está conectado a `interna`. Aunque se use la IP interna, la conexión tampoco llega: las redes de Compose están aisladas y no existe ruta entre `edge` e `interna`.

```bash
$ ip=$(docker inspect -f '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}' \
    "$(docker compose -f infra/docker-compose.yml ps -q postgres)")
$ echo "$ip"
172.19.0.3

$ docker run --rm --network is803-4-3_edge \
    curlimages/curl:8.10.1 -v --connect-timeout 3 \
    telnet://172.19.0.3:5432
*   Trying 172.19.0.3:5432...
* ipv4 connect timeout after 3000ms, move on!
* Failed to connect to 172.19.0.3 port 5432 after 3002 ms: Timeout was reached
* closing connection #0
curl: (28) Failed to connect to 172.19.0.3 port 5432 after 3002 ms: Timeout was reached
```

En fish, la asignación de `ip` y el `echo` quedan así:

```fish
set ip (docker inspect -f '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}' \
    (docker compose -f infra/docker-compose.yml ps -q postgres))
echo $ip
```

Desde la red interna el backend sí conecta con PostgreSQL, lo que confirma que el servicio está sano y que la restricción es de exposición:

```bash
$ docker compose -f infra/docker-compose.yml exec backend \
    php -r '$c=@fsockopen("postgres",5432,$e,$s,3); echo $c?"conecta postgres:5432\n":"falla $e $s\n";'
conecta postgres:5432
```

El mismo cliente auxiliar sí llega al proxy porque `proxy` es el único servicio conectado a `edge`:

```bash
$ docker run --rm --network is803-4-3_edge \
    curlimages/curl:8.10.1 -sS -o /dev/null -w 'HTTP %{http_code}\n' \
    http://proxy:8080/api/health
HTTP 200
```

La restricción viene de dos causas que se suman: PostgreSQL no publica ningún puerto al anfitrión y no está conectado a la red `edge`. Por eso desde fuera de `interna` no hay nombre resoluble ni ruta hasta el contenedor, y el puerto `5432` queda inaccesible desde el cliente.

[CAPTURA: `docker inspect` sin puertos para PostgreSQL, `curl` sin resolución de `postgres` en edge y timeout contra la IP interna]

### 5.3 Backend no accesible directamente desde el anfitrión

```bash
$ curl -v --connect-timeout 3 http://127.0.0.1:8000/api/health
* Uses proxy env variable no_proxy == '127.0.0.1,localhost,::1'
*   Trying 127.0.0.1:8000...
* connect to 127.0.0.1 port 8000 from 127.0.0.1 port 39902 failed: Conexión rehusada
* Failed to connect to 127.0.0.1:8000 after 1 ms: Could not connect to server
* closing connection #0
curl: (7) Failed to connect to 127.0.0.1:8000 after 1 ms: Could not connect to server
```

El código de salida de `curl` fue `7`.

### 5.4 Puertos publicados en `docker compose ps`

```bash
$ docker compose -f infra/docker-compose.yml ps --format 'table {{.Service}}\t{{.Ports}}'
SERVICE    PORTS
archivos   80/tcp
backend    8000/tcp
postgres   5432/tcp
proxy      80/tcp, 0.0.0.0:18080->8080/tcp, [::]:18080->8080/tcp
```

Solo `proxy` tiene un puerto publicado en el anfitrión. Los demás muestran el puerto interno sin dirección del anfitrión. El `80/tcp` que aparece en `proxy` y `archivos` es el puerto interno de la imagen NGINX; no tiene mapeo al anfitrión.

### 5.5 Servidor de archivos dentro de la red interna

El servidor de archivos responde desde el proxy, que comparte la red interna:

```bash
$ docker compose -f infra/docker-compose.yml exec proxy \
    wget -qO- http://archivos/ | head -6
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Servidor de archivos — IS-803</title>
</head>
```

No se publicó ningún puerto de `archivos`; por eso no se consulta desde `localhost`.

[CAPTURA: `docker compose ps` mostrando solo el proxy publicado y el archivo de ejemplo servido por `archivos`]

## 6. Caso de fallo controlado

Se detuvo el backend:

```bash
$ docker compose -f infra/docker-compose.yml stop backend
 Container is803-4-3-backend-1 Stopping
 Container is803-4-3-backend-1 Stopped
```

```bash
$ docker compose -f infra/docker-compose.yml ps backend
NAME      IMAGE     COMMAND   SERVICE   CREATED   STATUS    PORTS
```

Con el backend caído, el proxy no pudo completar `/api/health`:

```bash
$ curl -sS -i --connect-timeout 5 http://localhost:18080/api/health
HTTP/1.1 504 Gateway Time-out
Server: nginx/1.27.5
Date: Sun, 06 Dec 2026 15:35:54 GMT
Content-Type: text/html
Content-Length: 167
Connection: keep-alive

<html>
<head><title>504 Gateway Time-out</title></head>
<body>
<center><h1>504 Gateway Time-out</h1></center>
<hr><center>nginx/1.27.5</center>
</body>
</html>
```

Se levantó de nuevo el backend:

```bash
$ docker compose -f infra/docker-compose.yml start backend
 Container is803-4-3-postgres-1 Waiting
 Container is803-4-3-postgres-1 Healthy
 Container is803-4-3-backend-1 Starting
 Container is803-4-3-backend-1 Started
```

```bash
$ sleep 3
$ curl -sS -i http://localhost:18080/api/health
HTTP/1.1 200 OK
Server: nginx/1.27.5
Date: Sun, 06 Dec 2026 15:36:05 GMT
Content-Type: application/json
Transfer-Encoding: chunked
Connection: keep-alive
Host: localhost
X-Powered-By: PHP/8.4.28
Cache-Control: no-cache, private
Access-Control-Allow-Origin: *

{"status":"ok"}
```

[CAPTURA: backend detenido, 504 de NGINX y 200 después de `docker compose start backend`]

## 7. Estado final

```bash
$ docker compose -f infra/docker-compose.yml ps --format 'table {{.Service}}\t{{.Name}}\t{{.Status}}\t{{.Ports}}'
SERVICE    NAME                   STATUS                   PORTS
archivos   is803-4-3-archivos-1   Up 9 minutes             80/tcp
backend    is803-4-3-backend-1    Up About a minute        8000/tcp
postgres   is803-4-3-postgres-1   Up 9 minutes (healthy)   5432/tcp
proxy      is803-4-3-proxy-1      Up 4 minutes             80/tcp, 0.0.0.0:18080->8080/tcp, [::]:18080->8080/tcp
```

```bash
$ curl -sS -o /dev/null -w 'proxy=%{http_code}\n' http://localhost:18080/api/health
proxy=200
```

No se ejecutaron los comandos de limpieza para conservar las evidencias y dejar el entorno en ejecución. Para limpiarlo manualmente:

```bash
docker compose -f infra/docker-compose.yml down
```

Si se quiere borrar también el volumen de PostgreSQL:

```bash
docker compose -f infra/docker-compose.yml down -v
```

## 8. Repetición completa de las comprobaciones

Este bloque usa solo `docker compose`, `docker`, `curl` y `sleep`, que funcionan igual en bash y en fish. Los bucles y asignaciones con sintaxis distinta ya se mostraron en las secciones anteriores.

```bash
# 1. Estado
docker compose -f infra/docker-compose.yml ps

# 2. Backend desde la red interna
docker compose -f infra/docker-compose.yml exec archivos \
  wget -qO- http://backend:8000/api/health

# 3. PostgreSQL desde el backend
docker compose -f infra/docker-compose.yml exec backend php artisan db:show

# 4. NGINX
docker compose -f infra/docker-compose.yml exec proxy nginx -t
docker compose -f infra/docker-compose.yml exec proxy nginx -s reload

# 5. Acceso por el proxy
curl -i http://localhost:18080/api/health

# 6. Backend no publicado
curl -i --connect-timeout 3 http://127.0.0.1:8000/api/health

# 7. PostgreSQL no publicado ni conectado a edge
docker run --rm --network is803-4-3_edge \
  curlimages/curl:8.10.1 -v --connect-timeout 3 \
  telnet://postgres:5432

# 8. Puertos publicados
docker compose -f infra/docker-compose.yml ps

# 9. Fallo controlado
docker compose -f infra/docker-compose.yml stop backend
curl -i http://localhost:18080/api/health
docker compose -f infra/docker-compose.yml start backend
sleep 3
curl -i http://localhost:18080/api/health
```
