# Plugins

Esta carpeta contiene los plugins legacy originales.

Los archivos `.php` de esta carpeta se conservan exactamente como estaban en `hosts/` del proyecto base. El sistema nuevo no hace `require` directo de estos archivos para listarlos; solo los escanea como texto para mostrar nombre, patron, llamadas cURL y usos de `cut_str`.

La ejecucion directa queda bloqueada por defecto porque estos plugins dependen del contexto antiguo (`$this`, `$url`, helpers legacy, salidas con `die`, proxies y cookies).

Para modernizar un plugin:

1. Usa el archivo original como referencia.
2. Crea una clase nueva que implemente `PluginInterface`.
3. Usa `BywHttpClient` para las peticiones HTTP.
4. Valida entradas antes de hacer peticiones externas.
5. Usa TLS verificado.
6. Registra errores sin guardar credenciales ni respuestas sensibles.

Para agregar un plugin legacy nuevo, puedes poner un `.php` en esta carpeta con el mismo estilo de los anteriores. El panel lo detectara por nombre de archivo y escaneara sus `curl_*` y `cut_str`.
