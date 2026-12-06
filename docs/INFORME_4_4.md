# Informe — Práctica 4.4 IS-803

- **Tema:** 4.4 Estabilidad operativa — monitoreo, observabilidad y resiliencia
- **Guías integradas:** Grupo 06 y Grupo 07
- **Modalidad:** individual
- **Estudiante:** Bryan Arteaga
- **Repositorio:** <https://github.com/BryanArteaga/Backend-api>
- **Rama:** `practica-4-4`
- **Documentación detallada:** [`PRACTICA_4_4.md`](PRACTICA_4_4.md)
- **Evidencias de comandos y salidas:** [`EVIDENCIAS_4_4.md`](EVIDENCIAS_4_4.md)

## 1. Problema y objetivo

Una API que responde no siempre está lista para atender tráfico. Si el proceso HTTP sigue vivo pero PostgreSQL no responde, un balanceador que solo mire el puerto seguirá enviando solicitudes a una instancia que no puede completar su trabajo. El objetivo fue separar la salud del proceso de la disponibilidad de la base, correlacionar los registros de una misma solicitud y comprobar que dos instancias detrás de NGINX mantienen el servicio cuando una falla.

## 2. Arquitectura

```mermaid
flowchart LR
    C["Cliente<br/>curl"] -->|":18080"| P["NGINX 4.4<br/>proxy"]
    P -->|"round robin<br/>:8001"| A1["api-1<br/>INSTANCE_ID=api-1"]
    P -->|"round robin<br/>:8002"| A2["api-2<br/>INSTANCE_ID=api-2"]
    A1 -.->|"SELECT 1"| DB[("PostgreSQL 4.3<br/>:5432")]
    A2 -.->|"SELECT 1"| DB
```

Las dos instancias usan la misma imagen Laravel. Se publican en `8001` y `8002` y comparten el PostgreSQL de la práctica 4.3 por la red interna. El proxy se publica en `18080` y alcanza las instancias por `host.docker.internal:8001` y `:8002`.

## 3. Implementación

- `GET /api/health` responde `200` mientras el proceso viva. Sin `INSTANCE_ID` devuelve exactamente `{"status":"ok"}`; con la variable agrega `instance_id`.
- `GET /api/ready` ejecuta `SELECT 1`. Responde `200 {"ready":true}` o `503 {"ready":false}` sin mensajes, hosts, usuarios ni credenciales.
- Un middleware lee o genera `X-Correlation-ID`, lo agrega al contexto del log y lo devuelve en la respuesta.
- Cada sonda registra `correlation_id`, instante, ruta, resultado, código HTTP e instancia. En `/api/ready` se agrega solo la clase de la excepción.
- NGINX reenvía la cabecera sin cambios y registra el ID junto con el upstream elegido, incluso cuando el ID lo generó Laravel.

## 4. Resultados de la parte 1

| Estado de PostgreSQL | `/api/health` | `/api/ready` | Acción asociada |
|---|---|---|---|
| Arriba | `200`, proceso vivo | `200 {"ready":true}` | Mantener tráfico |
| Detenido | `200`, proceso vivo | `503 {"ready":false}` | Sacar del balanceo, revisar la base, no reiniciar la API |
| Restaurado | `200`, proceso vivo | `200 {"ready":true}` | Cerrar la alerta y verificar varias veces |

Se hicieron tres llamadas por endpoint en cada estado. `health` se mantuvo en `200`; `ready` pasó de `200` a `503` y volvió a `200`. Los tiempos de `ready` con la base detenida estuvieron entre `0.107 s` y `0.276 s`, frente a `0.015–0.027 s` con la base arriba. Los logs de las dos instancias conservaron el mismo ID enviado por el cliente y la clase `Illuminate\Database\QueryException` en los `503`.

`SELECT 1` demuestra conectividad y credenciales, pero no esquema, permisos de tablas, latencia, bloqueos ni saturación. Es una sonda mínima de dependencia, no una validación completa de la aplicación.

## 5. Resultados de la parte 2

| Escenario | Instante (UTC) | HTTP | Instancia activa | Pérdida o degradación | Medida correctiva |
|---|---|---|---:|---|---|
| Dos instancias | 16:22:48 | 200 | api-1 y api-2 | Ninguna | Ninguna |
| `api-1` detenida, primera solicitud | 16:22:58 | 200 | api-2 | Un fallo de conexión interno, absorbido por el reintento | `max_fails=1` retira `api-1` durante `5 s` |
| `api-1` detenida, siguientes | 16:22:58 | 200 | api-2 | Capacidad reducida a la mitad | Mantener `api-2` y revisar `api-1` |
| `api-1` restaurada | 16:23:09 | 200 | api-1 y api-2 | Recuperación; primera respuesta a `api-1` en `0.175 s` | Esperar `fail_timeout` y verificar |
| Ambas detenidas | 16:23:19 | 502 | Ninguna | Caída total | Restaurar las instancias; el `502` lo genera NGINX |
| Ambas restauradas | 16:23:30 | 200 | api-1 | Recuperación | Verificar y observar los logs |

En la prueba de diez solicitudes, seis fueron a `api-1` y cuatro a `api-2`. La alternancia no fue exacta. El round-robin de NGINX lleva un contador por worker y el sistema operativo reparte las conexiones entre workers, así que la secuencia global puede desviarse. Con más solicitudes el reparto tiende a equilibrarse; para afinidad se usaría `ip_hash` y para carga `least_conn`.

## 6. Decisiones principales

- Separar `health` de `ready` para no reiniciar procesos sanos cuando falla la base.
- Mantener `/api/health` compatible con la práctica 4.1 y agregar `instance_id` solo cuando existe `INSTANCE_ID`.
- Reutilizar el PostgreSQL y el volumen de 4.3, sin crear una segunda base.
- Usar `host.docker.internal` para que NGINX alcance los puertos publicados `8001` y `8002` y se pueda probar cada instancia por separado.
- Conectar las instancias a `interna` y `edge`: la red interna es para la base y `edge` es necesaria para publicar los puertos, porque `interna` es `internal: true`.
- Limitar los reintentos con `proxy_next_upstream_tries 2` y no habilitar `non_idempotent`, para no duplicar escrituras.
- Publicar el proxy en `18080` porque el `8080` del anfitrión estaba ocupado por un contenedor ajeno.

## 7. Dificultades

- `localhost` dentro del contenedor de NGINX no es el anfitrión. Se resolvió con `extra_hosts: host.docker.internal:host-gateway`.
- Al dejar las instancias solo en la red interna, Docker no publicó los puertos. Se agregó `edge` y se verificó con `docker inspect`.
- La recuperación no es inmediata: `fail_timeout=5 s` mantiene la instancia fuera un tiempo después de restaurarla.
- La primera solicitud tras detener `api-1` recibió `200`, pero el log mostró `Connection refused` y el reintento. Sin revisar el log, el fallo pasaba desapercibido.
- El `502` y el `504` tienen causas distintas: el rechazo activo de la conexión produce `502`; la falta de respuesta dentro del timeout produce `504`.

## 8. Límites

El laboratorio usa `php artisan serve`, sesiones y caché en archivos por instancia, un solo PostgreSQL y logs en la salida estándar. No hay métricas, trazas, TLS ni réplicas. El balanceo no protege contra la caída de la base común. Los tiempos son indicativos y no un benchmark. La configuración de reintentos protege mejor las lecturas que las escrituras; para operaciones críticas siguen siendo necesarias las claves de idempotencia.

## 9. Contribución individual

La práctica fue realizada de forma individual por **Bryan Arteaga**. El trabajo incluyó las sondas, el middleware de correlación, el esquema de logs, las dos instancias, el upstream de NGINX, la validación de la topología, las pruebas manuales y la documentación. No se agregaron pruebas automatizadas ni scripts de prueba.

Las evidencias completas, con comandos y salidas reales, están en [`EVIDENCIAS_4_4.md`](EVIDENCIAS_4_4.md). No se incluyeron capturas de pantalla, PDF ni Word. Los secretos permanecen en `infra/.env`, ignorado por Git.
