# Política de Origin en el handshake WebSocket

Desde el bloque 4.1 (desarrollo de v1.1.0), configurar explícitamente los orígenes permitidos antes de arrancar una aplicación que use el plugin. El comportamiento predeterminado anterior era permisivo; ahora la lista vacía rechaza cualquier `Origin` y los clientes que no lo envían se rechazan salvo autorización explícita.

## Configuración

En el bloque `plugins.websocket` de `src/Config/Config.json`:

```json
{
  "plugins": {
    "websocket": {
      "host": "localhost",
      "bind_address": "127.0.0.1",
      "port": 8080,
      "path": "/ws",
      "allowed_origins": [
        "http://localhost:4200",
        "https://void.example.test",
        "https://admin.example.test"
      ],
      "allow_missing_origin": false
    }
  }
}
```

Los dominios `example.test` son ejemplos ficticios: sustituirlos por los de la aplicación. `allowed_origins` debe ser una lista de strings (por defecto `[]`); `allow_missing_origin` debe ser un booleano JSON (por defecto `false`). Una configuración inválida impide el arranque antes de asociar el loop o abrir el socket. Los cambios se aplican en el siguiente arranque.

Un origen es el esquema HTTP(S), el host y el puerto efectivo de la **página** que establece la conexión, no la URL `ws://` o `wss://` del WebSocket. No lleva ruta (ni siquiera `/` final), credenciales, query ni fragmento. Se normalizan mayúsculas de esquema/host, puertos por defecto (80/443) y la representación de IPv6. Los dominios internacionalizados se configuran en ASCII/punycode. Se admiten IPv4, IPv6 entre corchetes, localhost y nombres de host ASCII válidos; no se admiten puntos finales ni patrones de subdominio. Los subdominios y puertos diferentes deben autorizarse individualmente.

## Clientes especiales y compatibilidad

- `allowed_origins: ["*"]` permite cualquier origen HTTP(S) válido, sin permitir por ello un cliente sin cabecera. `*` solo se admite como única entrada de la lista. No se recomienda en producción.
- `allow_missing_origin: true` permite conexiones sin la cabecera `Origin`, por ejemplo clientes CLI o nativos. No acepta orígenes presentes pero vacíos, `null` (origen opaco), múltiples o inválidos.
- Ambas opciones juntas ofrecen un modo permisivo explícito para pruebas o migración, aunque se siguen rechazando cabeceras inválidas. No es un bypass de la autenticación.

La política solo opera sobre el `Origin` del request HTTP interpretado por Ratchet. No utiliza `Referer`, cookies ni cabeceras `X-Forwarded-*` como sustituto. La conexión rechazada devuelve HTTP 403 antes del upgrade; no se registra como WebSocket ni activa hooks de apertura o timers de heartbeat. El routing de host/path/GET sigue siendo independiente (ruta incorrecta: 404; método no permitido: 405).

## Proxy inverso y autenticación

Conservar la cabecera `Origin` original del cliente en el proxy. No sustituirla por un valor autorizado fijo. El `Host` que recibe Ratchet debe coincidir con `host` de la ruta según la configuración del proxy; el `Origin` puede pertenecer a un dominio diferente. Mantener el bind local `127.0.0.1` salvo necesidad explícita de otra interfaz, y terminar TLS en el proxy cuando corresponda.

El control de origen dificulta conexiones iniciadas desde páginas no autorizadas en navegadores. No sustituye a la validación del token, autorización de acciones o políticas de acceso: un cliente no navegador puede fabricar esa cabecera. Tampoco limita todavía el número de sockets TCP o el tiempo hasta completar el handshake, tareas previstas en el siguiente bloque. No se introducen CORS, cookies, acceso a BD ni trabajo periódico nuevo.
