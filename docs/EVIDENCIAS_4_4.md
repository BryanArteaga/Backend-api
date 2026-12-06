# Evidencias manuales — Práctica 4.4 IS-803

Este archivo reúne los comandos exactos y las salidas observadas durante la práctica 4.4. No se generaron capturas de pantalla, PDF ni imágenes. Donde la guía pide una captura se deja una marca `[CAPTURA: ...]`.

Todos los comandos se ejecutan desde la raíz del repositorio:

```bash
cd "$(git rev-parse --show-toplevel)"
```

La documentación principal está en [`docs/PRACTICA_4_4.md`](PRACTICA_4_4.md) y el informe breve en [`docs/INFORME_4_4.md`](INFORME_4_4.md).

## 0. Entorno

- Rama: `practica-4-4`.
- Base: `daa5bbc` (`practica-infra-proxy`).
- Docker: 29.10.1.
- Docker Compose: 5.8.1.
- NGINX del proxy: 1.27.5.
- PHP del anfitrión: 8.5.13.
- PHP de las instancias: 8.4.28.
- Laravel: 13.31.0.
- PostgreSQL reutilizado de 4.3: 16.16.

```bash
$ docker --version
Docker version 29.10.1, build tag v29.10.1

$ docker compose version --short
5.8.1

$ php -v | head -1
PHP 8.5.13 (cli) (built: Nov 19 2026 23:28:16) (NTS)

$ docker compose -f infra/docker-compose.4.4.yml exec -T api-1 php -v | head -1
PHP 8.4.28 (cli) (built: Nov 24 2026 04:23:07) (NTS)

$ docker compose -f infra/docker-compose.4.4.yml exec -T api-1 php artisan --version
Laravel Framework 13.31.0

$ docker compose -f infra/docker-compose.4.4.yml exec -T proxy nginx -v
nginx version: nginx/1.27.5

$ docker compose -f infra/docker-compose.yml exec -T postgres postgres --version
postgres (PostgreSQL) 16.16

$ git log -1 --oneline
daa5bbc Corrige prueba de PostgreSQL en edge y explica el 504 frente al 502

$ git branch --show-current
practica-4-4
```

[CAPTURA: terminal con las versiones de Docker, Compose, PHP, NGINX, PostgreSQL y la rama]

## 1. Validación del compose y levantamiento

```bash
$ docker compose -f infra/docker-compose.4.4.yml --env-file infra/.env config --quiet
```

El comando no imprime nada cuando la configuración es válida. No se muestra la salida completa de `config` porque contiene los valores reales de `APP_KEY` y `POSTGRES_PASSWORD`.

El PostgreSQL de 4.3 ya estaba levantado. Se detuvieron el proxy, el backend y el servidor de archivos de 4.3 para liberar el `18080`, sin detener la base:

```bash
$ docker compose -f infra/docker-compose.yml stop proxy backend archivos
$ docker compose -f infra/docker-compose.yml up -d postgres
$ docker compose -f infra/docker-compose.yml ps postgres --format 'table {{.Service}}\t{{.Status}}'
SERVICE    STATUS
postgres   Up 6 seconds (healthy)
```

Construcción y arranque de 4.4:

```bash
$ docker compose -f infra/docker-compose.4.4.yml --env-file infra/.env up -d --build
...
 Image is803-api:4.4 Built
 Network is803-4-4_edge Creating
 Network is803-4-4_edge Created
 Container is803-4-4-api-1-1 Creating
 Container is803-4-4-api-2-1 Creating
 Container is803-4-4-api-1-1 Created
 Container is803-4-4-api-2-1 Created
 Container is803-4-4-proxy-1 Creating
 Container is803-4-4-proxy-1 Created
 Container is803-4-4-api-1-1 Starting
 Container is803-4-4-api-2-1 Starting
 Container is803-4-4-api-1-1 Started
 Container is803-4-4-api-2-1 Started
 Container is803-4-4-api-1-1 Waiting
 Container is803-4-4-api-2-1 Waiting
 Container is803-4-4-api-1-1 Healthy
 Container is803-4-4-api-2-1 Healthy
```

Estado y puertos:

```bash
$ docker compose -f infra/docker-compose.4.4.yml ps --format 'table {{.Service}}\t{{.Name}}\t{{.Status}}\t{{.Ports}}'
SERVICE   NAME                STATUS                        PORTS
api-1     is803-4-4-api-1-1   Up About a minute (healthy)   0.0.0.0:8001->8000/tcp, [::]:8001->8000/tcp
api-2     is803-4-4-api-2-1   Up About a minute (healthy)   0.0.0.0:8002->8000/tcp, [::]:8002->8000/tcp
proxy     is803-4-4-proxy-1   Up 14 minutes                 80/tcp, 0.0.0.0:18080->8080/tcp, [::]:18080->8080/tcp

$ docker compose -f infra/docker-compose.yml ps postgres --format 'table {{.Service}}\t{{.Name}}\t{{.Status}}'
SERVICE    NAME                   STATUS
postgres   is803-4-3-postgres-1   Up About a minute (healthy)
```

Redes observadas:

```bash
$ for s in api-1 api-2 proxy; do
    id=$(docker compose -f infra/docker-compose.4.4.yml ps -q "$s")
    docker inspect -f '{{.Name}} | {{range $k,$v := .NetworkSettings.Networks}}{{$k}}={{$v.IPAddress}} {{end}}' "$id"
  done
/is803-4-4-api-1-1 | is803-4-3_interna=172.19.0.2 is803-4-4_edge=172.21.0.2
/is803-4-4-api-2-1 | is803-4-3_interna=172.19.0.4 is803-4-4_edge=172.21.0.3
/is803-4-4-proxy-1 | is803-4-4_edge=172.21.0.4

$ id=$(docker compose -f infra/docker-compose.yml ps -q postgres)
$ docker inspect -f '{{.Name}} | {{range $k,$v := .NetworkSettings.Networks}}{{$k}}={{$v.IPAddress}} {{end}}' "$id"
/is803-4-3-postgres-1 | is803-4-3_interna=172.19.0.3
```

La red `is803-4-3_interna` es externa y tiene `internal: true`. Las instancias se conectan también a `is803-4-4_edge` para que Docker publique sus puertos. El proxy solo está en `edge`.

[CAPTURA: `docker compose ps` con los puertos 8001, 8002 y 18080, y `docker inspect` con las redes]

## 2. Validación de NGINX

```bash
$ docker compose -f infra/docker-compose.4.4.yml exec -T proxy nginx -t
nginx: the configuration file /etc/nginx/nginx.conf syntax is ok
nginx: configuration file /etc/nginx/nginx.conf test is successful

$ docker compose -f infra/docker-compose.4.4.yml exec -T proxy nginx -s reload
2026/12/06 16:22:38 [notice] 113#113: signal process started
```

## 3. Compatibilidad de `/api/health` y suite existente

Se ejecutó la imagen sin `INSTANCE_ID` en un contenedor temporal, publicado en `8003`:

```bash
$ docker run --rm -d --name is803-base-check -p 8003:8000 \
    --env-file infra/.env -e APP_ENV=production -e APP_DEBUG=false \
    -e LOG_CHANNEL=stderr is803-api:4.4
$ curl -sS -i http://127.0.0.1:8003/api/health
HTTP/1.1 200 OK
Host: 127.0.0.1:8003
Connection: close
X-Powered-By: PHP/8.4.28
Cache-Control: no-cache, private
Date: Sun, 06 Dec 2026 16:21:35 GMT
Content-Type: application/json
X-Correlation-ID: 388ff64c-bbab-4d42-88c0-3591714c8132
Access-Control-Allow-Origin: *

{"status":"ok"}
```

El cuerpo es exactamente `{"status":"ok"}`. El contenedor temporal se detuvo y se eliminó después.

Suite existente en el anfitrión:

```bash
$ php artisan test --no-ansi
{"tool":"phpunit","result":"passed","tests":2,"passed":2,"assertions":2,"duration_ms":100}
```

No se agregaron pruebas ni archivos de prueba.

## 4. Parte 1: PostgreSQL arriba, detenido y restaurado

### 4.1 Comandos

```bash
# HEALTH con PostgreSQL arriba
for id in f3-h-up-1 f3-h-up-2 f3-h-up-3; do
  curl -sS -o /tmp/opencode/body -D /tmp/opencode/hdr \
    -w 'code=%{http_code} time=%{time_total} ' \
    -H "X-Correlation-ID: $id" http://localhost:18080/api/health
  echo "body=$(cat /tmp/opencode/body)"
done

# READY con PostgreSQL arriba
for id in f3-r-up-1 f3-r-up-2 f3-r-up-3; do
  curl -sS -o /tmp/opencode/body -D /tmp/opencode/hdr \
    -w 'code=%{http_code} time=%{time_total} ' \
    -H "X-Correlation-ID: $id" http://localhost:18080/api/ready
  echo "body=$(cat /tmp/opencode/body)"
done

# Detener PostgreSQL
docker compose -f infra/docker-compose.yml stop postgres

# HEALTH y READY con PostgreSQL detenido
for id in f3-h-down-1 f3-h-down-2 f3-h-down-3; do
  curl -sS -o /tmp/opencode/body \
    -w 'code=%{http_code} time=%{time_total} ' \
    -H "X-Correlation-ID: $id" http://localhost:18080/api/health
  echo "body=$(cat /tmp/opencode/body)"
done

for id in f3-r-down-1 f3-r-down-2 f3-r-down-3; do
  curl -sS -o /tmp/opencode/body \
    -w 'code=%{http_code} time=%{time_total} ' \
    -H "X-Correlation-ID: $id" http://localhost:18080/api/ready
  echo "body=$(cat /tmp/opencode/body)"
done

# Restaurar PostgreSQL
docker compose -f infra/docker-compose.yml start postgres
sleep 6

# HEALTH y READY tras restaurar
for id in f3-h-post-1 f3-h-post-2 f3-h-post-3; do
  curl -sS -o /tmp/opencode/body \
    -w 'code=%{http_code} time=%{time_total} ' \
    -H "X-Correlation-ID: $id" http://localhost:18080/api/health
  echo "body=$(cat /tmp/opencode/body)"
done

for id in f3-r-post-1 f3-r-post-2 f3-r-post-3; do
  curl -sS -o /tmp/opencode/body \
    -w 'code=%{http_code} time=%{time_total} ' \
    -H "X-Correlation-ID: $id" http://localhost:18080/api/ready
  echo "body=$(cat /tmp/opencode/body)"
done
```

### 4.2 Salida observada

```text
### 1. HEALTH con PostgreSQL arriba
ID=f3-h-up-1 code=200 time=0.011352 body={"status":"ok","instance_id":"api-1"}
ID=f3-h-up-2 code=200 time=0.006216 body={"status":"ok","instance_id":"api-1"}
ID=f3-h-up-3 code=200 time=0.008854 body={"status":"ok","instance_id":"api-2"}
### 2. READY con PostgreSQL arriba
ID=f3-r-up-1 code=200 time=0.026857 body={"ready":true} header=f3-r-up-1
ID=f3-r-up-2 code=200 time=0.026868 body={"ready":true} header=f3-r-up-2
ID=f3-r-up-3 code=200 time=0.015387 body={"ready":true} header=f3-r-up-3
### 3. stop postgres
 Container is803-4-3-postgres-1 Stopping
 Container is803-4-3-postgres-1 Stopped
### 4. HEALTH con PostgreSQL detenido
ID=f3-h-down-1 code=200 time=0.008275 body={"status":"ok","instance_id":"api-1"}
ID=f3-h-down-2 code=200 time=0.006941 body={"status":"ok","instance_id":"api-2"}
ID=f3-h-down-3 code=200 time=0.006621 body={"status":"ok","instance_id":"api-1"}
### 5. READY con PostgreSQL detenido
ID=f3-r-down-1 code=503 time=0.276035 body={"ready":false} header=f3-r-down-1
ID=f3-r-down-2 code=503 time=0.107285 body={"ready":false} header=f3-r-down-2
ID=f3-r-down-3 code=503 time=0.108585 body={"ready":false} header=f3-r-down-3
### 6. start postgres y espera
 Container is803-4-3-postgres-1 Starting
 Container is803-4-3-postgres-1 Started
SERVICE    STATUS
postgres   Up 6 seconds (healthy)
### 7. HEALTH tras restaurar
ID=f3-h-post-1 code=200 time=0.007135 body={"status":"ok","instance_id":"api-1"}
ID=f3-h-post-2 code=200 time=0.007108 body={"status":"ok","instance_id":"api-2"}
ID=f3-h-post-3 code=200 time=0.006081 body={"status":"ok","instance_id":"api-1"}
### 8. READY tras restaurar
ID=f3-r-post-1 code=200 time=0.017092 body={"ready":true}
ID=f3-r-post-2 code=200 time=0.016153 body={"ready":true}
ID=f3-r-post-3 code=200 time=0.015673 body={"ready":true}
```

[CAPTURA: terminal con los 18 resultados y el cambio 200 → 503 → 200 de `/api/ready`]

### 4.3 Logs correlacionados

```bash
$ docker compose -f infra/docker-compose.4.4.yml logs --no-log-prefix api-1 api-2 \
    2>&1 | grep -E '"correlation_id":"f3-(h|r)-' | sort
```

```text
production.INFO: probe {"correlation_id":"f3-h-up-1","timestamp":"2026-12-06T16:19:39+00:00","route":"/api/health","result":"ok","http_status":200,"instance_id":"api-1"}
production.INFO: probe {"correlation_id":"f3-h-up-2","timestamp":"2026-12-06T16:19:39+00:00","route":"/api/health","result":"ok","http_status":200,"instance_id":"api-1"}
production.INFO: probe {"correlation_id":"f3-h-up-3","timestamp":"2026-12-06T16:19:39+00:00","route":"/api/health","result":"ok","http_status":200,"instance_id":"api-2"}
production.INFO: probe {"correlation_id":"f3-r-up-1","timestamp":"2026-12-06T16:19:39+00:00","route":"/api/ready","result":"ready","http_status":200,"instance_id":"api-2"}
production.INFO: probe {"correlation_id":"f3-r-up-2","timestamp":"2026-12-06T16:19:39+00:00","route":"/api/ready","result":"ready","http_status":200,"instance_id":"api-1"}
production.INFO: probe {"correlation_id":"f3-r-up-3","timestamp":"2026-12-06T16:19:39+00:00","route":"/api/ready","result":"ready","http_status":200,"instance_id":"api-2"}
production.INFO: probe {"correlation_id":"f3-h-down-1","timestamp":"2026-12-06T16:19:39+00:00","route":"/api/health","result":"ok","http_status":200,"instance_id":"api-1"}
production.INFO: probe {"correlation_id":"f3-h-down-2","timestamp":"2026-12-06T16:19:39+00:00","route":"/api/health","result":"ok","http_status":200,"instance_id":"api-2"}
production.INFO: probe {"correlation_id":"f3-h-down-3","timestamp":"2026-12-06T16:19:39+00:00","route":"/api/health","result":"ok","http_status":200,"instance_id":"api-1"}
production.ERROR: probe {"correlation_id":"f3-r-down-1","timestamp":"2026-12-06T16:19:39+00:00","route":"/api/ready","result":"not_ready","http_status":503,"instance_id":"api-2","exception_class":"Illuminate\\Database\\QueryException"}
production.ERROR: probe {"correlation_id":"f3-r-down-2","timestamp":"2026-12-06T16:19:39+00:00","route":"/api/ready","result":"not_ready","http_status":503,"instance_id":"api-1","exception_class":"Illuminate\\Database\\QueryException"}
production.ERROR: probe {"correlation_id":"f3-r-down-3","timestamp":"2026-12-06T16:19:39+00:00","route":"/api/ready","result":"not_ready","http_status":503,"instance_id":"api-2","exception_class":"Illuminate\\Database\\QueryException"}
production.INFO: probe {"correlation_id":"f3-h-post-1","timestamp":"2026-12-06T16:19:46+00:00","route":"/api/health","result":"ok","http_status":200,"instance_id":"api-1"}
production.INFO: probe {"correlation_id":"f3-h-post-2","timestamp":"2026-12-06T16:19:46+00:00","route":"/api/health","result":"ok","http_status":200,"instance_id":"api-2"}
production.INFO: probe {"correlation_id":"f3-h-post-3","timestamp":"2026-12-06T16:19:46+00:00","route":"/api/health","result":"ok","http_status":200,"instance_id":"api-1"}
production.INFO: probe {"correlation_id":"f3-r-post-1","timestamp":"2026-12-06T16:19:46+00:00","route":"/api/ready","result":"ready","http_status":200,"instance_id":"api-2"}
production.INFO: probe {"correlation_id":"f3-r-post-2","timestamp":"2026-12-06T16:19:46+00:00","route":"/api/ready","result":"ready","http_status":200,"instance_id":"api-1"}
production.INFO: probe {"correlation_id":"f3-r-post-3","timestamp":"2026-12-06T16:19:46+00:00","route":"/api/ready","result":"ready","http_status":200,"instance_id":"api-2"}
```

Los cuerpos de error no incluyen el mensaje de la excepción ni datos de conexión. El registro solo guarda `exception_class`.

[CAPTURA: log de `api-1` y `api-2` con los IDs `f3-r-down-*` y `exception_class`]

## 5. Parte 2: balanceo y failover

### 5.1 Diez solicitudes balanceadas

```bash
$ for i in $(seq 1 10); do
    curl -sS -w 'code=%{http_code} time=%{time_total}\n' \
      -H "X-Correlation-ID: f4-lb-$i" http://localhost:18080/api/health
  done
```

```text
ID=f4-lb-1 {"status":"ok","instance_id":"api-1"}code=200 time=0.007478
ID=f4-lb-2 {"status":"ok","instance_id":"api-1"}code=200 time=0.006257
ID=f4-lb-3 {"status":"ok","instance_id":"api-1"}code=200 time=0.005514
ID=f4-lb-4 {"status":"ok","instance_id":"api-2"}code=200 time=0.192221
ID=f4-lb-5 {"status":"ok","instance_id":"api-1"}code=200 time=0.011440
ID=f4-lb-6 {"status":"ok","instance_id":"api-2"}code=200 time=0.006107
ID=f4-lb-7 {"status":"ok","instance_id":"api-1"}code=200 time=0.006425
ID=f4-lb-8 {"status":"ok","instance_id":"api-2"}code=200 time=0.007048
ID=f4-lb-9 {"status":"ok","instance_id":"api-1"}code=200 time=0.005975
ID=f4-lb-10 {"status":"ok","instance_id":"api-2"}code=200 time=0.005973
```

Reparto: seis a `api-1` y cuatro a `api-2`. La secuencia no es una alternancia estricta. La explicación está en la sección 5.4 de la documentación principal.

[CAPTURA: diez respuestas con `instance_id` alternando entre api-1 y api-2]

### 5.2 Cabecera de correlación reenviada

```bash
$ curl -sS -i -H 'X-Correlation-ID: f4-header-1' http://localhost:18080/api/health
HTTP/1.1 200 OK
Server: nginx/1.27.5
Date: Sun, 06 Dec 2026 16:22:48 GMT
Content-Type: application/json
Transfer-Encoding: chunked
Connection: keep-alive
Host: localhost
X-Powered-By: PHP/8.4.28
Cache-Control: no-cache, private
X-Correlation-ID: f4-header-1
Access-Control-Allow-Origin: *

{"status":"ok","instance_id":"api-1"}
```

### 5.3 ID generado cuando el cliente no envía cabecera

```bash
$ curl -sS -D /tmp/opencode/hdr-gen -o /tmp/opencode/body-gen \
    http://localhost:18080/api/health
$ awk -F': ' 'tolower($1)=="x-correlation-id"{print $2}' /tmp/opencode/hdr-gen
f72c75f4-e696-471f-9710-a129d064e9d1

$ cat /tmp/opencode/body-gen
{"status":"ok","instance_id":"api-2"}
```

El mismo ID aparece en el log del proxy y en el de la instancia:

```text
... "GET /api/health HTTP/1.1" 200 48 ... correlation_id=f72c75f4-e696-471f-9710-a129d064e9d1 upstream=172.17.0.1:8002
production.INFO: probe {"correlation_id":"f72c75f4-e696-471f-9710-a129d064e9d1","timestamp":"2026-12-06T16:22:48+00:00","route":"/api/health","result":"ok","http_status":200,"instance_id":"api-2"}
```

### 5.4 Detener `api-1`

```bash
$ docker compose -f infra/docker-compose.4.4.yml stop api-1
 Container is803-4-4-api-1-1 Stopping
 Container is803-4-4-api-1-1 Stopped

$ for i in $(seq 1 5); do
    curl -sS -w 'code=%{http_code} time=%{time_total}\n' \
      -H "X-Correlation-ID: f4-fail-$i" http://localhost:18080/api/health
  done
ID=f4-fail-1 {"status":"ok","instance_id":"api-2"}code=200 time=0.007188
ID=f4-fail-2 {"status":"ok","instance_id":"api-2"}code=200 time=0.006604
ID=f4-fail-3 {"status":"ok","instance_id":"api-2"}code=200 time=0.006066
ID=f4-fail-4 {"status":"ok","instance_id":"api-2"}code=200 time=0.005842
ID=f4-fail-5 {"status":"ok","instance_id":"api-2"}code=200 time=0.006007
```

El log de NGINX muestra el reintento de la primera solicitud:

```text
... "GET /api/health HTTP/1.1" 200 48 ... correlation_id=f4-fail-1 upstream=172.17.0.1:8001, 172.17.0.1:8002
... "GET /api/health HTTP/1.1" 200 48 ... correlation_id=f4-fail-2 upstream=172.17.0.1:8002
... "GET /api/health HTTP/1.1" 200 48 ... correlation_id=f4-fail-3 upstream=172.17.0.1:8002
... "GET /api/health HTTP/1.1" 200 48 ... correlation_id=f4-fail-4 upstream=172.17.0.1:8002
... "GET /api/health HTTP/1.1" 200 48 ... correlation_id=f4-fail-5 upstream=172.17.0.1:8002
```

Errores internos de NGINX:

```text
2026/12/06 16:22:58 [error] 119#119: *354 connect() failed (111: Connection refused) while connecting to upstream, client: 172.21.0.1, server: _, request: "GET /api/health HTTP/1.1", upstream: "http://172.17.0.1:8001/api/health", host: "localhost:18080"
2026/12/06 16:22:58 [warn] 119#119: *354 upstream server temporarily disabled while connecting to upstream, client: 172.21.0.1, server: _, request: "GET /api/health HTTP/1.1", upstream: "http://172.17.0.1:8001/api/health", host: "localhost:18080"
```

[CAPTURA: log de NGINX con `Connection refused` y `temporarily disabled`, y respuesta 200 de `api-2`]

### 5.5 Restaurar `api-1`

```bash
$ docker compose -f infra/docker-compose.4.4.yml start api-1
 Container is803-4-4-api-1-1 Starting
 Container is803-4-4-api-1-1 Started
$ sleep 10
$ docker compose -f infra/docker-compose.4.4.yml ps --format 'table {{.Service}}\t{{.Status}}'
SERVICE   STATUS
api-1     Up 10 seconds (healthy)
api-2     Up 2 minutes (healthy)
proxy     Up 16 minutes

$ for i in $(seq 1 10); do
    curl -sS -w 'code=%{http_code} time=%{time_total}\n' \
      -H "X-Correlation-ID: f4-recover-$i" http://localhost:18080/api/health
  done
ID=f4-recover-1 {"status":"ok","instance_id":"api-2"}code=200 time=0.008418
ID=f4-recover-2 {"status":"ok","instance_id":"api-2"}code=200 time=0.006150
ID=f4-recover-3 {"status":"ok","instance_id":"api-2"}code=200 time=0.005775
ID=f4-recover-4 {"status":"ok","instance_id":"api-1"}code=200 time=0.174598
ID=f4-recover-5 {"status":"ok","instance_id":"api-2"}code=200 time=0.010944
ID=f4-recover-6 {"status":"ok","instance_id":"api-1"}code=200 time=0.006944
ID=f4-recover-7 {"status":"ok","instance_id":"api-2"}code=200 time=0.009617
ID=f4-recover-8 {"status":"ok","instance_id":"api-1"}code=200 time=0.005508
ID=f4-recover-9 {"status":"ok","instance_id":"api-2"}code=200 time=0.005757
ID=f4-recover-10 {"status":"ok","instance_id":"api-1"}code=200 time=0.007645
```

La primera respuesta de `api-1` después de restaurarla tardó `0.174598 s`. El reparto volvió a incluirla.

[CAPTURA: recuperación con respuestas de api-1 y api-2 después del fail_timeout]

### 5.6 Ambas instancias detenidas

```bash
$ docker compose -f infra/docker-compose.4.4.yml stop api-1 api-2
 Container is803-4-4-api-2-1 Stopping
 Container is803-4-4-api-1-1 Stopping
 Container is803-4-4-api-2-1 Stopped
 Container is803-4-4-api-1-1 Stopped

$ curl -sS -o /tmp/opencode/body502 -w 'code=%{http_code} time=%{time_total}\n' \
    -H 'X-Correlation-ID: f4-502' http://localhost:18080/api/health
code=502 time=0.000744

$ head -1 /tmp/opencode/body502
<html>
```

El log del proxy conserva el ID y muestra los dos upstreams intentados:

```text
... "GET /api/health HTTP/1.1" 502 157 ... correlation_id=f4-502 upstream=172.17.0.1:8002, 172.17.0.1:8001
```

Errores internos:

```text
2026/12/06 16:23:19 [error] 122#122: *385 connect() failed (111: Connection refused) while connecting to upstream, client: 172.21.0.1, server: _, request: "GET /api/health HTTP/1.1", upstream: "http://172.17.0.1:8002/api/health", host: "localhost:18080"
2026/12/06 16:23:19 [warn] 122#122: *385 upstream server temporarily disabled while connecting to upstream, client: 172.21.0.1, server: _, request: "GET /api/health HTTP/1.1", upstream: "http://172.17.0.1:8002/api/health", host: "localhost:18080"
2026/12/06 16:23:19 [error] 122#122: *385 connect() failed (111: Connection refused) while connecting to upstream, client: 172.21.0.1, server: _, request: "GET /api/health HTTP/1.1", upstream: "http://172.17.0.1:8001/api/health", host: "localhost:18080"
2026/12/06 16:23:19 [warn] 122#122: *385 upstream server temporarily disabled while connecting to upstream, client: 172.21.0.1, server: _, request: "GET /api/health HTTP/1.1", upstream: "http://172.17.0.1:8001/api/health", host: "localhost:18080"
```

Restauración:

```bash
$ docker compose -f infra/docker-compose.4.4.yml start api-1 api-2
$ sleep 10
$ docker compose -f infra/docker-compose.4.4.yml ps --format 'table {{.Service}}\t{{.Status}}'
SERVICE   STATUS
api-1     Up 10 seconds (healthy)
api-2     Up 10 seconds (healthy)
proxy     Up 16 minutes

$ curl -sS -w 'code=%{http_code} time=%{time_total}\n' \
    -H 'X-Correlation-ID: f4-final' http://localhost:18080/api/health
{"status":"ok","instance_id":"api-1"}code=200 time=0.180833
```

[CAPTURA: `502 Bad Gateway` con las dos instancias detenidas y recuperación con `200` al restaurarlas]

### 5.7 Log de acceso con ID de correlación y upstream

```bash
$ docker compose -f infra/docker-compose.4.4.yml logs --no-log-prefix proxy \
    2>&1 | grep 'f4-' | tail -30
```

```text
172.21.0.1 - - [06/Dec/2026:16:22:48 +0000] "GET /api/health HTTP/1.1" 200 48 "-" "curl/8.23.0" correlation_id=f4-lb-1 upstream=172.17.0.1:8001
172.21.0.1 - - [06/Dec/2026:16:22:48 +0000] "GET /api/health HTTP/1.1" 200 48 "-" "curl/8.23.0" correlation_id=f4-lb-2 upstream=172.17.0.1:8001
172.21.0.1 - - [06/Dec/2026:16:22:48 +0000] "GET /api/health HTTP/1.1" 200 48 "-" "curl/8.23.0" correlation_id=f4-lb-3 upstream=172.17.0.1:8001
172.21.0.1 - - [06/Dec/2026:16:22:48 +0000] "GET /api/health HTTP/1.1" 200 48 "-" "curl/8.23.0" correlation_id=f4-lb-4 upstream=172.17.0.1:8002
172.21.0.1 - - [06/Dec/2026:16:22:48 +0000] "GET /api/health HTTP/1.1" 200 48 "-" "curl/8.23.0" correlation_id=f4-lb-5 upstream=172.17.0.1:8001
172.21.0.1 - - [06/Dec/2026:16:22:48 +0000] "GET /api/health HTTP/1.1" 200 48 "-" "curl/8.23.0" correlation_id=f4-lb-6 upstream=172.17.0.1:8002
172.21.0.1 - - [06/Dec/2026:16:22:48 +0000] "GET /api/health HTTP/1.1" 200 48 "-" "curl/8.23.0" correlation_id=f4-lb-7 upstream=172.17.0.1:8001
172.21.0.1 - - [06/Dec/2026:16:22:48 +0000] "GET /api/health HTTP/1.1" 200 48 "-" "curl/8.23.0" correlation_id=f4-lb-8 upstream=172.17.0.1:8002
172.21.0.1 - - [06/Dec/2026:16:22:48 +0000] "GET /api/health HTTP/1.1" 200 48 "-" "curl/8.23.0" correlation_id=f4-lb-9 upstream=172.17.0.1:8001
172.21.0.1 - - [06/Dec/2026:16:22:48 +0000] "GET /api/health HTTP/1.1" 200 48 "-" "curl/8.23.0" correlation_id=f4-lb-10 upstream=172.17.0.1:8002
172.21.0.1 - - [06/Dec/2026:16:22:48 +0000] "GET /api/health HTTP/1.1" 200 48 "-" "curl/8.23.0" correlation_id=f4-header-1 upstream=172.17.0.1:8001
172.21.0.1 - - [06/Dec/2026:16:22:48 +0000] "GET /api/health HTTP/1.1" 200 48 "-" "curl/8.23.0" correlation_id=f72c75f4-e696-471f-9710-a129d064e9d1 upstream=172.17.0.1:8002
172.21.0.1 - - [06/Dec/2026:16:22:58 +0000] "GET /api/health HTTP/1.1" 200 48 "-" "curl/8.23.0" correlation_id=f4-fail-1 upstream=172.17.0.1:8001, 172.17.0.1:8002
172.21.0.1 - - [06/Dec/2026:16:22:58 +0000] "GET /api/health HTTP/1.1" 200 48 "-" "curl/8.23.0" correlation_id=f4-fail-2 upstream=172.17.0.1:8002
172.21.0.1 - - [06/Dec/2026:16:22:58 +0000] "GET /api/health HTTP/1.1" 200 48 "-" "curl/8.23.0" correlation_id=f4-fail-3 upstream=172.17.0.1:8002
172.21.0.1 - - [06/Dec/2026:16:22:58 +0000] "GET /api/health HTTP/1.1" 200 48 "-" "curl/8.23.0" correlation_id=f4-fail-4 upstream=172.17.0.1:8002
172.21.0.1 - - [06/Dec/2026:16:22:58 +0000] "GET /api/health HTTP/1.1" 200 48 "-" "curl/8.23.0" correlation_id=f4-fail-5 upstream=172.17.0.1:8002
172.21.0.1 - - [06/Dec/2026:16:23:09 +0000] "GET /api/health HTTP/1.1" 200 48 "-" "curl/8.23.0" correlation_id=f4-recover-1 upstream=172.17.0.1:8002
172.21.0.1 - - [06/Dec/2026:16:23:09 +0000] "GET /api/health HTTP/1.1" 200 48 "-" "curl/8.23.0" correlation_id=f4-recover-2 upstream=172.17.0.1:8002
172.21.0.1 - - [06/Dec/2026:16:23:09 +0000] "GET /api/health HTTP/1.1" 200 48 "-" "curl/8.23.0" correlation_id=f4-recover-3 upstream=172.17.0.1:8002
172.21.0.1 - - [06/Dec/2026:16:23:09 +0000] "GET /api/health HTTP/1.1" 200 48 "-" "curl/8.23.0" correlation_id=f4-recover-4 upstream=172.17.0.1:8001
172.21.0.1 - - [06/Dec/2026:16:23:09 +0000] "GET /api/health HTTP/1.1" 200 48 "-" "curl/8.23.0" correlation_id=f4-recover-5 upstream=172.17.0.1:8002
172.21.0.1 - - [06/Dec/2026:16:23:09 +0000] "GET /api/health HTTP/1.1" 200 48 "-" "curl/8.23.0" correlation_id=f4-recover-6 upstream=172.17.0.1:8001
172.21.0.1 - - [06/Dec/2026:16:23:09 +0000] "GET /api/health HTTP/1.1" 200 48 "-" "curl/8.23.0" correlation_id=f4-recover-7 upstream=172.17.0.1:8002
172.21.0.1 - - [06/Dec/2026:16:23:09 +0000] "GET /api/health HTTP/1.1" 200 48 "-" "curl/8.23.0" correlation_id=f4-recover-8 upstream=172.17.0.1:8001
172.21.0.1 - - [06/Dec/2026:16:23:09 +0000] "GET /api/health HTTP/1.1" 200 48 "-" "curl/8.23.0" correlation_id=f4-recover-9 upstream=172.17.0.1:8002
172.21.0.1 - - [06/Dec/2026:16:23:09 +0000] "GET /api/health HTTP/1.1" 200 48 "-" "curl/8.23.0" correlation_id=f4-recover-10 upstream=172.17.0.1:8001
172.21.0.1 - - [06/Dec/2026:16:23:19 +0000] "GET /api/health HTTP/1.1" 502 157 "-" "curl/8.23.0" correlation_id=f4-502 upstream=172.17.0.1:8002, 172.17.0.1:8001
172.21.0.1 - - [06/Dec/2026:16:23:30 +0000] "GET /api/health HTTP/1.1" 200 48 "-" "curl/8.23.0" correlation_id=f4-final upstream=172.17.0.1:8001
```

[CAPTURA: log del proxy con `correlation_id`, `upstream` y el `502` correlacionado]

## 6. Estado final

```bash
$ docker compose -f infra/docker-compose.4.4.yml ps --format 'table {{.Service}}\t{{.Name}}\t{{.Status}}\t{{.Ports}}'
SERVICE   NAME                STATUS                        PORTS
api-1     is803-4-4-api-1-1   Up About a minute (healthy)   0.0.0.0:8001->8000/tcp, [::]:8001->8000/tcp
api-2     is803-4-4-api-2-1   Up About a minute (healthy)   0.0.0.0:8002->8000/tcp, [::]:8002->8000/tcp
proxy     is803-4-4-proxy-1   Up 14 minutes                 80/tcp, 0.0.0.0:18080->8080/tcp, [::]:18080->8080/tcp

$ docker compose -f infra/docker-compose.yml ps postgres --format 'table {{.Service}}\t{{.Name}}\t{{.Status}}'
SERVICE    NAME                   STATUS
postgres   is803-4-3-postgres-1   Up About a minute (healthy)
```

Validación final:

```bash
$ docker compose -f infra/docker-compose.4.4.yml exec -T proxy nginx -t
nginx: the configuration file /etc/nginx/nginx.conf syntax is ok
nginx: configuration file /etc/nginx/nginx.conf test is successful

$ docker compose -f infra/docker-compose.4.4.yml --env-file infra/.env config --quiet
$ echo $?
0
```

## 7. Secretos y limpieza

- `infra/.env` está en `.gitignore` y no se versiona.
- La documentación usa `<APP_KEY>`, `<POSTGRES_PASSWORD>` y variables de compose, no valores reales.
- La validación del compose se hizo con `--quiet`; la salida completa de `config` no se incluye porque contiene secretos
- No se agregaron capturas, PDF, Word ni imágenes.
- No se agregaron pruebas automatizadas ni scripts de prueba.

## 8. Reproducibilidad

Los comandos completos para levantar el entorno, probar los estados de PostgreSQL y probar el failover están en la sección 6 de [`docs/PRACTICA_4_4.md`](PRACTICA_4_4.md).

El orden mínimo es:

1. Tener el PostgreSQL de 4.3 levantado.
2. Liberar el `18080` deteniendo el proxy de 4.3.
3. Construir y levantar `infra/docker-compose.4.4.yml`.
4. Validar NGINX con `nginx -t`.
5. Ejecutar las llamadas manuales y revisar los logs con `docker compose logs`.
6. Restaurar los servicios detenidos al terminar.

[CAPTURA: estado final con las dos instancias sanas, el proxy en 18080 y PostgreSQL de 4.3 sano]
