# Práctica 4.4 — Monitoreo, observabilidad y resiliencia

- **Asignatura:** IS-803
- **Guías integradas:** Grupo 06 (salud, readiness y correlación de registros) y Grupo 07 (dos instancias, balanceo y failover)
- **Tema:** 4.4 Monitoreo, observabilidad, resiliencia y escalabilidad
- **Modalidad:** individual
- **Estudiante:** Bryan Arteaga
- **Repositorio:** `Backend-api`
- **Rama:** `practica-4-4`
- **Base:** `practica-infra-proxy` (`daa5bbc`)

## 1. Resumen

La práctica se divide en dos partes que se complementan.

La primera agrega dos sondas a la API. `/api/health` comprueba que el proceso HTTP esté vivo y `/api/ready` comprueba que PostgreSQL responda. Además, un middleware propaga un identificador de correlación por la solicitud, la respuesta y los registros, de modo que una misma petición se pueda seguir en el proxy y en las dos instancias.

La segunda levanta dos instancias de la misma imagen Laravel en los puertos `8001` y `8002`, cada una con un `instance_id` distinto, y las coloca detrás de un NGINX que reparte las solicitudes y reintenta en la otra instancia cuando una falla. El PostgreSQL de la práctica 4.3 se reutiliza tal cual, con su contenedor y su volumen.

Todas las comprobaciones son manuales. No se agregaron pruebas PHPUnit, Pest, Feature ni Unit, ni scripts de prueba al repositorio. El resumen académico está en [`docs/INFORME_4_4.md`](INFORME_4_4.md). Los comandos y las salidas reales están en [`docs/EVIDENCIAS_4_4.md`](EVIDENCIAS_4_4.md).

## 2. Arquitectura

```mermaid
flowchart LR
    C["Cliente<br/>equipo anfitrión<br/>curl"]
    P["NGINX 4.4<br/>is803-4-4-proxy-1<br/>publicado :18080<br/>escucha :8080"]
    A1["api-1<br/>is803-4-4-api-1-1<br/>INSTANCE_ID=api-1<br/>publicado :8001 → :8000"]
    A2["api-2<br/>is803-4-4-api-2-1<br/>INSTANCE_ID=api-2<br/>publicado :8002 → :8000"]
    DB[("PostgreSQL 4.3<br/>is803-4-3-postgres-1<br/>:5432")]

    C -->|"HTTP :18080"| P
    P -->|"round robin<br/>host.docker.internal:8001"| A1
    P -->|"round robin<br/>host.docker.internal:8002"| A2
    A1 -.->|"SELECT 1<br/>postgres:5432"| DB
    A2 -.->|"SELECT 1<br/>postgres:5432"| DB

    subgraph EDGE["Red is803-4-4_edge"]
        P
    end

    subgraph INTERNA["Red is803-4-3_interna (internal: true)"]
        A1
        A2
        DB
    end
```

Las instancias también están conectadas a `is803-4-4_edge`, aunque el tráfico del proxy las alcance por los puertos publicados del anfitrión. Esa conexión es necesaria para que Docker publique los puertos `8001` y `8002`, porque la red interna está marcada como `internal: true` y por sí sola no permite publicar puertos. El detalle está en la sección 6.3.

**Ruta de una solicitud a `/api/ready`:**

1. El cliente ejecuta `curl -H 'X-Correlation-ID: ...' http://localhost:18080/api/ready`.
2. Docker entrega la conexión al contenedor `proxy` en el puerto interno `8080`.
3. NGINX elige una instancia del upstream y reenvía la solicitud a `host.docker.internal:8001` o `:8002`, que son los puertos publicados en el anfitrión.
4. La instancia ejecuta `SELECT 1` contra `postgres:5432` por la red interna.
5. La respuesta vuelve al proxy con la cabecera `X-Correlation-ID`.
6. El cliente recibe el código, el cuerpo y el identificador. NGINX y la instancia dejan el rastro en sus registros.

## 3. Componentes, redes y puertos

Los nombres y las IP corresponden a la ejecución final documentada. Las IP de los contenedores pueden cambiar si se recrean.

| Componente | Contenedor | Función | Redes observadas | Puerto interno | Puerto publicado |
|---|---|---|---|---|---|
| Cliente | equipo anfitrión | Ejecuta `curl` y las comprobaciones manuales | Fuera de Compose | — | — |
| Proxy | `is803-4-4-proxy-1` | Punto de entrada, balanceo y failover | `is803-4-4_edge` (`172.21.0.4`) | `8080/tcp` | `18080` |
| Instancia 1 | `is803-4-4-api-1-1` | API Laravel con `INSTANCE_ID=api-1` | `is803-4-3_interna` (`172.19.0.2`) y `is803-4-4_edge` (`172.21.0.2`) | `8000/tcp` | `8001` |
| Instancia 2 | `is803-4-4-api-2-1` | API Laravel con `INSTANCE_ID=api-2` | `is803-4-3_interna` (`172.19.0.4`) y `is803-4-4_edge` (`172.21.0.3`) | `8000/tcp` | `8002` |
| PostgreSQL | `is803-4-3-postgres-1` | Base de datos reutilizada de 4.3 | `is803-4-3_interna` (`172.19.0.3`) | `5432/tcp` | Ninguno |

El proxy es el único servicio publicado en `18080`. Las instancias se publican en `8001` y `8002` porque la guía pide probarlas por separado y porque el upstream de NGINX usa esos puertos. PostgreSQL no se publica al anfitrión y se reutiliza el volumen `is803-4-3_postgres_data`.

## 4. Parte 1: salud, readiness y correlación

### 4.1 Contrato de `/api/health`

`GET /api/health` responde `200` mientras el proceso HTTP pueda atender la solicitud. No consulta PostgreSQL ni ninguna otra dependencia.

Sin `INSTANCE_ID`, el cuerpo es exactamente el de la práctica 4.1:

```json
{"status":"ok"}
```

Con `INSTANCE_ID` definido, se agrega el campo para identificar la instancia:

```json
{"status":"ok","instance_id":"api-1"}
```

El campo es opcional a propósito. Así la ruta base sigue siendo compatible con las comprobaciones anteriores y el balanceo puede distinguir las instancias.

### 4.2 Contrato de `/api/ready`

`GET /api/ready` ejecuta `DB::select('SELECT 1')`.

| Situación | Código | Cuerpo |
|---|---|---|
| PostgreSQL responde | `200` | `{"ready":true}` |
| PostgreSQL no responde o rechaza la conexión | `503` | `{"ready":false}` |

La respuesta de error no incluye mensaje de excepción, nombre de host, usuario, contraseña, base de datos ni ruta interna. Esos datos tampoco se escriben en el registro. Solo se registra la clase de la excepción, por ejemplo `Illuminate\Database\QueryException`.

La diferencia entre las dos sondas es intencional:

- `health` responde si el proceso está vivo. Es equivalente a una sonda de liveness.
- `ready` responde si la instancia puede atender operaciones que dependen de la base. Es equivalente a una sonda de readiness.

Una instancia puede estar viva y no estar lista. Ese es exactamente el estado que se observó al detener PostgreSQL.

### 4.3 Middleware de correlación

El middleware `App\Http\Middleware\CorrelationId` se registra en el grupo `api` y hace cuatro cosas:

1. Lee la cabecera `X-Correlation-ID` de la solicitud.
2. Elimina saltos de línea y limita el valor a 128 caracteres.
3. Si la cabecera no viene o queda vacía, genera un UUID.
4. Guarda el valor en los atributos de la solicitud, lo agrega al contexto del log y lo devuelve en la cabecera de la respuesta.

El identificador queda disponible para cualquier registro emitido durante la solicitud mediante `Log::withContext`. NGINX reenvía la cabecera sin modificarla y el backend devuelve la misma que recibió, o la generada cuando el cliente no envió ninguna.

### 4.4 Esquema de los registros

Cada operación de las sondas deja una línea con estos campos:

```json
{
  "correlation_id": "f3-r-down-1",
  "timestamp": "2026-12-06T16:19:39+00:00",
  "route": "/api/ready",
  "result": "not_ready",
  "http_status": 503,
  "instance_id": "api-1",
  "exception_class": "Illuminate\\Database\\QueryException"
}
```

`exception_class` solo aparece cuando hay una excepción. Los registros de `503` se emiten con nivel `ERROR`; los de `200`, con nivel `INFO`.

No se registran el mensaje completo de la excepción, la consulta SQL, el host, el usuario, la contraseña, la base ni el stack. En `/api/ready` la excepción se captura dentro del controlador, así que Laravel no vuelca el error completo por su cuenta.

### 4.5 Experimento antes, durante y después de detener PostgreSQL

Se hicieron tres llamadas a `/api/health` y tres a `/api/ready` en cada estado, todas por el proxy y con un identificador enviado por el cliente. El instante de las llamadas con la base arriba y detenida fue `2026-12-06T16:19:39Z`; el de las llamadas posteriores a la restauración fue `2026-12-06T16:19:46Z`.

**`/api/health`**

| Estado | ID | HTTP | `time_total` (s) | Instancia | Cuerpo | Resultado en log |
|---|---|---:|---:|---|---|---|
| Base arriba | `f3-h-up-1` | 200 | 0.011352 | api-1 | `{"status":"ok","instance_id":"api-1"}` | `ok` |
| Base arriba | `f3-h-up-2` | 200 | 0.006216 | api-1 | `{"status":"ok","instance_id":"api-1"}` | `ok` |
| Base arriba | `f3-h-up-3` | 200 | 0.008854 | api-2 | `{"status":"ok","instance_id":"api-2"}` | `ok` |
| Base detenida | `f3-h-down-1` | 200 | 0.008275 | api-1 | `{"status":"ok","instance_id":"api-1"}` | `ok` |
| Base detenida | `f3-h-down-2` | 200 | 0.006941 | api-2 | `{"status":"ok","instance_id":"api-2"}` | `ok` |
| Base detenida | `f3-h-down-3` | 200 | 0.006621 | api-1 | `{"status":"ok","instance_id":"api-1"}` | `ok` |
| Base restaurada | `f3-h-post-1` | 200 | 0.007135 | api-1 | `{"status":"ok","instance_id":"api-1"}` | `ok` |
| Base restaurada | `f3-h-post-2` | 200 | 0.007108 | api-2 | `{"status":"ok","instance_id":"api-2"}` | `ok` |
| Base restaurada | `f3-h-post-3` | 200 | 0.006081 | api-1 | `{"status":"ok","instance_id":"api-1"}` | `ok` |

**`/api/ready`**

| Estado | ID | HTTP | `time_total` (s) | Instancia | Cuerpo | Resultado en log |
|---|---|---:|---:|---|---|---|
| Base arriba | `f3-r-up-1` | 200 | 0.026857 | api-2 | `{"ready":true}` | `ready` |
| Base arriba | `f3-r-up-2` | 200 | 0.026868 | api-1 | `{"ready":true}` | `ready` |
| Base arriba | `f3-r-up-3` | 200 | 0.015387 | api-2 | `{"ready":true}` | `ready` |
| Base detenida | `f3-r-down-1` | 503 | 0.276035 | api-2 | `{"ready":false}` | `not_ready` + `QueryException` |
| Base detenida | `f3-r-down-2` | 503 | 0.107285 | api-1 | `{"ready":false}` | `not_ready` + `QueryException` |
| Base detenida | `f3-r-down-3` | 503 | 0.108585 | api-2 | `{"ready":false}` | `not_ready` + `QueryException` |
| Base restaurada | `f3-r-post-1` | 200 | 0.017092 | api-2 | `{"ready":true}` | `ready` |
| Base restaurada | `f3-r-post-2` | 200 | 0.016153 | api-1 | `{"ready":true}` | `ready` |
| Base restaurada | `f3-r-post-3` | 200 | 0.015673 | api-2 | `{"ready":true}` | `ready` |

Las líneas reales de registro, tomadas de `docker compose logs`, son estas:

```text
production.INFO: probe {"correlation_id":"f3-h-up-1","timestamp":"2026-12-06T16:19:39+00:00","route":"/api/health","result":"ok","http_status":200,"instance_id":"api-1"}
production.ERROR: probe {"correlation_id":"f3-r-down-1","timestamp":"2026-12-06T16:19:39+00:00","route":"/api/ready","result":"not_ready","http_status":503,"instance_id":"api-2","exception_class":"Illuminate\\Database\\QueryException"}
production.INFO: probe {"correlation_id":"f3-r-post-1","timestamp":"2026-12-06T16:19:46+00:00","route":"/api/ready","result":"ready","http_status":200,"instance_id":"api-2"}
```

El mismo identificador se puede buscar en el log del proxy y en el de la instancia. Por ejemplo, `f3-r-down-1` aparece en el acceso del proxy con el upstream elegido y en el log de `api-2` con la clase de la excepción.

**Lectura de los resultados:**

- `health` se mantuvo en `200` en los tres estados. Es lo esperado: el proceso HTTP seguía vivo aunque PostgreSQL estuviera detenido.
- `ready` pasó de `200` a `503` al detener PostgreSQL y volvió a `200` al restaurarlo.
- Los tiempos de `ready` con la base detenida fueron mayores que con la base arriba, porque la conexión falla después de intentar resolver y conectar. No son un benchmark: incluyen proxy, red y la primera conexión de cada solicitud.
- La primera llamada a `ready` con la base detenida tardó `0.276035 s`; las siguientes, alrededor de `0.108 s`. La diferencia es coherente con el intento inicial de conexión y el posterior rechazo rápido.
- No se observó ningún detalle de la base en los cuerpos de error ni en los registros.

[CAPTURA: terminal con las 18 llamadas y la tabla de códigos y tiempos]

### 4.6 Alertas y acciones por estado

| Señal observada | Interpretación | Alerta sugerida | Acción |
|---|---|---|---|
| `health` 200 y `ready` 200 | La instancia está viva y puede usar la base | Ninguna | Mantener la instancia en el balanceo |
| `health` 200 y `ready` 503 | El proceso vive, pero PostgreSQL no responde | Crítica si se mantiene varias comprobaciones seguidas | Sacar la instancia del balanceo; revisar PostgreSQL, su contenedor, el volumen y la red; no reiniciar la API por este síntoma |
| `health` 200 y `ready` con timeout | El proceso vive, pero la comprobación no termina | Advertencia o crítica según la duración | Revisar latencia de la base, timeouts y saturación; no confundir con una caída del proceso |
| `health` 503 o timeout | El proceso HTTP no responde | Crítica | Reiniciar la instancia, revisar logs y recursos; el problema no es la base |
| `ready` vuelve a 200 | La dependencia se recuperó | Cerrar la alerta | Verificar varias llamadas y observar unos minutos antes de dar por resuelto |
| `ready` 503 en ambas instancias | PostgreSQL es un punto único de fallo | Crítica | Restaurar la base; el balanceo no puede compensar una dependencia común caída |

En producción conviene exigir varias fallas consecutivas antes de alertar, por ejemplo tres comprobaciones separadas por diez segundos, para evitar ruido por un fallo transitorio. En esta práctica se hizo una llamada por estado para que la relación causa-efecto fuera visible.

La alerta de `ready` no debe disparar un reinicio automático de la API. El proceso está sano; el problema está en la dependencia. Reiniciar la instancia solo agrega ruido y puede empeorar la situación si la base está bajo carga.

### 4.7 Límites de `SELECT 1`

`SELECT 1` demuestra que la instancia puede abrir una conexión y que PostgreSQL acepta una consulta trivial. No demuestra todo lo que la aplicación necesita para operar.

| Lo que sí comprueba | Lo que no comprueba |
|---|---|
| Que el host y el puerto son alcanzables | Que las tablas y columnas existan |
| Que las credenciales de conexión son aceptadas | Que las migraciones estén aplicadas |
| Que el usuario puede ejecutar una consulta trivial | Que el usuario tenga permisos sobre las tablas reales |
| Que el servidor responde en ese momento | Que la latencia cumpla un objetivo de servicio |
| Que la base no está caída del todo | Que no haya bloqueos, saturación del pool, lag de réplica o falta de disco |

Una base lenta puede responder `SELECT 1` en pocos milisegundos y fallar en una consulta pesada. Una base con el esquema incompleto también puede responder `SELECT 1` y hacer que las rutas de negocio fallen. Por eso la sonda es útil para distinguir «proceso vivo» de «base disponible», pero no reemplaza una verificación de readiness de la aplicación completa.

Para una versión más estricta se podría consultar una tabla conocida, verificar la versión de migraciones, imponer un timeout explícito y medir la latencia. También conviene separar la sonda de infraestructura de la de aplicación: no es lo mismo «PostgreSQL acepta conexiones» que «esta versión del esquema puede atender tráfico».

## 5. Parte 2: dos instancias y NGINX

### 5.1 Las dos instancias

El compose `infra/docker-compose.4.4.yml` define `api-1` y `api-2` a partir de la misma imagen `is803-api:4.4`. Cada una recibe un `INSTANCE_ID` distinto, se publica en un puerto distinto y usa el mismo PostgreSQL de 4.3.

```yaml
services:
  api-1:
    environment:
      APP_ENV: production
      APP_DEBUG: "false"
      APP_KEY: ${APP_KEY:?Define APP_KEY en infra/.env}
      DB_CONNECTION: pgsql
      DB_HOST: postgres
      DB_PORT: "5432"
      DB_DATABASE: ${POSTGRES_DB:-laravel}
      DB_USERNAME: ${POSTGRES_USER:-laravel}
      DB_PASSWORD: ${POSTGRES_PASSWORD:?Define POSTGRES_PASSWORD en infra/.env}
      LOG_CHANNEL: stderr
      INSTANCE_ID: api-1
    ports:
      - "8001:8000"
    networks:
      - interna
      - edge
```

`api-2` es igual, con `INSTANCE_ID: api-2` y el puerto `8002`. Los valores reales de `APP_KEY` y `POSTGRES_PASSWORD` viven en `infra/.env`, que está ignorado por Git. No se copian a la imagen ni a la documentación.

La ruta base de `/api/health` se mantiene compatible. Sin `INSTANCE_ID`, la respuesta sigue siendo exactamente `{"status":"ok"}`. Se comprobó ejecutando la imagen con un contenedor temporal sin esa variable:

```text
HTTP/1.1 200 OK
X-Correlation-ID: 388ff64c-bbab-4d42-88c0-3591714c8132

{"status":"ok"}
```

La suite existente sigue pasando. No se agregó ninguna prueba nueva:

```text
$ php artisan test
{"tool":"phpunit","result":"passed","tests":2,"passed":2,"assertions":2,"duration_ms":100}
```

La imagen se construye con `--no-dev`, así que PHPUnit no está dentro del contenedor. La suite se ejecuta en el anfitrión, donde sí están las dependencias de desarrollo.

### 5.2 Configuración de NGINX

Archivo: `infra/nginx/proxy.4.4.conf`.

```nginx
upstream api_cluster {
    server host.docker.internal:8001 max_fails=1 fail_timeout=5s;
    server host.docker.internal:8002 max_fails=1 fail_timeout=5s;
}

map $sent_http_x_correlation_id $log_correlation_id {
    default $sent_http_x_correlation_id;
    ""      $http_x_correlation_id;
}

log_format with_correlation '$remote_addr - $remote_user [$time_local] "$request" '
                            '$status $body_bytes_sent "$http_referer" '
                            '"$http_user_agent" correlation_id=$log_correlation_id '
                            'upstream=$upstream_addr';

server {
    listen 8080;
    server_name _;

    access_log /dev/stdout with_correlation;

    location /api/ {
        proxy_pass http://api_cluster;

        proxy_http_version 1.1;
        proxy_set_header Host $host;
        proxy_set_header X-Correlation-ID $http_x_correlation_id;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;

        proxy_connect_timeout 5s;
        proxy_read_timeout 30s;

        proxy_next_upstream error timeout;
        proxy_next_upstream_tries 2;
        proxy_next_upstream_timeout 10s;
    }
}
```

Puntos importantes:

- `proxy_pass http://api_cluster` no lleva barra final, así que `/api/health` llega al upstream como `/api/health`.
- `max_fails=1` retira un servidor del reparto después de una falla y `fail_timeout=5s` indica cuánto tiempo se mantiene fuera antes de volver a probarlo.
- `proxy_next_upstream error timeout` permite reintentar en otra instancia cuando hay un error de conexión o un timeout, pero no cuando la aplicación responde `500`, `502`, `503` o `504`. Esa decisión evita ocultar errores de la aplicación y reintentar operaciones que ya se ejecutaron.
- `proxy_next_upstream_tries 2` limita el reintento a una segunda instancia. Sin ese límite, una cadena de fallos podría multiplicar los intentos.
- `proxy_connect_timeout 5s` y `proxy_read_timeout 30s` acotan la espera. `proxy_next_upstream_timeout 10s` acota el tiempo total dedicado a reintentos.
- `X-Correlation-ID` se reenvía sin cambios. El `map` del log prefiere el ID que Laravel devolvió en la respuesta y usa el de la solicitud cuando NGINX genera un error sin pasar por la API, como el `502`.

La configuración se validó con `nginx -t` y se recargó con `nginx -s reload`. Ambas operaciones terminaron sin errores.

### 5.3 Decisión de topología para que NGINX alcance las instancias

El proxy corre dentro de un contenedor. Para NGINX, `localhost` es el propio contenedor, no el equipo anfitrión. Por eso el upstream no usa `localhost:8001` ni `127.0.0.1:8001`.

Se eligió `host.docker.internal` con esta entrada en el servicio `proxy`:

```yaml
extra_hosts:
  - "host.docker.internal:host-gateway"
```

En Linux, `host.docker.internal` no existe por defecto; `host-gateway` lo resuelve a la puerta de enlace del anfitrión. En la ejecución documentada, NGINX registró los upstream como `172.17.0.1:8001` y `172.17.0.1:8002`, que es la puerta de enlace de Docker, no la IP interna de las instancias.

Ventajas de esta decisión:

- El upstream usa exactamente los puertos publicados `8001` y `8002`, que son los que pide la guía.
- Las instancias se pueden probar de forma directa desde el anfitrión, sin pasar por el proxy.
- La configuración es explícita y no depende de que NGINX comparta una red con las instancias.

Costos y límites:

- Hay un salto adicional por la puerta de enlace y el NAT del anfitrión.
- El puerto publicado queda accesible desde el anfitrión y desde cualquier contenedor que pueda alcanzar esa puerta. En un entorno real conviene restringirlo con firewall o usar una red de servicio.
- Depende de `extra_hosts`; si se ejecuta en otro entorno sin esa entrada, el nombre no resuelve.

La alternativa sería poner el proxy y las instancias en la misma red de Compose y usar `api-1:8000` y `api-2:8000`. Es más directa y evita el NAT, pero entonces el upstream no usaría los puertos `8001` y `8002` y las pruebas directas a esos puertos quedarían separadas del camino real. Para el laboratorio se prefirió la primera opción porque hace visible el requisito de los dos puertos y permite comprobar cada instancia por separado.

**Detalle de la red interna.** `is803-4-3_interna` tiene `internal: true`. Cuando las instancias se dejaron solo en esa red, Docker creó la configuración de puertos pero no la aplicó: `NetworkSettings.Ports` quedó vacío y `8001`/`8002` no respondían. La conexión a `edge` es la que habilita la publicación. Por eso las instancias están en `interna` para PostgreSQL y en `edge` para los puertos; el proxy está solo en `edge`. PostgreSQL sigue sin estar publicado.

### 5.4 Balanceo round-robin

Se hicieron diez solicitudes a `http://localhost:18080/api/health` con identificadores `f4-lb-1` a `f4-lb-10`.

| ID | Instancia | HTTP | `time_total` (s) | Upstream en el log |
|---|---|---:|---:|---|
| `f4-lb-1` | api-1 | 200 | 0.007478 | `172.17.0.1:8001` |
| `f4-lb-2` | api-1 | 200 | 0.006257 | `172.17.0.1:8001` |
| `f4-lb-3` | api-1 | 200 | 0.005514 | `172.17.0.1:8001` |
| `f4-lb-4` | api-2 | 200 | 0.192221 | `172.17.0.1:8002` |
| `f4-lb-5` | api-1 | 200 | 0.011440 | `172.17.0.1:8001` |
| `f4-lb-6` | api-2 | 200 | 0.006107 | `172.17.0.1:8002` |
| `f4-lb-7` | api-1 | 200 | 0.006425 | `172.17.0.1:8001` |
| `f4-lb-8` | api-2 | 200 | 0.007048 | `172.17.0.1:8002` |
| `f4-lb-9` | api-1 | 200 | 0.005975 | `172.17.0.1:8001` |
| `f4-lb-10` | api-2 | 200 | 0.005973 | `172.17.0.1:8002` |

Resultado: seis solicitudes a `api-1` y cuatro a `api-2`, todas con `200`.

El reparto no fue una alternancia estricta. Las tres primeras fueron a `api-1` y luego la secuencia se estabilizó. En otra ejecución de la misma prueba, la secuencia fue `api-1, api-2, api-1, api-2, api-2, api-1, api-2, api-1, api-2, api-1`, con dos `api-2` consecutivas. Eso muestra que el round-robin de NGINX no garantiza una alternancia global visible para el cliente.

La explicación es que el contador del round-robin es por proceso trabajador de NGINX, no un contador único compartido entre todos. NGINX arranca varios workers y el sistema operativo reparte las conexiones entre ellos. Cada worker lleva su propia secuencia. Con `curl` se abre una conexión nueva por solicitud, así que cada una puede caer en un worker distinto. El resultado global puede desviarse de la alternancia, aunque tiende a repartirse de forma pareja con muchas solicitudes.

Para diez solicitudes no se debe concluir que el balanceo esté mal. La prueba correcta es estadística: muchas solicitudes y conteo por instancia. Si se necesita afinidad de sesión, se puede usar `ip_hash`; si se busca repartir por carga, `least_conn`; si se quiere forzar una secuencia estricta para una demostración, se puede reducir a un worker, aunque no es una configuración recomendada para producción.

### 5.5 Failover y servicio residual

Se detuvo `api-1` con `docker compose -f infra/docker-compose.4.4.yml stop api-1` y se hicieron cinco solicitudes. Luego se restauró y se repitieron diez. Finalmente se detuvieron las dos para observar el límite.

| Escenario | Instante (UTC) | HTTP | Instancia activa | Upstream en el log | Pérdida o degradación | Medida correctiva |
|---|---|---|---:|---|---|---|
| Normal, dos instancias | 16:22:48 | 200 | api-1 y api-2 | `8001` y `8002` | Ninguna | Ninguna |
| `api-1` detenida, primera solicitud | 16:22:58 | 200 | api-2 | `8001, 8002` | Un fallo de conexión interno; NGINX reintentó y el cliente no vio error | `max_fails=1` deshabilita `api-1` durante `5s` |
| `api-1` detenida, siguientes solicitudes | 16:22:58 | 200 | api-2 | `8002` | Capacidad reducida a la mitad; el servicio sigue disponible | Mantener `api-2`; revisar por qué cayó `api-1` |
| `api-1` restaurada | 16:23:09 | 200 | api-2 y api-1 | `8002` y `8001` | Recuperación; la primera respuesta a `api-1` tardó `0.174598 s` | Esperar `fail_timeout` y verificar con varias llamadas |
| Ambas detenidas | 16:23:19 | 502 | Ninguna | `8002, 8001` | Caída total; NGINX no tiene upstream sano | Restaurar las instancias; el `502` lo genera NGINX |
| Ambas restauradas | 16:23:30 | 200 | api-1 | `8001` | Recuperación | Verificar `200` y observar los logs |

La primera solicitud con `api-1` detenida es la más interesante. El log de NGINX muestra dos upstreams:

```text
... "GET /api/health HTTP/1.1" 200 48 ... correlation_id=f4-fail-1 upstream=172.17.0.1:8001, 172.17.0.1:8002
```

NGINX intentó `8001`, recibió `Connection refused`, marcó el servidor como temporalmente deshabilitado y reintentó en `8002`. El cliente recibió `200` y el cuerpo de `api-2`. El error quedó en el log de NGINX:

```text
[error] connect() failed (111: Connection refused) while connecting to upstream ... upstream: "http://172.17.0.1:8001/api/health"
[warn] upstream server temporarily disabled while connecting to upstream
```

No hubo error visible para el cliente en esa solicitud, pero sí un fallo interno y un reintento. Las siguientes solicitudes fueron directamente a `8002` mientras `api-1` estuvo fuera. El servicio residual es real: con una instancia menos, la aplicación sigue respondiendo, pero con la mitad de capacidad y sin tolerancia a una segunda falla.

Al restaurar `api-1`, no volvió a recibir tráfico de inmediato. `fail_timeout=5s` la mantiene fuera durante ese periodo y luego NGINX la prueba de nuevo. Pasados diez segundos, el reparto volvió a incluirla. La primera respuesta de `api-1` fue más lenta (`0.174598 s`) porque el proceso estaba arrancando y atendiendo su primera solicitud.

Con las dos instancias detenidas, NGINX devolvió `502 Bad Gateway` en `0.000744 s`, sin cuerpo JSON de la API. No hay reintento posible contra un upstream sano. Ese `502` es generado por NGINX, no por Laravel, y su log conserva el `X-Correlation-ID` de la solicitud.

### 5.6 Timeouts, reintentos y riesgo de duplicar un POST

Los timeouts definen cuánto puede esperar el cliente y cuánto puede tardar NGINX en declarar una falla.

- `proxy_connect_timeout 5s` cubre el establecimiento de la conexión. Si la instancia rechaza la conexión, la falla es inmediata; si los paquetes se descartan, puede agotarse el tiempo.
- `proxy_read_timeout 30s` cubre la espera de la respuesta. Una operación lenta puede terminar en `504`.
- `proxy_next_upstream_timeout 10s` limita el tiempo total de los reintentos.
- `proxy_next_upstream_tries 2` permite como máximo una segunda instancia.

La diferencia entre `502` y `504` depende de cómo falle el upstream. En esta prueba, al detener el contenedor los puertos quedaron cerrados y el anfitrión rechazó la conexión con RST; NGINX respondió `502` casi de inmediato. En la práctica 4.3, al detener el backend dentro de la red, el nombre seguía resolviendo y los paquetes se descartaban sin RST; NGINX agotó el timeout y respondió `504`. Ambos son fallos de gateway, pero con causas distintas.

El riesgo de duplicar un `POST` aparece cuando un reintento se hace después de que la primera instancia recibió y ejecutó la operación, pero antes de que el cliente reciba la respuesta. Por defecto, NGINX no reintenta métodos no idempotentes como `POST`, `PATCH` o `LOCK` si la solicitud ya se envió al upstream. La opción `non_idempotent` permite ese comportamiento y no está habilitada en esta configuración. Un fallo en la etapa de conexión, antes de enviar el cuerpo, sí puede reintentarse sin ejecutar dos veces la operación.

Aun así, el riesgo existe en otros niveles:

- Si se habilita `non_idempotent`, un `POST` puede ejecutarse dos veces.
- Si el cliente reintenta por su cuenta tras un timeout, también puede duplicar.
- Si se agregan `http_502` o `http_503` a `proxy_next_upstream`, NGINX podría reintentar respuestas de error de la aplicación y duplicar efectos.

Para operaciones críticas conviene usar claves de idempotencia, deduplicación en la base o una cola de salida. También se puede limitar el reintento a `GET` y `HEAD`, o desactivarlo para escrituras. El reintento automático es valioso para lecturas y para fallos de conexión, pero no es una solución universal para escrituras.

### 5.7 Correlación a través del proxy

Una solicitud con `X-Correlation-ID: f4-header-1` devolvió la misma cabecera:

```text
HTTP/1.1 200 OK
Server: nginx/1.27.5
Content-Type: application/json
X-Correlation-ID: f4-header-1

{"status":"ok","instance_id":"api-1"}
```

El log de NGINX registró el identificador y el upstream:

```text
... "GET /api/health HTTP/1.1" 200 48 ... correlation_id=f4-header-1 upstream=172.17.0.1:8001
```

Cuando el cliente no envía la cabecera, Laravel genera un UUID y lo devuelve. El `map` del log hace que NGINX registre ese mismo ID de respuesta:

```text
... "GET /api/health HTTP/1.1" 200 48 ... correlation_id=f72c75f4-e696-471f-9710-a129d064e9d1 upstream=172.17.0.1:8002
```

Y la instancia deja la línea correspondiente:

```text
production.INFO: probe {"correlation_id":"f72c75f4-e696-471f-9710-a129d064e9d1","timestamp":"2026-12-06T16:22:48+00:00","route":"/api/health","result":"ok","http_status":200,"instance_id":"api-2"}
```

En el `502` generado por NGINX no hay respuesta de Laravel, pero el log conserva el ID de la solicitud:

```text
... "GET /api/health HTTP/1.1" 502 157 ... correlation_id=f4-502 upstream=172.17.0.1:8002, 172.17.0.1:8001
```

Así, un mismo identificador permite reconstruir el recorrido en el proxy y en la instancia que atendió, y también identificar los casos en los que NGINX respondió sin llegar a la API.

## 6. Cómo reproducir el entorno

Requisitos: Docker con Compose v2, la imagen construible, el puerto `18080` libre y el PostgreSQL de 4.3 disponible.

```bash
cd "$(git rev-parse --show-toplevel)"

# 1. Variables locales. No versionar infra/.env.
#    Si no existe, copiar la plantilla y completar APP_KEY y POSTGRES_PASSWORD.
cp infra/.env.example infra/.env

# 2. Validar el compose sin imprimir secretos.
docker compose -f infra/docker-compose.4.4.yml --env-file infra/.env config --quiet

# 3. Asegurar el PostgreSQL de 4.3.
docker compose -f infra/docker-compose.yml up -d postgres

# 4. Liberar el 18080 si el proxy de 4.3 está corriendo.
docker compose -f infra/docker-compose.yml stop proxy backend archivos

# 5. Construir y levantar las dos instancias y el proxy.
docker compose -f infra/docker-compose.4.4.yml --env-file infra/.env up -d --build

# 6. Validar y recargar NGINX.
docker compose -f infra/docker-compose.4.4.yml exec -T proxy nginx -t
docker compose -f infra/docker-compose.4.4.yml exec -T proxy nginx -s reload

# 7. Comprobar el estado y los puertos.
docker compose -f infra/docker-compose.4.4.yml ps
docker compose -f infra/docker-compose.yml ps postgres
```

Comprobaciones básicas:

```bash
curl -i http://localhost:8001/api/health
curl -i http://localhost:8002/api/health
curl -i http://localhost:18080/api/health
curl -i -H 'X-Correlation-ID: prueba-1' http://localhost:18080/api/ready
```

Prueba de la base:

```bash
# Detener PostgreSQL y observar el cambio de readiness.
docker compose -f infra/docker-compose.yml stop postgres

for id in prueba-down-1 prueba-down-2 prueba-down-3; do
  curl -sS -w '\ncode=%{http_code} time=%{time_total}\n' \
    -H "X-Correlation-ID: $id" http://localhost:18080/api/ready
done

# Restaurar y esperar a que el contenedor esté sano.
docker compose -f infra/docker-compose.yml start postgres
sleep 6
curl -i -H 'X-Correlation-ID: prueba-up-1' http://localhost:18080/api/ready
```

Prueba de failover:

```bash
# Reparto normal.
for i in $(seq 1 10); do
  curl -sS -H "X-Correlation-ID: lb-$i" http://localhost:18080/api/health
  echo
done

# Detener una instancia y observar el reintento.
docker compose -f infra/docker-compose.4.4.yml stop api-1

for i in $(seq 1 5); do
  curl -sS -w '\ncode=%{http_code} time=%{time_total}\n' \
    -H "X-Correlation-ID: fail-$i" http://localhost:18080/api/health
done

# Restaurar y esperar el fail_timeout.
docker compose -f infra/docker-compose.4.4.yml start api-1
sleep 10

for i in $(seq 1 10); do
  curl -sS -H "X-Correlation-ID: recover-$i" http://localhost:18080/api/health
  echo
done
```

Los logs se consultan sin imprimir variables de entorno:

```bash
docker compose -f infra/docker-compose.4.4.yml logs --no-log-prefix api-1 api-2
docker compose -f infra/docker-compose.4.4.yml logs --no-log-prefix proxy
```

Para detener el laboratorio sin borrar el volumen de PostgreSQL:

```bash
docker compose -f infra/docker-compose.4.4.yml down
```

El PostgreSQL de 4.3 se detiene aparte con su propio compose. No se debe ejecutar `down -v` sobre 4.3 si se quieren conservar los datos.

## 7. Validación y pruebas

| Comprobación | Resultado |
|---|---|
| `docker compose -f infra/docker-compose.4.4.yml config --quiet` | Sin errores |
| `nginx -t` dentro del proxy | `syntax is ok`, `test is successful` |
| `nginx -s reload` | Recarga correcta |
| `php artisan test` en el anfitrión | 2 pruebas, 2 aprobadas, 2 aserciones |
| `/api/health` sin `INSTANCE_ID` | `200` y cuerpo exacto `{"status":"ok"}` |
| `/api/health` con `INSTANCE_ID` | `200` y `instance_id` de la instancia |
| `/api/ready` con PostgreSQL arriba | `200` y `{"ready":true}` |
| `/api/ready` con PostgreSQL detenido | `503` y `{"ready":false}` |
| `/api/ready` tras restaurar | `200` y `{"ready":true}` |
| Cabecera `X-Correlation-ID` | Se conserva y se devuelve |
| ID generado por Laravel | Aparece en la respuesta y en los logs del proxy y de la API |
| Balanceo con dos instancias | 10 solicitudes, 10 respuestas `200`, reparto entre las dos |
| Failover con una instancia detenida | 5 solicitudes, 5 respuestas `200`, atendidas por la instancia viva |
| Recuperación | El reparto vuelve a incluir la instancia restaurada |
| Ambas instancias detenidas | `502` de NGINX, sin cuerpo de la API |

No se agregaron pruebas automatizadas ni scripts de prueba. La suite existente se ejecutó para comprobar que los cambios no rompieron el proyecto.

## 8. Decisiones técnicas

- **Dos sondas con responsabilidades distintas.** `health` mide la vida del proceso y `ready` mide la disponibilidad de PostgreSQL. Mezclarlas haría que un fallo de base pareciera un fallo de la API y provocaría reinicios innecesarios.
- **`/api/health` compatible hacia atrás.** El `instance_id` solo se agrega si `INSTANCE_ID` está definido. La respuesta base sigue siendo la de 4.1.
- **Correlación en el middleware, no en cada ruta.** Así cualquier ruta del grupo `api` recibe el identificador y el contexto del log sin repetir código.
- **ID generado por Laravel cuando falta la cabecera.** El cliente no está obligado a enviar uno, pero siempre recibe un identificador utilizable.
- **Log seguro.** Se registra la clase de la excepción, no el mensaje ni las credenciales. El cuerpo del `503` tampoco revela detalles.
- **Dos instancias de la misma imagen.** Se evita duplicar código y se demuestra que el balanceo funciona con procesos equivalentes.
- **Upstream por `host.docker.internal`.** Permite usar los puertos publicados `8001` y `8002` y probar cada instancia por separado. La alternativa por nombre de servicio queda documentada como mejora para un entorno más cerrado.
- **Instancias en `interna` y `edge`.** La red interna es para PostgreSQL; la red edge es necesaria para publicar los puertos porque la interna es `internal: true`.
- **Reutilizar PostgreSQL de 4.3.** No se crea una segunda base ni se duplica el volumen. El fallo de la base se prueba deteniendo el contenedor existente.
- **`max_fails=1` y `fail_timeout=5s`.** Son valores de laboratorio que hacen visible el failover en pocos segundos. En producción se ajustan según la tolerancia a fallos y la frecuencia de comprobación.
- **Reintento limitado y sin `non_idempotent`.** Se prioriza no duplicar escrituras sobre reintentar cualquier error.
- **`502` visible cuando no hay upstream.** Es preferible un error explícito del gateway a una respuesta vacía o a un tiempo de espera largo.
- **Puerto `18080`.** El `8080` del anfitrión estaba ocupado por un contenedor ajeno. NGINX conserva `listen 8080` dentro del contenedor y solo cambia el puerto publicado.

## 9. Dificultades encontradas

- **El `8080` del anfitrión estaba ocupado.** Se publicó el proxy en `18080` y se mantuvo el puerto interno. El compose permite cambiarlo con `PROXY_PORT`.
- **`localhost` dentro del contenedor no es el anfitrión.** Fue necesario usar `host.docker.internal` y `extra_hosts: host-gateway` para que NGINX alcanzara los puertos publicados.
- **La red interna no publica puertos.** Al dejar las instancias solo en `is803-4-3_interna`, los puertos `8001` y `8002` no respondían aunque el compose declarara el mapeo. Se agregó `edge` y se verificó con `docker inspect` que `NetworkSettings.Ports` quedara poblado.
- **El round-robin no es una alternancia global.** La primera prueba mostró seis solicitudes a una instancia y cuatro a la otra; otra ejecución mostró dos consecutivas a la misma instancia. Se explicó por los contadores por worker y se ajustó la interpretación de la prueba.
- **El primer reintento no es visible para el cliente.** La solicitud que encontró `api-1` caída recibió `200`, pero el log de NGINX mostró el `Connection refused` y el reintento. Sin revisar el log, el fallo habría pasado desapercibido.
- **La recuperación no es instantánea.** Después de restaurar `api-1`, `fail_timeout=5s` la mantuvo fuera un tiempo. Hubo que esperar y repetir las solicitudes para verla de nuevo en el reparto.
- **La imagen no incluye dependencias de desarrollo.** `php artisan test` se ejecutó en el anfitrión, no dentro del contenedor, porque la imagen se construye con `--no-dev`.
- **Los logs del proxy necesitaban el ID generado.** Con `$http_x_correlation_id` solo se veía el ID enviado por el cliente. Se agregó un `map` que prefiere `$sent_http_x_correlation_id`, de modo que también se registra el UUID generado por Laravel.
- **El `502` y el `504` tienen causas distintas.** El rechazo activo de la conexión produce `502`; la falta de respuesta dentro del timeout produce `504`. La diferencia se documentó para no atribuir ambos al mismo problema.

## 10. Correspondencia con las guías y el enunciado

| Requisito | Dónde se cumple |
|---|---|
| `/api/health` responde `200 {"status":"ok"}` sin base | Sección 4.1; comprobación con la imagen sin `INSTANCE_ID` |
| `/api/health` agrega `instance_id` solo si está definido | Sección 4.1 y 5.1 |
| `/api/ready` ejecuta `SELECT 1` | Sección 4.2; `ProbeController::ready` |
| `/api/ready` responde `200 {"ready":true}` | Sección 4.5; tabla de `ready` |
| `/api/ready` responde `503 {"ready":false}` sin detalles | Sección 4.2 y 4.5 |
| Registro de operaciones críticas con ID, instante, ruta, resultado y clase de excepción | Sección 4.4; líneas de log |
| ID entrante reutilizado o generado | Sección 4.3 y 5.7 |
| ID devuelto en la cabecera | Sección 4.3 y 5.7 |
| Experimento con base arriba, detenida y restaurada | Sección 4.5; 3 + 3 llamadas por estado |
| Código HTTP y `time_total` documentados | Sección 4.5; tablas de salud y readiness |
| Logs correlacionados con el mismo ID | Sección 4.4, 4.5 y 5.7 |
| Alertas y acciones por estado | Sección 4.6 |
| Límites de `SELECT 1` | Sección 4.7 |
| Dos instancias en `8001` y `8002` | Sección 3 y 5.1 |
| `instance_id` distinto por instancia | Sección 5.1; compose |
| `/api/health` base sin cambios | Sección 5.1; contenedor temporal |
| `php artisan test` sigue pasando | Sección 5.1 y 7 |
| Upstream con las dos instancias | Sección 5.2 |
| `max_fails=1` y `fail_timeout=5s` | Sección 5.2 y 5.5 |
| `proxy_pass` desde `/api/` | Sección 5.2 |
| Validación con `nginx -t` | Sección 5.2 y 7 |
| Decisión de topología para alcanzar las instancias | Sección 5.3 |
| `X-Correlation-ID` sin cambios por el proxy | Sección 5.7 |
| Diez solicitudes y reparto por instancia | Sección 5.4 |
| Explicación de la imperfección del round-robin | Sección 5.4 |
| Detener una instancia y observar errores transitorios | Sección 5.5 |
| Servicio residual con una instancia | Sección 5.5 |
| Restaurar y verificar recuperación | Sección 5.5 |
| Timeouts y reintentos limitados | Sección 5.6 |
| Riesgo de duplicar un POST | Sección 5.6 |
| Tabla de escenario, instante, HTTP, instancia, pérdida y medida | Sección 5.5 |
| PostgreSQL de 4.3 reutilizado | Sección 3 y 6 |
| Sin pruebas automatizadas nuevas | Sección 7 |
| Sin secretos en la documentación | Sección 5.1 y 6; `infra/.env` ignorado |

## 11. Límites y advertencias

- **Entorno de laboratorio.** Las instancias usan `php artisan serve`, que no es un servidor de producción. No hay PHP-FPM, HTTPS, límites de conexión ni ajustes de rendimiento.
- **Sesiones y caché locales.** `SESSION_DRIVER=file` y `CACHE_STORE=file` significan que cada instancia tiene sus propios archivos. Las rutas de las sondas no usan sesión ni caché, pero una aplicación real con estado necesitaría un almacén compartido, por ejemplo Redis o la base, para que el balanceo no rompa la sesión.
- **Un solo PostgreSQL.** La base es un punto único de fallo. El balanceo de la API no protege contra su caída; para eso harían falta réplicas, respaldo y una estrategia de recuperación.
- **Sin métricas ni trazas.** La observabilidad se limita a logs en la salida estándar. No se integró Prometheus, OpenTelemetry ni un agregador de logs. El ID de correlación es el mecanismo principal de seguimiento.
- **Sin comprobaciones activas de NGINX.** `max_fails` y `fail_timeout` son pasivos: NGINX descubre la falla cuando intenta usarla. No hay un health check activo de NGINX OSS en esta configuración.
- **Tiempos indicativos.** Los `time_total` incluyen el proxy, la red y el arranque en frío. No son una medición de latencia de la base ni un benchmark.
- **`SELECT 1` es una sonda mínima.** No garantiza esquema, permisos de tablas, latencia ni consistencia. La sección 4.7 detalla sus límites.
- **El failover no es instantáneo.** Hay una ventana de `fail_timeout` y una primera solicitud que puede pagar el reintento o el arranque de la instancia restaurada.
- **Un `POST` puede duplicarse en otros niveles.** La configuración actual no habilita `non_idempotent`, pero el cliente, un proxy externo o un cambio futuro podrían reintentar una escritura. Las claves de idempotencia siguen siendo necesarias para operaciones críticas.
- **Los logs no son inmutables.** Se escriben en la salida estándar del contenedor y dependen de la retención de Docker. En producción se enviarían a un colector central.

## 12. Contribución individual

La práctica fue realizada de forma individual por **Bryan Arteaga**. El trabajo incluyó el diseño de las sondas, el middleware de correlación, el esquema de logs, la configuración de las dos instancias, el upstream de NGINX, la validación de la topología, la ejecución de las pruebas manuales y la documentación de resultados.

El repositorio quedó en la rama `practica-4-4`. La documentación no contiene contraseñas, `APP_KEY`, tokens ni el contenido de `infra/.env`.
