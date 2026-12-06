# Práctica 4.3 — Gestión de configuraciones y aprovisionamiento de entornos

- **Asignatura:** IS-803
- **Grupo de la guía:** 05
- **Tema:** 4.3 Gestión de configuraciones y aprovisionamiento de entornos
- **Modalidad:** individual
- **Estudiante:** Bryan Arteaga
- **Repositorio:** `Backend-api`
- **Rama:** `practica-infra-proxy`

> **Práctica vigente (4.4).** Este documento describe la práctica 4.3. La práctica 4.4, que integra las guías de los grupos 06 y 07, está en [`PRACTICA_4_4.md`](PRACTICA_4_4.md), con el informe breve en [`INFORME_4_4.md`](INFORME_4_4.md) y las evidencias en [`EVIDENCIAS_4_4.md`](EVIDENCIAS_4_4.md).

## 1. Descripción

La práctica monta un entorno de cinco componentes con Docker Compose: un cliente, un proxy inverso NGINX, la API Laravel, PostgreSQL y un servidor de archivos. El proxy es el único servicio publicado al equipo anfitrión; el backend, la base de datos y los archivos quedan en una red interna de Compose y se resuelven por nombre de servicio.

El objetivo es demostrar tres cosas:

1. El backend responde a `GET /api/health` desde la red interna antes de configurar el proxy.
2. NGINX valida su configuración y publica `/api/health` como único punto de entrada.
3. El cliente puede usar el proxy, pero no acceder directamente al backend ni al puerto de PostgreSQL.

> **Puerto del proxy.** La guía pide el puerto `8080` en el anfitrión. En este equipo el `8080` estaba ocupado por un contenedor ajeno a la práctica, así que el proxy se publica en `18080` para no detenerlo. NGINX sigue escuchando en `8080` dentro del contenedor; solo cambia el puerto del anfitrión. Si `8080` está libre, basta con poner `PROXY_PORT=8080` en `infra/.env`.

## 2. Diagrama de la arquitectura

```mermaid
flowchart LR
    C["Cliente<br/>equipo anfitrión<br/>curl"]
    P["Proxy inverso NGINX<br/>servicio: proxy<br/>escucha 8080<br/>publicado: 18080"]
    B["Backend Laravel<br/>servicio: backend<br/>8000/tcp"]
    D[("PostgreSQL<br/>servicio: postgres<br/>5432/tcp")]
    F["Servidor de archivos<br/>servicio: archivos<br/>80/tcp"]

    C -->|"HTTP :18080"| P
    P -->|"proxy_pass /api/<br/>backend:8000"| B
    B -.->|"conexión PDO<br/>postgres:5432"| D
    P -.->|"red interna<br/>sin ruta publicada"| F

    subgraph RED_INTERNA["Red interna de Compose (internal: true)"]
        B
        D
        F
    end

    subgraph RED_EDGE["Red edge"]
        P
    end
```

**Ruta de una solicitud a `/api/health`:**

1. El cliente ejecuta `curl -i http://localhost:18080/api/health`.
2. Docker entrega la conexión al contenedor `proxy` en el puerto interno `8080`.
3. NGINX aplica `location /api/` y hace `proxy_pass http://backend:8000`.
4. El backend Laravel atiende la ruta y responde `{"status":"ok"}` con HTTP 200.
5. La respuesta vuelve por el proxy al cliente.

`/api/health` es una ruta estática y no consulta la base de datos. La conexión a PostgreSQL se comprobó aparte con `php artisan db:show`; las rutas que sí usen Eloquent seguirían el tramo `backend:8000 → postgres:5432`.

## 3. Componentes, nombres y puertos

Los valores de IP se obtuvieron con `docker inspect` sobre los contenedores reales del compose.

| Componente | Servicio / contenedor | Función | Red y nombre | IP real | Puerto interno | Puerto publicado |
|---|---|---|---|---|---|---|
| Cliente | equipo anfitrión | Ejecuta `curl` y las comprobaciones manuales | Fuera de Compose | `127.0.0.1` | — | — |
| Proxy inverso | `proxy` / `is803-4-3-proxy-1` | Único punto de entrada; reenvía `/api/` al backend | `is803-4-3_interna` y `is803-4-3_edge` | `172.19.0.5` y `172.20.0.2` | `8080/tcp` | `18080` |
| Backend | `backend` / `is803-4-3-backend-1` | API Laravel; atiende `/api/health` y las rutas de la aplicación | `is803-4-3_interna` como `backend` | `172.19.0.4` | `8000/tcp` | Ninguno |
| Base de datos | `postgres` / `is803-4-3-postgres-1` | PostgreSQL 16; datos de la aplicación | `is803-4-3_interna` como `postgres` | `172.19.0.3` | `5432/tcp` | Ninguno |
| Servidor de archivos | `archivos` / `is803-4-3-archivos-1` | NGINX que sirve un directorio de ejemplo | `is803-4-3_interna` como `archivos` | `172.19.0.2` | `80/tcp` | Ninguno |

La red `is803-4-3_interna` tiene `internal: true`. El proxy está conectado también a `is803-4-3_edge` para poder publicar el puerto y recibir tráfico del anfitrión. Los demás servicios no están en `edge`.

## 4. Configuración del proxy

Archivo: `infra/nginx/proxy.conf`.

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

`proxy_pass http://backend:8000` usa el nombre del servicio y el puerto interno. El backend no necesita publicar `8000` al anfitrión: el puerto queda expuesto solo dentro de la red de Compose. El `EXPOSE 8000` del Dockerfile documenta el puerto interno, pero no crea un mapeo al anfitrión.

## 5. Variables de entorno

La plantilla versionada es `infra/.env.example`, con valores ficticios. El archivo real `infra/.env` está ignorado por Git y no se incluye en la entrega.

| Variable | Valor de ejemplo / uso |
|---|---|
| `APP_KEY` | `<APP_KEY>`; se genera localmente y no se documenta. |
| `PROXY_PORT` | `18080`; puerto del anfitrión para el proxy. |
| `POSTGRES_DB` | `laravel` |
| `POSTGRES_USER` | `laravel` |
| `POSTGRES_PASSWORD` | `<POSTGRES_PASSWORD>`; se genera localmente y no se documenta. |
| `DB_CONNECTION` | `pgsql` |
| `DB_HOST` | `postgres` |
| `DB_PORT` | `5432` |
| `DB_DATABASE` | `${POSTGRES_DB}` |
| `DB_USERNAME` | `${POSTGRES_USER}` |
| `DB_PASSWORD` | `${POSTGRES_PASSWORD}` |
| `SESSION_DRIVER` | `file` |
| `CACHE_STORE` | `file` |
| `LOG_CHANNEL` | `stderr` |

`APP_KEY`, `POSTGRES_PASSWORD` y las credenciales reales viven solo en `infra/.env`. El compose las inyecta en el backend y en PostgreSQL; no se copian a la imagen.

## 6. Cómo levantar el entorno

Requisitos: Docker con Compose v2, conexión para construir la imagen y el puerto `18080` libre.

```bash
cd "$(git rev-parse --show-toplevel)"

# 1. Crear el archivo local de variables.
cp infra/.env.example infra/.env

# 2. Generar los valores reales y escribirlos en infra/.env con un editor.
#    No imprimir ni versionar esos valores.
#    APP_KEY: una clave base64 de 32 bytes aleatorios.
#    POSTGRES_PASSWORD: una contraseña aleatoria.

# 3. Comprobar que el compose es válido.
docker compose -f infra/docker-compose.yml config --quiet

# 4. Construir el backend y levantar los cinco componentes.
docker compose -f infra/docker-compose.yml up -d --build

# 5. Ver el estado y los puertos publicados.
docker compose -f infra/docker-compose.yml ps
```

El compose construye el backend con el `Dockerfile` de la raíz del repositorio y lo etiqueta como `is803-api:4.3`. El volumen `is803-4-3_postgres_data` conserva los datos de PostgreSQL entre reinicios.

Para detener el entorno sin borrar el volumen:

```bash
docker compose -f infra/docker-compose.yml down
```

Para borrar también los datos de PostgreSQL:

```bash
docker compose -f infra/docker-compose.yml down -v
```

## 7. Comprobaciones manuales

Todas las comprobaciones se hacen con Docker, NGINX y `curl`. Los comandos y las salidas completas están en `docs/EVIDENCIAS_PRUEBAS_MANUALES.md`.

### 7.1 Backend desde la red interna

Antes de configurar el proxy se comprobó que el backend responde desde otro contenedor de la misma red:

```bash
docker compose -f infra/docker-compose.yml exec archivos \
  wget -qO- http://backend:8000/api/health
```

Resultado: `{"status":"ok"}`.

También se comprobó la conexión a PostgreSQL desde el backend:

```bash
docker compose -f infra/docker-compose.yml exec backend php artisan db:show
```

La salida confirmó PostgreSQL 16, base `laravel`, host `postgres`, puerto `5432`.

### 7.2 Validación de NGINX

```bash
docker compose -f infra/docker-compose.yml exec proxy nginx -t
```

Resultado: `syntax is ok` y `test is successful`.

### 7.3 Recarga y acceso por el proxy

```bash
docker compose -f infra/docker-compose.yml exec proxy nginx -s reload
curl -i http://localhost:18080/api/health
```

Resultado: `HTTP/1.1 200 OK` y cuerpo `{"status":"ok"}`.

### 7.4 Acceso permitido y accesos restringidos

```bash
# Permitido: el proxy entrega la API.
curl -i http://localhost:18080/api/health

# Restringido: el backend no está publicado en 8000.
curl -i --connect-timeout 3 http://127.0.0.1:8000/api/health

# Restringido: PostgreSQL no está publicado ni conectado a la red edge.
docker run --rm --network is803-4-3_edge \
  curlimages/curl:8.10.1 -v --connect-timeout 3 \
  telnet://postgres:5432

# Puertos publicados por el compose.
docker compose -f infra/docker-compose.yml ps
```

La consulta directa a `127.0.0.1:8000` falla con código 7. La consulta a `postgres:5432` desde el cliente en `edge` falla con código 6 porque el nombre no resuelve en esa red; contra la IP interna falla con código 28 por timeout, ya que no hay ruta entre `edge` e `interna`. El `docker compose ps` muestra que solo el proxy tiene un mapeo de puertos.

### 7.5 Caso de fallo controlado

```bash
docker compose -f infra/docker-compose.yml stop backend
curl -i http://localhost:18080/api/health

docker compose -f infra/docker-compose.yml start backend
sleep 3
curl -i http://localhost:18080/api/health
```

Con el backend detenido, NGINX respondió `HTTP/1.1 504 Gateway Time-out`. Al levantarlo de nuevo, la respuesta volvió a `HTTP/1.1 200 OK` con `{"status":"ok"}`.

## 8. Decisiones técnicas

- **Solo el proxy se publica.** Es el único punto de entrada y reduce la superficie expuesta. Backend, PostgreSQL y archivos quedan en la red interna.
- **Dos redes.** `interna` aísla los servicios de datos; `edge` permite que el proxy reciba tráfico del anfitrión. El proxy es el único servicio conectado a ambas.
- **Cliente en el anfitrión.** Es la forma más clara de probar `localhost` y los puertos publicados. Para la prueba de PostgreSQL se usó un contenedor `curlimages/curl` en la red `edge`, de modo que la comprobación sale desde fuera de `interna`, que es la condición real del cliente, sin el falso positivo del PostgreSQL local del anfitrión en `127.0.0.1:5432`.
- **Backend reutilizado.** Se usa el `Dockerfile` de la práctica anterior, que ya instala `pdo_pgsql`, Composer y el servidor de laboratorio. No se duplicó una imagen distinta.
- **PostgreSQL con volumen.** `postgres_data` evita perder la base al recrear el contenedor. No se publica el puerto.
- **Servidor de archivos interno.** NGINX sirve `infra/files/` y se resuelve como `archivos:80`; no tiene puerto en el anfitrión.
- **Puerto del proxy.** Se mantiene `listen 8080` dentro del contenedor y se publica en `18080` por el conflicto del entorno. Es el único cambio respecto al puerto pedido y está aislado en `PROXY_PORT`.
- **Health estático.** `/api/health` no depende de PostgreSQL para responder; esto permite distinguir la disponibilidad del proceso HTTP de la disponibilidad de la base. La conexión a la base se verificó con `db:show`.
- **504 en vez de 502.** Al detener el backend, NGINX devolvió `504 Gateway Time-out` y no `502 Bad Gateway`. El 502 corresponde a un rechazo activo del upstream (RST) o a una respuesta inválida; el 504, a que el upstream no responde dentro de `proxy_connect_timeout`. Al detener el contenedor, el nombre `backend` seguía resolviendo a su IP y los paquetes se descartaban sin RST, así que NGINX agotó los 5 s de `proxy_connect_timeout` y devolvió 504. Ambos son fallos de gateway y demuestran la misma dependencia del backend.

## 9. Dependencia crítica

La dependencia crítica de `/api/` es el **backend**. Si el contenedor `backend` se detiene, el proxy sigue en ejecución pero no puede completar la petición: en la prueba se observó `504 Gateway Time-out`. Al reiniciar el backend, el servicio volvió a responder sin reiniciar el proxy.

PostgreSQL es una dependencia crítica para las rutas que usan la base de datos, pero no para `/api/health`, que es estático. Si PostgreSQL cae, el health puede seguir en 200 y las operaciones de datos fallarían. El servidor de archivos es independiente del backend y del proxy para la ruta `/api/`.

## 10. Dificultades encontradas

- El puerto `8080` del anfitrión estaba ocupado por un contenedor ajeno. Se resolvió publicando el proxy en `18080` sin detener ese contenedor; NGINX conserva `listen 8080` dentro de la red.
- El anfitrión tiene un PostgreSQL local escuchando en `127.0.0.1:5432`, ajeno a esta práctica, así que una prueba a `localhost:5432` daría un falso positivo. La restricción se comprobó desde la red `edge`: el nombre `postgres` no resuelve y la IP interna no responde, mientras el backend sí conecta por la red `interna`.
- El backend se construye con contexto en la raíz del repositorio; se añadió `infra/` a `.dockerignore` para no copiar el compose ni los archivos de ejemplo dentro de la imagen.
- NGINX resuelve `backend` al cargar la configuración. Detener y arrancar el mismo contenedor conserva la IP; si el contenedor se recrea, hay que recargar o reiniciar el proxy para que resuelva el nombre de nuevo.

## 11. Correspondencia con la guía y el enunciado

| Requisito | Dónde se cumple |
|---|---|
| Cinco componentes diferenciados | Diagrama y tabla de la sección 2 y 3. |
| Cliente documentado | Sección 3: equipo anfitrión con `curl`; cliente auxiliar para la prueba de red. |
| Proxy NGINX único publicado | Sección 3 y 4; `docker compose ps` en evidencias. |
| Backend Laravel en red interna | Sección 3 y 7.1; sin `ports` en el compose. |
| PostgreSQL en red interna | Secciones 3 y 7.1; `db:show` en evidencias. |
| Servidor de archivos en red interna | Sección 3; prueba desde `proxy` y `backend`. |
| Configuración del proxy | Sección 4; `infra/nginx/proxy.conf`. |
| Validación con `nginx -t` | Sección 7.2 y evidencias. |
| Recarga de NGINX | Sección 7.3 y evidencias. |
| `/api/health` por el proxy | Sección 7.3; HTTP 200 y cuerpo exacto. |
| Acceso permitido al backend | Sección 7.4; 200 por el proxy. |
| Puerto de PostgreSQL restringido | Sección 7.4; sin publicación, `postgres` no resuelve en `edge` y la IP interna no tiene ruta. |
| Backend no accesible directo | Sección 7.4; código 7 en `127.0.0.1:8000`. |
| Puertos publicados en `compose ps` | Sección 7.4 y evidencias. |
| Caso de fallo controlado | Sección 7.5 y evidencias. |
| Variables sin secretos | Sección 5; plantilla ficticia y `.env` ignorado. |
| Diagrama en Mermaid | Sección 2. |
| Dependencia crítica explicada | Sección 9. |
| Sin pruebas automatizadas ni scripts | Solo comandos manuales en la documentación. |

## 12. Contribución individual

La práctica fue realizada de forma individual por **Bryan Arteaga**. El trabajo incluyó el diseño de la arquitectura, la creación del compose y la configuración de NGINX, la construcción del backend, la ejecución de las comprobaciones manuales y la documentación de resultados.

El repositorio quedó en la rama `practica-infra-proxy`. La documentación no contiene contraseñas, `APP_KEY` ni el archivo `infra/.env`.
