# Práctica 4.4 — Monitoreo, observabilidad y resiliencia

- **Asignatura:** IS-803
- **Tema:** 4.4 Monitoreo, observabilidad, resiliencia y escalabilidad
- **Modalidad:** individual
- **Estudiante:** Bryan Arteaga
- **Repositorio:** `Backend-api`
- **Rama:** `practica-4-4`
- **Evidencias:** [`EVIDENCIAS_PRUEBAS_MANUALES.md`](EVIDENCIAS_PRUEBAS_MANUALES.md)

## 1. Resumen

La práctica comprueba dos cosas. Primero, que una API puede distinguir entre estar viva y estar lista, y que sus registros se pueden seguir con un identificador de correlación. Segundo, que dos instancias de la misma API detrás de NGINX mantienen el servicio cuando una falla.

Se agregaron dos sondas. `/api/health` comprueba que el proceso HTTP responda y `/api/ready` comprueba que PostgreSQL acepte una consulta trivial. Un middleware propaga `X-Correlation-ID` por la solicitud, la respuesta y los registros. Las dos instancias usan la misma imagen Laravel, se publican en `8001` y `8002`, tienen un `INSTANCE_ID` distinto y comparten el PostgreSQL de la práctica 4.3.

Todas las comprobaciones fueron manuales. No se agregaron pruebas automatizadas ni scripts de prueba al repositorio.

## 2. Arquitectura

```mermaid
flowchart LR
    C["Cliente<br/>equipo anfitrión<br/>curl"]
    P["NGINX 4.4<br/>proxy<br/>publicado :18080<br/>escucha :8080"]
    A1["api-1<br/>INSTANCE_ID=api-1<br/>publicado :8001 → :8000"]
    A2["api-2<br/>INSTANCE_ID=api-2<br/>publicado :8002 → :8000"]
    DB[("PostgreSQL 4.3<br/>:5432")]

    C -->|"HTTP :18080"| P
    P -->|"round robin<br/>host.docker.internal:8001"| A1
    P -->|"round robin<br/>host.docker.internal:8002"| A2
    A1 -.->|"SELECT 1"| DB
    A2 -.->|"SELECT 1"| DB
```

| Componente | Función | Puerto interno | Puerto publicado | Redes |
|---|---|---|---|---|
| Cliente | Ejecuta `curl` desde el anfitrión | — | — | Fuera de Compose |
| `proxy` | NGINX, punto de entrada y balanceo | `8080` | `18080` | `is803-4-4_edge` |
| `api-1` | Instancia Laravel con `INSTANCE_ID=api-1` | `8000` | `8001` | `is803-4-3_interna` y `is803-4-4_edge` |
| `api-2` | Instancia Laravel con `INSTANCE_ID=api-2` | `8000` | `8002` | `is803-4-3_interna` y `is803-4-4_edge` |
| PostgreSQL | Base reutilizada de la práctica 4.3 | `5432` | Ninguno | `is803-4-3_interna` |

El proxy es el único servicio publicado en `18080`. Las instancias se publican en `8001` y `8002` para probarlas por separado y porque el upstream de NGINX usa esos puertos. PostgreSQL no se publica al anfitrión y se reutiliza el volumen de 4.3.

**Ruta de una solicitud a `/api/ready`:**

1. El cliente ejecuta `curl -H 'X-Correlation-ID: ...' http://localhost:18080/api/ready`.
2. Docker entrega la conexión al contenedor `proxy` en el puerto interno `8080`.
3. NGINX elige una instancia del upstream y reenvía la solicitud a `host.docker.internal:8001` o `:8002`.
4. La instancia ejecuta `SELECT 1` contra `postgres:5432` por la red interna.
5. La respuesta vuelve al proxy con la cabecera `X-Correlation-ID`.
6. El cliente recibe el código, el cuerpo y el identificador. NGINX y la instancia dejan el rastro en sus registros.

## 3. Configuración de las dos instancias

El compose `infra/docker-compose.4.4.yml` define `api-1` y `api-2` a partir de la misma imagen `is803-api:4.4`. El fragmento siguiente muestra la configuración relevante, sin credenciales.

```yaml
services:
  api-1:
    image: is803-api:4.4
    environment:
      APP_ENV: production
      APP_DEBUG: "false"
      APP_KEY: <APP_KEY>
      DB_CONNECTION: pgsql
      DB_HOST: postgres
      DB_PORT: "5432"
      DB_DATABASE: <POSTGRES_DB>
      DB_USERNAME: <POSTGRES_USER>
      DB_PASSWORD: <POSTGRES_PASSWORD>
      LOG_CHANNEL: stderr
      INSTANCE_ID: api-1
    ports:
      - "8001:8000"
    networks:
      - interna
      - edge

  api-2:
    image: is803-api:4.4
    environment:
      APP_ENV: production
      APP_DEBUG: "false"
      APP_KEY: <APP_KEY>
      DB_CONNECTION: pgsql
      DB_HOST: postgres
      DB_PORT: "5432"
      DB_DATABASE: <POSTGRES_DB>
      DB_USERNAME: <POSTGRES_USER>
      DB_PASSWORD: <POSTGRES_PASSWORD>
      LOG_CHANNEL: stderr
      INSTANCE_ID: api-2
    ports:
      - "8002:8000"
    networks:
      - interna
      - edge
```

Los valores reales de `<APP_KEY>` y `<POSTGRES_PASSWORD>` viven en `infra/.env`, que está ignorado por Git. No se copian a la imagen, al compose ni a esta documentación.

### 3.1 Decisión sobre `INSTANCE_ID`

`config/app.php` agrega `'instance_id' => env('INSTANCE_ID')`. El controlador de `/api/health` solo incluye el campo cuando la variable tiene un valor no vacío.

| Situación | Cuerpo de `/api/health` |
|---|---|
| `INSTANCE_ID` no definido | `{"status":"ok"}` |
| `INSTANCE_ID=api-1` | `{"status":"ok","instance_id":"api-1"}` |
| `INSTANCE_ID=api-2` | `{"status":"ok","instance_id":"api-2"}` |

La decisión mantiene la compatibilidad con la respuesta base de la práctica 4.1. El campo es opcional a propósito. Así la ruta sigue siendo la misma para una instancia aislada y el balanceo puede distinguir las dos instancias cuando la variable está definida. La comprobación sin `INSTANCE_ID` se hizo con un contenedor temporal y devolvió exactamente `{"status":"ok"}`.

## 4. Configuración de NGINX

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
- `proxy_next_upstream_tries 2` limita el reintento a una segunda instancia.
- `proxy_connect_timeout 5s` y `proxy_read_timeout 30s` acotan la espera. `proxy_next_upstream_timeout 10s` acota el tiempo total dedicado a reintentos.
- `X-Correlation-ID` se reenvía sin cambios. El `map` del log prefiere el ID que Laravel devolvió en la respuesta y usa el de la solicitud cuando NGINX genera un error sin pasar por la API, como el `502`.

La configuración se validó con `nginx -t` y se recargó con `nginx -s reload`. Ambas operaciones terminaron sin errores.

### 4.1 Decisión de topología

El proxy corre dentro de un contenedor. Para NGINX, `localhost` es el propio contenedor, no el equipo anfitrión. Por eso el upstream no usa `localhost:8001` ni `127.0.0.1:8001`.

Se eligió `host.docker.internal` con esta entrada en el servicio `proxy`:

```yaml
extra_hosts:
  - "host.docker.internal:host-gateway"
```

En Linux, `host.docker.internal` no existe por defecto; `host-gateway` lo resuelve a la puerta de enlace del anfitrión. En la ejecución documentada, NGINX registró los upstream como `172.17.0.1:8001` y `172.17.0.1:8002`, que es la puerta de enlace de Docker, no la IP interna de las instancias.

Ventajas:

- El upstream usa exactamente los puertos publicados `8001` y `8002`.
- Las instancias se pueden probar de forma directa desde el anfitrión, sin pasar por el proxy.
- La configuración es explícita y no depende de que NGINX comparta una red con las instancias.

Costos y límites:

- Hay un salto adicional por la puerta de enlace y el NAT del anfitrión.
- El puerto publicado queda accesible desde el anfitrión y desde cualquier contenedor que pueda alcanzar esa puerta. En un entorno real conviene restringirlo con firewall o usar una red de servicio.
- Depende de `extra_hosts`; si se ejecuta en otro entorno sin esa entrada, el nombre no resuelve.

La alternativa sería poner el proxy y las instancias en la misma red de Compose y usar `api-1:8000` y `api-2:8000`. Es más directa y evita el NAT, pero entonces el upstream no usaría los puertos `8001` y `8002` y las pruebas directas a esos puertos quedarían separadas del camino real. Para el laboratorio se prefirió la primera opción porque hace visible el requisito de los dos puertos y permite comprobar cada instancia por separado.

**Detalle de la red interna.** `is803-4-3_interna` tiene `internal: true`. Cuando las instancias se dejaron solo en esa red, Docker creó la configuración de puertos pero no la aplicó: `NetworkSettings.Ports` quedó vacío y `8001`/`8002` no respondían. La conexión a `edge` es la que habilita la publicación. Por eso las instancias están en `interna` para PostgreSQL y en `edge` para los puertos; el proxy está solo en `edge`. PostgreSQL sigue sin estar publicado.

## 5. Parte 1: salud, readiness y correlación

### 5.1 Contratos de las sondas

| Ruta | Comprobación | Respuesta correcta | Respuesta de fallo |
|---|---|---|---|
| `GET /api/health` | El proceso HTTP responde | `200 {"status":"ok"}` | `503` o timeout si el proceso no responde |
| `GET /api/ready` | `DB::select('SELECT 1')` | `200 {"ready":true}` | `503 {"ready":false}` |

`/api/health` no consulta PostgreSQL ni ninguna otra dependencia. `/api/ready` sí consulta la base y devuelve `503` cuando la conexión falla. La respuesta de error no incluye mensaje de excepción, nombre de host, usuario, contraseña, base de datos ni ruta interna.

La diferencia es intencional:

- `health` equivale a una sonda de liveness. Responde si el proceso está vivo.
- `ready` equivale a una sonda de readiness. Responde si la instancia puede atender operaciones que dependen de la base.

Una instancia puede estar viva y no estar lista. Ese fue el estado observado al detener PostgreSQL.

### 5.2 Correlación de registros

El middleware `App\Http\Middleware\CorrelationId` se registra en el grupo `api` y hace cuatro cosas:

1. Lee la cabecera `X-Correlation-ID` de la solicitud.
2. Elimina saltos de línea y limita el valor a 128 caracteres.
3. Si la cabecera no viene o queda vacía, genera un UUID.
4. Guarda el valor en los atributos de la solicitud, lo agrega al contexto del log y lo devuelve en la cabecera de la respuesta.

El identificador queda disponible para cualquier registro emitido durante la solicitud mediante `Log::withContext`. NGINX reenvía la cabecera sin modificarla y el backend devuelve la misma que recibió, o la generada cuando el cliente no envió ninguna.

Cada operación de las sondas deja una línea con estos campos:

```json
{
  "correlation_id": "f3-r-down-1",
  "timestamp": "2026-12-06T16:19:39+00:00",
  "route": "/api/ready",
  "result": "not_ready",
  "http_status": 503,
  "instance_id": "api-2",
  "exception_class": "Illuminate\\Database\\QueryException"
}
```

`exception_class` solo aparece cuando hay una excepción. Los registros de `503` se emiten con nivel `ERROR`; los de `200`, con nivel `INFO`. No se registran el mensaje completo de la excepción, la consulta SQL, el host, el usuario, la contraseña, la base ni el stack. En `/api/ready` la excepción se captura dentro del controlador, así que Laravel no vuelca el error completo por su cuenta.

### 5.3 Experimento con la base arriba, detenida y restaurada

Se hicieron tres llamadas a `/api/health` y tres a `/api/ready` en cada estado, todas por el proxy y con un identificador enviado por el cliente. Las llamadas con la base arriba y detenida fueron a las `16:19:39 UTC`; las posteriores a la restauración, a las `16:19:46 UTC`.

| Estado | Sonda | HTTP | Tiempo (s) | Instancias que respondieron, en orden | Resultado |
|---|---|---:|---:|---|---|
| Base arriba | `/api/health` | 200 | 0.006–0.011 | api-1, api-1, api-2 | `ok` |
| Base arriba | `/api/ready` | 200 | 0.015–0.027 | api-2, api-1, api-2 | `ready` |
| Base detenida | `/api/health` | 200 | 0.006–0.008 | api-1, api-2, api-1 | `ok` |
| Base detenida | `/api/ready` | 503 | 0.107–0.276 | api-2, api-1, api-2 | `not_ready` + `QueryException` |
| Base restaurada | `/api/health` | 200 | 0.006–0.007 | api-1, api-2, api-1 | `ok` |
| Base restaurada | `/api/ready` | 200 | 0.015–0.017 | api-2, api-1, api-2 | `ready` |

Las cifras exigidas quedan así:

- `/api/ready` con la base arriba: `200`, tiempos entre `0.015` y `0.027 s`.
- `/api/ready` con la base detenida: `503`, tiempos entre `0.107` y `0.276 s`.

El detalle de las 18 llamadas, con cada `time_total`, está en [`EVIDENCIAS_PRUEBAS_MANUALES.md`](EVIDENCIAS_PRUEBAS_MANUALES.md).

**Lectura de los resultados:**

- `health` se mantuvo en `200` en los tres estados. El proceso HTTP seguía vivo aunque PostgreSQL estuviera detenido.
- `ready` pasó de `200` a `503` al detener PostgreSQL y volvió a `200` al restaurarlo.
- Los tiempos de `ready` con la base detenida fueron mayores que con la base arriba, porque la conexión falla después de intentar resolver y conectar. No son un benchmark: incluyen proxy, red y la primera conexión de cada solicitud.
- La primera llamada a `ready` con la base detenida tardó `0.276035 s`; las siguientes, alrededor de `0.108 s`. La diferencia es coherente con el intento inicial de conexión y el posterior rechazo rápido.
- No se observó ningún detalle de la base en los cuerpos de error ni en los registros.

### 5.4 Alertas y acciones por estado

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

### 5.5 Límites de `SELECT 1`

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

## 6. Parte 2: balanceo, caída y recuperación

### 6.1 Balanceo entre las dos instancias

Se hicieron diez solicitudes a `http://localhost:18080/api/health` con identificadores `f4-lb-1` a `f4-lb-10`. Todas respondieron `200`.

| Instancia | Solicitudes | Códigos |
|---|---:|---|
| `api-1` | 6 | `200` |
| `api-2` | 4 | `200` |

El reparto fue de seis solicitudes a `api-1` y cuatro a `api-2`. La secuencia no fue una alternancia estricta: las tres primeras fueron a `api-1` y luego el reparto se estabilizó.

El contador del round-robin de NGINX es por proceso trabajador, no un contador único compartido entre todos. NGINX arranca varios workers y el sistema operativo reparte las conexiones entre ellos. Cada worker lleva su propia secuencia. Con `curl` se abre una conexión nueva por solicitud, así que cada una puede caer en un worker distinto. El resultado global puede desviarse de la alternancia, aunque tiende a repartirse de forma pareja con muchas solicitudes.

Para diez solicitudes no se debe concluir que el balanceo esté mal. La prueba correcta es estadística: muchas solicitudes y conteo por instancia. Si se necesita afinidad de sesión, se puede usar `ip_hash`; si se busca repartir por carga, `least_conn`; si se quiere forzar una secuencia estricta para una demostración, se puede reducir a un worker, aunque no es una configuración recomendada para producción.

### 6.2 Caída y recuperación

Se detuvo `api-1` y se hicieron cinco solicitudes. Luego se restauró y se repitieron diez. Finalmente se detuvieron las dos para observar el límite.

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

Al restaurar `api-1`, no volvió a recibir tráfico de inmediato. `fail_timeout=5s` la mantiene fuera durante ese periodo y luego NGINX la prueba de nuevo. Pasados diez segundos, el reparto volvió a incluirla. La primera respuesta de `api-1` fue más lenta, `0.174598 s`, porque el proceso estaba arrancando y atendiendo su primera solicitud.

Con las dos instancias detenidas, NGINX devolvió `502 Bad Gateway` en `0.000744 s`, sin cuerpo JSON de la API. No hay reintento posible contra un upstream sano. Ese `502` es generado por NGINX, no por Laravel, y su log conserva el `X-Correlation-ID` de la solicitud:

```text
... "GET /api/health HTTP/1.1" 502 157 ... correlation_id=f4-502 upstream=172.17.0.1:8002, 172.17.0.1:8001
```

### 6.3 `502` frente a `504`

La diferencia depende de cómo falle el upstream.

- `502 Bad Gateway` aparece cuando la conexión se rechaza o el upstream responde algo inválido. En esta prueba, al detener el contenedor los puertos quedaron cerrados y el anfitrión rechazó la conexión con RST; NGINX respondió `502` casi de inmediato.
- `504 Gateway Timeout` aparece cuando la conexión se establece o los paquetes se descartan, pero el upstream no responde dentro de `proxy_read_timeout`. En la práctica 4.3, al detener el backend dentro de la red, el nombre seguía resolviendo y los paquetes se descartaban sin RST; NGINX agotó el timeout y respondió `504`.

Ambos son fallos de gateway, pero con causas distintas. El `502` de esta práctica no viene de Laravel y no tiene cuerpo JSON de la API. El `504` indica que el upstream no contestó a tiempo.

### 6.4 Timeouts, reintentos y riesgo de duplicar un `POST`

Los timeouts definen cuánto puede esperar el cliente y cuánto puede tardar NGINX en declarar una falla.

- `proxy_connect_timeout 5s` cubre el establecimiento de la conexión. Si la instancia rechaza la conexión, la falla es inmediata; si los paquetes se descartan, puede agotarse el tiempo.
- `proxy_read_timeout 30s` cubre la espera de la respuesta. Una operación lenta puede terminar en `504`.
- `proxy_next_upstream_timeout 10s` limita el tiempo total de los reintentos.
- `proxy_next_upstream_tries 2` permite como máximo una segunda instancia.

El riesgo de duplicar un `POST` aparece cuando un reintento se hace después de que la primera instancia recibió y ejecutó la operación, pero antes de que el cliente reciba la respuesta. Por defecto, NGINX no reintenta métodos no idempotentes como `POST`, `PATCH` o `LOCK` si la solicitud ya se envió al upstream. La opción `non_idempotent` permite ese comportamiento y no está habilitada en esta configuración. Un fallo en la etapa de conexión, antes de enviar el cuerpo, sí puede reintentarse sin ejecutar dos veces la operación.

Aun así, el riesgo existe en otros niveles:

- Si se habilita `non_idempotent`, un `POST` puede ejecutarse dos veces.
- Si el cliente reintenta por su cuenta tras un timeout, también puede duplicar.
- Si se agregan `http_502` o `http_503` a `proxy_next_upstream`, NGINX podría reintentar respuestas de error de la aplicación y duplicar efectos.

Para operaciones críticas conviene usar claves de idempotencia, deduplicación en la base o una cola de salida. También se puede limitar el reintento a `GET` y `HEAD`, o desactivarlo para escrituras. El reintento automático es valioso para lecturas y para fallos de conexión, pero no es una solución universal para escrituras.

### 6.5 Correlación a través del proxy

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

En el `502` generado por NGINX no hay respuesta de Laravel, pero el log conserva el ID de la solicitud. Así, un mismo identificador permite reconstruir el recorrido en el proxy y en la instancia que atendió, y también identificar los casos en los que NGINX respondió sin llegar a la API.

## 7. Validación

| Comprobación | Resultado |
|---|---|
| `docker compose -f infra/docker-compose.4.4.yml --env-file infra/.env config --quiet` | Sin errores |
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
| Balanceo con dos instancias | 10 solicitudes, 10 respuestas `200`, 6 en `api-1` y 4 en `api-2` |
| Failover con una instancia detenida | 5 solicitudes, 5 respuestas `200`, atendidas por la instancia viva |
| Recuperación | El reparto vuelve a incluir la instancia restaurada; primera respuesta en `0.174598 s` |
| Ambas instancias detenidas | `502` de NGINX, sin cuerpo de la API, con el `correlation_id` en el log |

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

## 9. Límites y advertencias

- **Entorno de laboratorio.** Las instancias usan `php artisan serve`, que no es un servidor de producción. No hay PHP-FPM, HTTPS, límites de conexión ni ajustes de rendimiento.
- **Sesiones y caché locales.** `SESSION_DRIVER=file` y `CACHE_STORE=file` significan que cada instancia tiene sus propios archivos. Las rutas de las sondas no usan sesión ni caché, pero una aplicación real con estado necesitaría un almacén compartido, por ejemplo Redis o la base, para que el balanceo no rompa la sesión.
- **Un solo PostgreSQL.** La base es un punto único de fallo. El balanceo de la API no protege contra su caída; para eso harían falta réplicas, respaldo y una estrategia de recuperación.
- **Sin métricas ni trazas.** La observabilidad se limita a logs en la salida estándar. No se integró Prometheus, OpenTelemetry ni un agregador de logs. El ID de correlación es el mecanismo principal de seguimiento.
- **Sin comprobaciones activas de NGINX.** `max_fails` y `fail_timeout` son pasivos: NGINX descubre la falla cuando intenta usar la instancia. No hay un health check activo de NGINX OSS en esta configuración.
- **Tiempos indicativos.** Los `time_total` incluyen el proxy, la red y el arranque en frío. No son una medición de latencia de la base ni un benchmark.
- **`SELECT 1` es una sonda mínima.** No garantiza esquema, permisos de tablas, latencia ni consistencia. La sección 5.5 detalla sus límites.
- **El failover no es instantáneo.** Hay una ventana de `fail_timeout` y una primera solicitud que puede pagar el reintento o el arranque de la instancia restaurada.
- **Un `POST` puede duplicarse en otros niveles.** La configuración actual no habilita `non_idempotent`, pero el cliente, un proxy externo o un cambio futuro podrían reintentar una escritura. Las claves de idempotencia siguen siendo necesarias para operaciones críticas.
- **Los logs no son inmutables.** Se escriben en la salida estándar del contenedor y dependen de la retención de Docker. En producción se enviarían a un colector central.

## 10. Dificultades encontradas

- **El `8080` del anfitrión estaba ocupado.** Se publicó el proxy en `18080` y se mantuvo el puerto interno. El compose permite cambiarlo con `PROXY_PORT`.
- **`localhost` dentro del contenedor no es el anfitrión.** Fue necesario usar `host.docker.internal` y `extra_hosts: host-gateway` para que NGINX alcanzara los puertos publicados.
- **La red interna no publica puertos.** Al dejar las instancias solo en `is803-4-3_interna`, los puertos `8001` y `8002` no respondían aunque el compose declarara el mapeo. Se agregó `edge` y se verificó con `docker inspect` que `NetworkSettings.Ports` quedara poblado.
- **El round-robin no es una alternancia global.** La prueba mostró seis solicitudes a una instancia y cuatro a la otra. Se explicó por los contadores por worker y se ajustó la interpretación de la prueba.
- **El primer reintento no es visible para el cliente.** La solicitud que encontró `api-1` caída recibió `200`, pero el log de NGINX mostró el `Connection refused` y el reintento. Sin revisar el log, el fallo habría pasado desapercibido.
- **La recuperación no es instantánea.** Después de restaurar `api-1`, `fail_timeout=5s` la mantuvo fuera un tiempo. Hubo que esperar y repetir las solicitudes para verla de nuevo en el reparto.
- **La imagen no incluye dependencias de desarrollo.** `php artisan test` se ejecutó en el anfitrión, no dentro del contenedor, porque la imagen se construye con `--no-dev`.
- **Los logs del proxy necesitaban el ID generado.** Con `$http_x_correlation_id` solo se veía el ID enviado por el cliente. Se agregó un `map` que prefiere `$sent_http_x_correlation_id`, de modo que también se registra el UUID generado por Laravel.
- **El `502` y el `504` tienen causas distintas.** El rechazo activo de la conexión produce `502`; la falta de respuesta dentro del timeout produce `504`. La diferencia se documentó para no atribuir ambos al mismo problema.

## 11. Contribución individual

La práctica fue realizada de forma individual por **Bryan Arteaga**. El trabajo incluyó el diseño de las sondas, el middleware de correlación, el esquema de logs, la configuración de las dos instancias, el upstream de NGINX, la validación de la topología, la ejecución de las comprobaciones manuales y la documentación de resultados.

El repositorio quedó en la rama `practica-4-4`. La documentación no contiene contraseñas, `<APP_KEY>`, tokens ni el contenido de `infra/.env`.
