# Despliegue en Linux: systemd y Nginx

Ejemplo de operación para una aplicación OFW que ya integra el plugin. No instala ni configura servicios automáticamente. Todos los nombres de dominio, usuario, ruta y puerto son ilustrativos: sustituirlos por valores de la aplicación. Validar primero en staging. No ejecutar el servidor PHP como root ni el benchmark como servicio de producción.

## 1. Arquitectura y configuración

```text
Navegador (HTTPS / WSS)
         |
         v
Nginx :443 (TLS y proxy)
         |-- /ws --> 127.0.0.1:8080 (PHP CLI, servicio systemd)
         `-- REST --> aplicación HTTP / PHP-FPM
```

Los procesos CLI y FPM no comparten la memoria estática del plugin. Los cambios de datos y revocaciones originados en REST deben llegar al proceso WebSocket mediante una fuente externa diseñada por la aplicación; véase [external-events.md](external-events.md). No arrancar `OWebsocket::start()` dentro de una petición REST.

Fragmento de `plugins.websocket` en la configuración OFW:

```json
{
  "host": "localhost",
  "bind_address": "127.0.0.1",
  "port": 8080,
  "path": "/ws",
  "allowed_origins": ["https://app.example.test"],
  "allow_missing_origin": false,
  "handle_signals": true,
  "heartbeat_interval": 30,
  "heartbeat_timeout": 60,
  "debug": false
}
```

El endpoint público del ejemplo es `wss://api.example.test/ws`; el Origin autorizado es el de la página `https://app.example.test`. Si hay varias páginas clientes, enumerar sus orígenes exactos. El host interno del routing se fija a `localhost` y el proxy debe enviar ese Host. No cambiar el Origin recibido. Mantener las cuotas predeterminadas salvo necesidad comprobada; consultar [configuration.md](configuration.md).

Crear una tarea `StartServerTask` en `src/Task/` siguiendo el contrato de `OTask` de OFW, con el cuerpo de arranque descrito en [getting-started.md](getting-started.md), el validador real y sus acciones, y comprobar desde el directorio raíz de la aplicación que `php of` enumera `startServer`. El comando de ejemplo usa el punto de entrada `of` de OFW 9.12.1. En Plesk Linux verificar el binario CLI y módulos:

```bash
/opt/plesk/php/8.6/bin/php -v
/opt/plesk/php/8.6/bin/php -m | grep pcntl
```

Adaptar la ruta si PHP se instala de otro modo. Comprobar el arranque en primer plano como el usuario de la aplicación antes de crear el servicio. No usar alias de Bash, `nohup`, `&` ni un segundo supervisor dentro de systemd.

## 2. Servicio systemd

Ejemplo de `/etc/systemd/system/example-websocket.service`:

```ini
[Unit]
Description=Example OFW WebSocket server
After=network.target
StartLimitIntervalSec=60
StartLimitBurst=5

[Service]
Type=simple
User=example-app
WorkingDirectory=/srv/example-api
ExecStart=/opt/plesk/php/8.6/bin/php /srv/example-api/of startServer
Restart=on-failure
RestartSec=5s
KillSignal=SIGTERM
TimeoutStopSec=15s
StandardOutput=journal
StandardError=journal
NoNewPrivileges=true
UMask=0027

[Install]
WantedBy=multi-user.target
```

Usar el usuario real no privilegiado que puede leer el código y la configuración, acceder a los servicios requeridos y escribir exclusivamente donde la aplicación lo necesite. No aplicar permisos recursivos indiscriminados. Los secretos deben permanecer en archivos de configuración privados o en el mecanismo de secretos de la aplicación, no en `ExecStart`, mensajes de log o URLs. Si se necesitan variables de entorno, configurarlas explícitamente: un servicio no carga `.bashrc`. La unidad no presupone que una base de datos remota esté disponible al iniciarse: la aplicación debe gestionar errores de conexión. Añadir dependencias de servicio solo si corresponden al despliegue real.

El proceso principal es el PHP CLI. `Restart=on-failure` reinicia fallos, pero no una parada voluntaria exitosa; el plugin admite parada ordenada. Verificar que la tarea no oculta excepciones de arranque convirtiéndolas en salida exitosa. `TimeoutStopSec` limita el tiempo que systemd espera antes de forzar terminación; los callbacks síncronos pueden bloquear la parada y no se garantiza recepción de mensajes pendientes. No utilizar un watchdog de systemd sin implementar su protocolo.

Validar la unidad y arrancar sin activar todavía el arranque automático:

```bash
sudo systemd-analyze verify /etc/systemd/system/example-websocket.service
sudo systemctl daemon-reload
sudo systemctl start example-websocket.service
sudo systemctl status example-websocket.service
sudo journalctl -u example-websocket.service -n 100 --no-pager
ss -ltn | grep ':8080 '
```

Comprobar que solo escucha en `127.0.0.1:8080`. Si el puerto ya está ocupado, seleccionar otro libre y actualizar también el proxy. Una vez verificado el despliegue completo, habilitar el arranque automático:

```bash
sudo systemctl enable example-websocket.service
```

Para ver logs y gestionar el servicio:

```bash
sudo journalctl -u example-websocket.service -f
sudo systemctl restart example-websocket.service
sudo systemctl stop example-websocket.service
```

El reinicio interrumpe todas las conexiones y pierde las suscripciones en memoria; los clientes deben reconstruirlas y recuperar el estado mediante REST.

## 3. Nginx y TLS

En el virtual host HTTPS que ya dispone de certificado válido para `api.example.test`, añadir una ubicación exacta (no sustituir el resto del virtual host de la API):

```nginx
location = /ws {
    if ($scheme != https) { return 403; }
    proxy_pass http://127.0.0.1:8080;
    proxy_http_version 1.1;
    proxy_set_header Upgrade $http_upgrade;
    proxy_set_header Connection "upgrade";
    proxy_set_header Host localhost;
    proxy_set_header Origin $http_origin;
    proxy_connect_timeout 5s;
    proxy_read_timeout 120s;
    proxy_send_timeout 120s;
    proxy_buffering off;
    proxy_cache off;
}
```

La ruta exacta evita capturar las rutas REST. La comprobación de esquema impide hacer upgrade por HTTP si el mismo bloque también se aplica al virtual host sin TLS; presupone que Nginx termina TLS directamente. `proxy_pass` sin URI adicional conserva la ruta de petición. Las cabeceras Upgrade/Connection deben reenviarse explícitamente; la ubicación se reserva para WebSocket. En una instalación genérica que mezcla solicitudes HTTP y WebSocket en una ubicación, se puede usar un `map` en el contexto `http` para Connection; no introducir ese `map` dentro del bloque `server` de Plesk. El Host fijo debe coincidir con el routing interno, mientras que Origin es el valor original del navegador y no se debe falsear. El plugin no autentica por IP ni interpreta automáticamente cabeceras reenviadas como identidad del usuario.

`proxy_read_timeout` es el máximo de inactividad entre lecturas del upstream, no la duración total de la sesión. Los 120 segundos dejan margen sobre el intervalo y timeout de heartbeat del ejemplo; revisar este valor si se cambia la política o hay otros proxies/CDN. Si el heartbeat se desactiva, una conexión ociosa puede cerrarse por el proxy. Los timeouts no impiden que una consulta síncrona bloquee el event loop.

En Plesk Linux, utilizar **Sitios web y dominios → Configuración de Apache y nginx → Directivas adicionales de nginx** del dominio adecuado (la interfaz puede variar según idioma, permisos y versión). Añadir únicamente el bloque `location`, comprobar que no existe otro para la misma ruta y conservar la configuración TLS/REST gestionada por Plesk. No editar directamente los archivos generados ni desactivar Apache globalmente. Verificar que el endpoint solo se ofrece por HTTPS; HTTP debe rechazarse o redirigirse a HTTPS antes de llegar al upstream. Aplicar la configuración desde Plesk; si se administra Nginx manualmente, verificar primero `sudo nginx -t` y solo después recargar con `sudo systemctl reload nginx`. Si falla la validación, restaurar las directivas anteriores antes de recargar.

Referencias oficiales: [WebSocket proxying — Nginx](https://nginx.org/en/docs/http/websocket.html), [Ajustes de virtual hosts — Plesk](https://docs.plesk.com/en/administrator-documentation/website-management/web-servers/apache-and-nginx-webservers/adjusting-nginx-settings-for-virtual-hosts/).

## 4. Comprobación de extremo a extremo

Desde una página servida en el Origin autorizado, utilizar las herramientas de desarrollo del navegador para conectar al endpoint WSS y comprobar el HTTP 101, login con credencial de staging y una acción protegida real. No colocar tokens en URLs, consola ni ejemplos de producción. Desde un Origin no autorizado comprobar el rechazo 403. Verificar que el socket permanece abierto durante varios intervalos de heartbeat, que una revocación tiene el alcance previsto y que al reiniciar el servicio el cliente se reconecta con espera incremental y jitter, se autentica, reconstruye sus suscripciones y vuelve a sincronizar datos vía REST.

| Síntoma | Comprobaciones iniciales |
|---|---|
| 502/504 del proxy | Estado del servicio, puerto, permisos, logs y callbacks bloqueantes |
| 403 en handshake | Origin exacto y cabecera reenviada; no abrir wildcard como solución automática |
| 404/405 | Ruta, Host de routing, método y ubicación del proxy |
| 503 en upgrade | Cuotas de TCP/WebSocket o pendientes de primera validación; una saturación TCP puede cerrar antes de HTTP |
| Cierre al cabo de ~30 s | Primera validación no completada dentro del plazo configurado |
| Cierres en reposo | Ping/pong, event loop y timeouts de proxy/CDN |
| 1008/1009 | Límites de entrada y motivo de cierre, sin registrar payloads sensibles |
| `unauthorized` en JSON | Validador, identidad y credencial vigentes; no es un error de TLS |

No considerar un 101 prueba de autenticación. El cliente navegador puede no exponer el detalle del rechazo de handshake a JavaScript; utilizar herramientas de red y logs saneados. Un health check HTTP convencional no equivale a una prueba de upgrade; no exponer una acción de diagnóstico a todos los usuarios.

## 5. Operación, capacidad y mantenimiento

- Medir CPU y RSS del proceso PHP, descriptores, conexiones TCP/WS, pendientes de primera validación y canales con `getDiagnostics()` en un ámbito administrativo autorizado. La métrica es local al proceso. El log de aplicación y journald deben tener retención y cuotas adecuadas; el plugin no limita globalmente la frecuencia de logs ni el tamaño de las colas de salida.
- `systemctl show example-websocket.service -p MainPID -p LimitNOFILE -p MemoryCurrent` permite revisar los recursos de la unidad. Consultar `/proc/<PID>/limits` y el límite de Nginx antes de ampliar las cuotas. Los perfiles de 500 conexiones fueron pruebas locales con cuotas modificadas y `StreamSelectLoop`; no garantizan la capacidad de un despliegue real ni que aumentar `LimitNOFILE` elimine el límite de select(). Considerar también el coste de TLS y de cada socket en Nginx, base de datos y callbacks. No elevar límites globales sin medir.
- No ejecutar consultas repetidas en ausencia de necesidad. Los timers y fuentes externas son opcionales; empezar con intervalos largos configurados por la aplicación durante desarrollo. Un consumidor registrado se ejecuta aunque no existan jugadores, salvo lógica explícita de la aplicación. Evitar omitir eventos persistentes necesarios. No añadir GC periódico por defecto: las mediciones de [benchmarks.md](benchmarks.md) muestran memoria recuperable mediante GC; monitorizar tendencias y ajustar solo con evidencia.
- Desplegar código y dependencias de una revisión validada, con un `composer.lock` coherente de la aplicación. En producción `composer install --no-dev --optimize-autoloader` usa el lock preparado; no ejecutar `composer update` como parte de cada arranque. Reiniciar el proceso al cambiar código o configuración. No almacenar credenciales en registros de diagnóstico.
- Un único proceso por instancia conserva canales y asociaciones en memoria. Varias réplicas requieren una estrategia de distribución de eventos, autorización/revocación coordinada y recuperación de estado de aplicación; no existe un broker integrado. Un balanceador por sí solo no proporciona broadcast entre procesos ni entrega durable.

Para retirar el servicio, deshabilitar y detener (`sudo systemctl disable --now example-websocket.service`), retirar la ubicación Nginx por el mecanismo de configuración correspondiente y comprobar la API REST. Para migrar o revertir versiones, consultar [migration.md](migration.md). Estos ejemplos no han sido desplegados automáticamente en ningún servidor del usuario.
