# SV3 / BYW Secure - Gestor de Descargas Multi-Host

<p align="center">
  <img src="icon.svg" width="128" height="128" alt="SV3 Logo" />
</p>

<p align="center">
  <img src="https://img.shields.io/badge/PHP-7.4%20|%208.0%20|%208.1%20|%208.2%20|%208.3-blue.svg" alt="PHP Version" />
  <img src="https://img.shields.io/badge/Security-Defensive%20Hardened-green.svg" alt="Security" />
  <img src="https://img.shields.io/badge/Plugins-YouTube%20%7C%20MediaFire%20%7C%20Real--Debrid-orange.svg" alt="Plugins" />
  <img src="https://img.shields.io/badge/License-MIT-purple.svg" alt="License" />
</p>

---

## 📖 Descripción General

**SV3 / BYW Secure** es una plataforma moderna, ligera y autosuficiente para la extracción, generación y aceleración de enlaces directos de descarga. Integra una arquitectura defensiva en PHP sin dependencias pesadas de frameworks, almacenamiento desacoplado en formato JSON nativo y un panel interactivo con soporte de autenticación local y Telegram.

Esta versión oficial para repositorio incluye los 3 extractores principales de alta demanda:
1. **YouTube** (`plugins/youtube_com.php` y `plugins/youtu_be.php`): Extracción multiformato y enlaces directos con soporte de audio/video adaptativo.
2. **MediaFire** (`plugins/mediafire_com.php`): Soporte directo de descargas sin límites ni tiempos de espera.
3. **Real-Debrid** (`plugins/real-debrid_com.php`): Desrestricción de enlaces multihost a través de la API oficial de Real-Debrid usando Token Bearer.

---

## ⚡ Instalación Rápida por Terminal

El proyecto cuenta con un script interactivo para terminal que valida dependencias, crea las carpetas necesarias, establece los permisos de seguridad y ofrece la configuración automática de `.htaccess`.

```bash
# 1. Clonar el repositorio
git clone https://github.com/bywarmx/sv3.git
cd sv3

# 2. Dar permisos de ejecución al instalador
chmod +x install.sh

# 3. Ejecutar el instalador
./install.sh
```

### Opciones del Instalador

El script `install.sh` también puede ejecutarse con parámetros para despliegues desatendidos o automatizaciones con CI/CD:

```bash
# Modo interactivo (preguntará si deseas crear el .htaccess)
./install.sh

# Modo desatendido con generación automática de .htaccess
./install.sh --htaccess=yes -y

# Especificar usuario y grupo del servidor web (por ejemplo en servidores CentOS/RHEL con nginx)
sudo ./install.sh --user=nginx --group=nginx --htaccess=yes -y

# Ver todas las opciones
./install.sh --help
```

---

## 🔒 Permisos de Archivos y Carpetas (Especial Atención)

Para garantizar un funcionamiento óptimo y evitar vulnerabilidades, el sistema distingue entre directorios de **escritura** (almacenamiento de sesiones, cache y jobs) y código en **solo lectura**.

### Tabla de Permisos

| Directorio / Archivo | Propietario Recomendado | Permisos Numéricos | Simbólico | Propósito y Requisitos Especiales |
| :--- | :--- | :---: | :---: | :--- |
| `storage/` | `www-data:www-data` | `775` | `drwxrwxr-x` | **ESCRITURA OBLIGATORIA.** Almacena sesiones activas, logs de descarga, tokens de cookies y estado de jobs. |
| `storage/cache/` | `www-data:www-data` | `775` | `drwxrwxr-x` | Cache del manifiesto de plugins y acortadores de URLs. |
| `storage/jobs/` | `www-data:www-data` | `775` | `drwxrwxr-x` | Historial persistente de tareas de descarga. |
| `storage/logs/` | `www-data:www-data` | `775` | `drwxrwxr-x` | Registro de actividad y eventos de auditoría. |
| `storage/sessions/` | `www-data:www-data` | `775` | `drwxrwxr-x` | Almacenamiento seguro de sesiones PHP aisladas. |
| `config/account.php` | `www-data:www-data` | `664` | `-rw-rw-r--` | **ESCRITURA.** Necesario para guardar tokens de Real-Debrid u otras cuentas desde el panel web. |
| `config/config.php` | `root:root` o usuario | `644` | `-rw-r--r--` | Solo lectura. Configuración central de credenciales de acceso y opciones defensivas. |
| `plugins/` | `root:root` o usuario | `755` (dirs) / `644` (php) | `drwxr-xr-x` | Solo lectura para el servidor web. Protegido por `.htaccess` interno (`Require all denied`). |
| `src/` | `root:root` o usuario | `755` (dirs) / `644` (php) | `drwxr-xr-x` | Núcleo del sistema. Protegido por `.htaccess` interno (`Require all denied`). |
| `index.php` | `root:root` o usuario | `644` | `-rw-r--r--` | Archivo de entrada público para la aplicación. |

### Comandos de Permisos Manuales

Si prefieres aplicar los permisos manualmente mediante consola sin el instalador:

```bash
# Asignar usuario del servidor web a storage y cuentas
sudo chown -R www-data:www-data storage/
sudo find storage/ -type d -exec chmod 775 {} \;
sudo find storage/ -type f -exec chmod 664 {} \;

# Si permites guardar tokens desde la interfaz web:
if [ -f "config/account.php" ]; then
    sudo chown www-data:www-data config/account.php
    sudo chmod 664 config/account.php
fi

# El resto del código permanece en solo lectura
sudo find . -maxdepth 1 -name "*.php" -exec chmod 644 {} \;
sudo find plugins/ -type f -name "*.php" -exec chmod 644 {} \;
sudo find src/ -type f -name "*.php" -exec chmod 644 {} \;
```

---

## 🌐 Configuración del Servidor Web (.htaccess / Apache / Nginx)

### 1. Servidor Apache (`.htaccess`)
El instalador te permite elegir si deseas crear el `.htaccess`. El archivo predeterminado incluye soporte para reescritura de descargas y cabeceras de seguridad:

```apache
DirectoryIndex index.php
Options -Indexes

<IfModule mod_rewrite.c>
    RewriteEngine On

    # Servir archivos físicos existentes directamente (CSS, JS, imágenes)
    RewriteCond %{REQUEST_FILENAME} -f [OR]
    RewriteCond %{REQUEST_FILENAME} -d
    RewriteRule ^ - [L]

    # Enrutamiento de enlaces amigables: /dl/{hash}/{nombre} -> index.php?file={hash}&dl=1
    RewriteRule ^dl/([a-fA-F0-9]+)/.*$ index.php?file=$1&dl=1 [L,QSA]

    # Enrutador principal
    RewriteRule ^ index.php [L]
</IfModule>

<IfModule mod_headers.c>
    Header always set X-Frame-Options "SAMEORIGIN"
    Header always set X-Content-Type-Options "nosniff"
    Header always set Referrer-Policy "same-origin"
</IfModule>
```

> [!NOTE]
> Asegúrate de que el módulo `mod_rewrite` esté activo en Apache con `sudo a2enmod rewrite` y que tu VirtualHost tenga la directiva `AllowOverride All`.

### 2. Servidor Nginx
Si usas Nginx en lugar de `.htaccess`, agrega las siguientes directivas en tu archivo de configuración (`/etc/nginx/sites-available/...`):

```nginx
server {
    listen 80;
    server_name sv3.tudominio.com;
    root /var/www/html/sv3;
    index index.php index.html;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    # Enrutamiento para descargas directas amigables
    location ~ ^/dl/([a-fA-F0-9]+)/.*$ {
        rewrite ^/dl/([a-fA-F0-9]+)/.*$ /index.php?file=$1&dl=1 last;
    }

    # Protección estricta de carpetas internas
    location ~ ^/(config|src|plugins|storage)/ {
        deny all;
        return 404;
    }

    location ~ \.php$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/var/run/php/php8.3-fpm.sock;
    }
}
```

---

## 🔑 Credenciales y Configuración de Cuentas

### Acceso Inicial
- **Usuario:** `admin`
- **Contraseña:** `010286`

Puedes cambiar la contraseña generando un hash en PHP:
```bash
php -r "echo password_hash('TuNuevaContraseña', PASSWORD_DEFAULT), PHP_EOL;"
```
Y asignándolo en `config/config.php` dentro del arreglo `'users'`.

### Configuración de Real-Debrid
Copia la plantilla de cuentas:
```bash
cp config/account.example.php config/account.php
```
Edita `config/account.php` o ingrésalo desde el panel web en la pestaña **Admin -> Cuentas Premium**:
```php
<?php
return [
    'real-debrid.com' => 'bearer:TU_API_TOKEN_DE_REAL_DEBRID',
    'mediafire.com'   => '',
];
```

---

## 🧩 Arquitectura de Plugins

El sistema incluye el registro dinámico moderno en `src/plugins.php`:
- Detecta automáticamente los plugins compatibles ubicados en `plugins/`.
- Permite la lectura aislada de selectores, cabeceras HTTP y expresiones regulares.
- Almacena en cache (`storage/cache/plugins_manifest.json`) las firmas criptográficas para evitar procesamiento redundante en cada petición.

---

## 📄 Licencia

Este proyecto está distribuido bajo la licencia MIT.
