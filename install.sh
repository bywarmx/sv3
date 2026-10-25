#!/usr/bin/env bash
# ==============================================================================
# BYW SECURE / SV3 - Instalador Automatizado por Terminal
# ==============================================================================
# Repositorio: https://github.com/bywarmx/sv3
# Soporte de Plugins: YouTube, MediaFire, Real-Debrid
# ==============================================================================

set -e

# Colores para salida de terminal
C_RESET='\033[0m'
C_RED='\033[0;31m'
C_GREEN='\033[0;32m'
C_YELLOW='\033[1;33m'
C_BLUE='\033[0;34m'
C_CYAN='\033[0;36m'
C_WHITE='\033[1;37m'
C_BG_BLUE='\033[44m'

# Directorio base del proyecto
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cd "$SCRIPT_DIR"

# Parámetros por defecto
FORCE_HTACCESS=""
WEB_USER=""
WEB_GROUP=""
NON_INTERACTIVE=false

# Procesar argumentos de terminal
while [[ "$#" -gt 0 ]]; do
    case $1 in
        --htaccess=yes|--htaccess=y) FORCE_HTACCESS="yes" ;;
        --htaccess=no|--htaccess=n) FORCE_HTACCESS="no" ;;
        --user=*) WEB_USER="${1#*=}" ;;
        --group=*) WEB_GROUP="${1#*=}" ;;
        -y|--yes|--non-interactive) NON_INTERACTIVE=true ;;
        -h|--help)
            echo "Uso: ./install.sh [OPCIONES]"
            echo ""
            echo "Opciones:"
            echo "  --htaccess=yes|no      Generar u omitir .htaccess sin preguntar"
            echo "  --user=USUARIO         Especificar usuario del servidor web (ej: www-data, nginx, apache)"
            echo "  --group=GRUPO          Especificar grupo del servidor web"
            echo "  -y, --non-interactive  Modo desatendido (usa valores recomendados por defecto)"
            echo "  -h, --help             Muestra esta ayuda"
            exit 0
            ;;
        *)
            echo "Opción desconocida: $1"
            echo "Usa ./install.sh --help para ver las opciones disponibles."
            exit 1
            ;;
    esac
    shift
done

# Banner de bienvenida
echo -e "${C_CYAN}"
echo "  ██████╗ ██╗   ██╗██╗    ██╗    ███████╗██╗   ██╗██████╗ "
echo "  ██╔══██╗╚██╗ ██╔╝██║    ██║    ██╔════╝██║   ██║╚════██╗"
echo "  ██████╔╝ ╚████╔╝ ██║ █╗ ██║    ███████╗██║   ██║ █████╔╝"
echo "  ██╔══██╗  ╚██╔╝  ██║███╗██║    ╚════██║╚██╗ ██╔╝ ╚═══██╗"
echo "  ██████╔╝   ██║   ╚███╔███╔╝    ███████║ ╚████╔╝ ██████╔╝"
echo "  ╚═════╝    ╚═╝    ╚══╝╚══╝     ╚══════╝  ╚═══╝  ╚═════╝ "
echo -e "${C_RESET}"
echo -e "${C_WHITE}Instalador y Configurador de Permisos del Servidor${C_RESET}"
echo -e "${C_YELLOW}Directorio destino:${C_RESET} ${SCRIPT_DIR}"
echo "------------------------------------------------------------------"

# ------------------------------------------------------------------------------
# 1. Comprobación de Requisitos del Sistema (PHP y Extensiones)
# ------------------------------------------------------------------------------
echo -e "\n${C_BLUE}[1/5] Verificando dependencias del sistema...${C_RESET}"

if ! command -v php >/dev/null 2>&1; then
    echo -e "${C_RED}❌ Error: PHP no está instalado o no se encuentra en el PATH.${C_RESET}"
    echo -e "Instala PHP 7.4 o superior con las extensiones requeridas:"
    echo -e "  Debian/Ubuntu: sudo apt update && sudo apt install -y php-cli php-curl php-mbstring"
    echo -e "  CentOS/RHEL:   sudo dnf install -y php-cli php-curl php-mbstring"
    exit 1
fi

PHP_VERSION=$(php -r 'echo PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION;')
echo -e "  ${C_GREEN}✔${C_RESET} PHP detectado: ${C_WHITE}v${PHP_VERSION}${C_RESET} ($(which php))"

# Validar extensiones críticas
MISSING_EXTS=()
for ext in curl json mbstring openssl; do
    if php -m | grep -iq "^${ext}$"; then
        echo -e "  ${C_GREEN}✔${C_RESET} Extensión PHP: ${ext}"
    else
        echo -e "  ${C_RED}✖${C_RESET} Extensión PHP faltante: ${ext}"
        MISSING_EXTS+=("$ext")
    fi
done

if [ ${#MISSING_EXTS[@]} -ne 0 ]; then
    echo -e "\n${C_YELLOW}⚠ Faltan extensiones de PHP necesarias: ${MISSING_EXTS[*]}${C_RESET}"
    echo -e "Por favor, instálalas usando el gestor de paquetes de tu sistema:"
    echo -e "  Debian/Ubuntu: sudo apt install -y $(for e in "${MISSING_EXTS[@]}"; do echo -n "php-$e "; done)"
    echo -e "  CentOS/RHEL:   sudo dnf install -y $(for e in "${MISSING_EXTS[@]}"; do echo -n "php-$e "; done)"
    
    if [ "$NON_INTERACTIVE" = false ]; then
        read -p "¿Deseas continuar a pesar de que falten extensiones? (s/N): " CONTINUE_ANYWAY
        if [[ ! "$CONTINUE_ANYWAY" =~ ^[sSyY]$ ]]; then
            echo -e "${C_RED}Instalación cancelada.${C_RESET}"
            exit 1
        fi
    fi
fi

# ------------------------------------------------------------------------------
# 2. Detección y Creación de la Estructura de Directorios
# ------------------------------------------------------------------------------
echo -e "\n${C_BLUE}[2/5] Creando y asegurando estructura de carpetas...${C_RESET}"

DIRECTORIES=(
    "storage"
    "storage/cache"
    "storage/jobs"
    "storage/logs"
    "storage/sessions"
    "storage/files"
    "config"
    "plugins"
    "public"
    "src"
)

for dir in "${DIRECTORIES[@]}"; do
    if [ ! -d "$dir" ]; then
        mkdir -p "$dir"
        echo -e "  ${C_GREEN}✔${C_RESET} Creado directorio: ${dir}/"
    else
        echo -e "  ${C_GREEN}✔${C_RESET} Directorio verificado: ${dir}/"
    fi
done

# Crear .gitkeep si no existen
for sdir in cache jobs logs sessions files; do
    touch "storage/${sdir}/.gitkeep"
done

# ------------------------------------------------------------------------------
# 3. Inicialización de Archivos de Configuración
# ------------------------------------------------------------------------------
echo -e "\n${C_BLUE}[3/5] Inicializando archivos de configuración...${C_RESET}"

# config/config.php
if [ ! -f "config/config.php" ]; then
    if [ -f "config/config.example.php" ]; then
        cp config/config.example.php config/config.php
        echo -e "  ${C_GREEN}✔${C_RESET} config/config.php inicializado desde config.example.php"
    else
        cat << 'EOF' > config/config.php
<?php
// Configuración predeterminada activa
return require __DIR__ . '/config.example.php';
EOF
        echo -e "  ${C_GREEN}✔${C_RESET} config/config.php creado con enlace a ejemplo"
    fi
else
    echo -e "  ${C_YELLOW}ℹ${C_RESET} config/config.php ya existe, se mantiene la configuración actual."
fi

# config/account.php (Credenciales de plugins como Real-Debrid)
if [ ! -f "config/account.php" ]; then
    if [ -f "config/account.example.php" ]; then
        cp config/account.example.php config/account.php
        echo -e "  ${C_GREEN}✔${C_RESET} config/account.php inicializado desde account.example.php"
    fi
else
    echo -e "  ${C_YELLOW}ℹ${C_RESET} config/account.php ya existe, se conservan los tokens guardados."
fi

# Proteger carpetas internas con Deny All
PROTECTED_DIRS=("config" "src" "plugins" "storage")
for pdir in "${PROTECTED_DIRS[@]}"; do
    if [ ! -f "${pdir}/.htaccess" ]; then
        echo "Require all denied" > "${pdir}/.htaccess"
        echo -e "  ${C_GREEN}✔${C_RESET} Protección de acceso web creada en ${pdir}/.htaccess"
    else
        echo -e "  ${C_GREEN}✔${C_RESET} Protección activa en ${pdir}/.htaccess"
    fi
done

# ------------------------------------------------------------------------------
# 4. Configuración del Archivo .htaccess en la Raíz (Opcional interactivo)
# ------------------------------------------------------------------------------
echo -e "\n${C_BLUE}[4/5] Configuración de servidor web y .htaccess...${C_RESET}"

CREATE_HTACCESS=false

if [ -n "$FORCE_HTACCESS" ]; then
    if [ "$FORCE_HTACCESS" = "yes" ]; then
        CREATE_HTACCESS=true
    fi
elif [ "$NON_INTERACTIVE" = true ]; then
    CREATE_HTACCESS=true
else
    echo -e "${C_WHITE}El archivo .htaccess es necesario si utilizas el servidor Apache para:${C_RESET}"
    echo "  1) Ocultar el listado directo de archivos (Options -Indexes)"
    echo "  2) Enrutar descargas amigables (/dl/{hash}/{nombre}) hacia index.php"
    echo "  3) Proteger contra clickjacking y MIME sniffing mediante cabeceras defensivas"
    echo ""
    read -p "¿Deseas crear o actualizar el archivo .htaccess en la raíz? (S/n): " HT_CHOICE
    HT_CHOICE=${HT_CHOICE:-S}
    if [[ "$HT_CHOICE" =~ ^[sSyY]$ ]]; then
        CREATE_HTACCESS=true
    fi
fi

if [ "$CREATE_HTACCESS" = true ]; then
    cat << 'EOF' > .htaccess
# ==============================================================================
# BYW SECURE / SV3 - Apache Web Server Configuration (.htaccess)
# ==============================================================================

DirectoryIndex index.php
Options -Indexes

<IfModule mod_rewrite.c>
    RewriteEngine On

    # Si el archivo o directorio existe físicamente (CSS, JS, imágenes, etc.), servir directo
    RewriteCond %{REQUEST_FILENAME} -f [OR]
    RewriteCond %{REQUEST_FILENAME} -d
    RewriteRule ^ - [L]

    # Enlaces de descarga amigables: /dl/{hash}/{nombre_archivo} -> index.php?file={hash}&dl=1
    RewriteRule ^dl/([a-fA-F0-9]+)/.*$ index.php?file=$1&dl=1 [L,QSA]

    # Enrutamiento general hacia el controlador principal
    RewriteRule ^ index.php [L]
</IfModule>

<IfModule mod_headers.c>
    Header always set X-Frame-Options "SAMEORIGIN"
    Header always set X-Content-Type-Options "nosniff"
    Header always set Referrer-Policy "same-origin"
</IfModule>
EOF
    echo -e "  ${C_GREEN}✔${C_RESET} Archivo .htaccess generado exitosamente en la raíz del proyecto."
else
    echo -e "  ${C_YELLOW}ℹ${C_RESET} Se omitió la creación del archivo .htaccess en la raíz."
    echo -e "    ${C_CYAN}Si utilizas Nginx, añade este bloque de reglas en tu server block:${C_RESET}"
    echo "    location / {"
    echo "        try_files \$uri \$uri/ /index.php?\$query_string;"
    echo "    }"
    echo "    location ~ ^/dl/([a-fA-F0-9]+)/.*$ {"
    echo "        rewrite ^/dl/([a-fA-F0-9]+)/.*$ /index.php?file=\$1&dl=1 last;"
    echo "    }"
    echo "    location ~ ^/(config|src|plugins|storage)/ {"
    echo "        deny all;"
    echo "    }"
fi

# ------------------------------------------------------------------------------
# 5. Permisos Especiales y Asignación de Propietario
# ------------------------------------------------------------------------------
echo -e "\n${C_BLUE}[5/5] Analizando y aplicando permisos especiales...${C_RESET}"

# Detectar usuario del servidor web si no fue provisto
if [ -z "$WEB_USER" ]; then
    if id "www-data" >/dev/null 2>&1; then
        WEB_USER="www-data"
        WEB_GROUP="www-data"
    elif id "nginx" >/dev/null 2>&1; then
        WEB_USER="nginx"
        WEB_GROUP="nginx"
    elif id "apache" >/dev/null 2>&1; then
        WEB_USER="apache"
        WEB_GROUP="apache"
    elif id "http" >/dev/null 2>&1; then
        WEB_USER="http"
        WEB_GROUP="http"
    else
        WEB_USER="$(whoami)"
        WEB_GROUP="$(id -gn)"
    fi
fi

if [ -z "$WEB_GROUP" ]; then
    WEB_GROUP="$WEB_USER"
fi

echo -e "  ${C_CYAN}Usuario/Grupo de Servidor Web detectado:${C_RESET} ${C_WHITE}${WEB_USER}:${WEB_GROUP}${C_RESET}"

# Verificar si tenemos privilegios de root para cambiar propietarios
IS_ROOT=false
if [ "$EUID" -eq 0 ]; then
    IS_ROOT=true
fi

# Aplicar permisos al directorio storage/ (CRÍTICO: LECTURA Y ESCRITURA)
echo -e "\n  ${C_YELLOW}→ Permisos especiales requeridos:${C_RESET}"
echo -e "    ${C_WHITE}1. storage/${C_RESET}       -> Requiere permisos de ${C_GREEN}ESCRITURA (775)${C_RESET} para sesiones, logs, cache y jobs."
echo -e "    ${C_WHITE}2. config/account.php${C_RESET} -> Requiere permisos de ${C_GREEN}ESCRITURA (664)${C_RESET} si guardas tokens desde el panel web."
echo -e "    ${C_WHITE}3. plugins/ & src/${C_RESET}   -> Solo requieren permisos de ${C_CYAN}LECTURA (755/644)${C_RESET} por seguridad."

if [ "$IS_ROOT" = true ]; then
    echo -e "\n  Aplicando propietarios y permisos automáticamente..."
    chown -R "${WEB_USER}:${WEB_GROUP}" storage/
    find storage/ -type d -exec chmod 775 {} \;
    find storage/ -type f -exec chmod 664 {} \;

    # Permisos generales para el resto de archivos de código
    find . -maxdepth 1 -name "*.php" -exec chmod 644 {} \;
    find plugins/ -type f -name "*.php" -exec chmod 644 {} \;
    find src/ -type f -name "*.php" -exec chmod 644 {} \;
    chmod +x install.sh

    # Si existe config/account.php, darle escritura al servidor web para modificarlo desde panel
    if [ -f "config/account.php" ]; then
        chown "${WEB_USER}:${WEB_GROUP}" config/account.php
        chmod 664 config/account.php
    fi
    echo -e "  ${C_GREEN}✔${C_RESET} Propietarios y permisos asignados correctamente."
else
    # Ejecución sin root: intentar aplicar chmod a nivel local
    find storage/ -type d -exec chmod 775 {} \; 2>/dev/null || true
    find storage/ -type f -exec chmod 664 {} \; 2>/dev/null || true
    chmod +x install.sh 2>/dev/null || true

    echo -e "\n  ${C_YELLOW}⚠ Nota: El script no se ejecutó como superusuario (root).${C_RESET}"
    echo -e "  Si el servidor web encuentra errores de escritura en storage/, ejecuta manualmente:"
    echo -e "    ${C_WHITE}sudo chown -R ${WEB_USER}:${WEB_GROUP} ${SCRIPT_DIR}/storage${C_RESET}"
    echo -e "    ${C_WHITE}sudo chmod -R 775 ${SCRIPT_DIR}/storage${C_RESET}"
    if [ -f "config/account.php" ]; then
        echo -e "    ${C_WHITE}sudo chown ${WEB_USER}:${WEB_GROUP} ${SCRIPT_DIR}/config/account.php${C_RESET}"
        echo -e "    ${C_WHITE}sudo chmod 664 ${SCRIPT_DIR}/config/account.php${C_RESET}"
    fi
fi

# ------------------------------------------------------------------------------
# Resumen Final y Verificación
# ------------------------------------------------------------------------------
echo -e "\n=================================================================="
echo -e "${C_GREEN}🎉 ¡INSTALACIÓN Y CONFIGURACIÓN COMPLETADAS CON ÉXITO!${C_RESET}"
echo -e "=================================================================="

echo -e "\n${C_WHITE}📌 Plugins Activos:${C_RESET}"
echo -e "  1. ${C_CYAN}YouTube${C_RESET}      (plugins/youtube_com.php, plugins/youtu_be.php)"
echo -e "  2. ${C_CYAN}MediaFire${C_RESET}    (plugins/mediafire_com.php)"
echo -e "  3. ${C_CYAN}Real-Debrid${C_RESET}  (plugins/real-debrid_com.php)"

echo -e "\n${C_WHITE}🔑 Credenciales de Acceso por Defecto:${C_RESET}"
echo -e "  Usuario:    ${C_YELLOW}admin${C_RESET}"
echo -e "  Contraseña: ${C_YELLOW}010286${C_RESET}"
echo -e "  (Modificables en config/config.php o desde el panel de administración)"

echo -e "\n${C_WHITE}📋 Resumen de Permisos del Proyecto:${C_RESET}"
echo "  ┌──────────────────────┬─────────────┬───────────┬─────────────────────────────────┐"
echo "  │ Directorio / Archivo │ Propietario │ Permisos  │ Propósito                       │"
echo "  ├──────────────────────┼─────────────┼───────────┼─────────────────────────────────┤"
echo "  │ storage/             │ $WEB_USER     │ 775 (rwxrwxr-x) │ Sesiones, cache, jobs y logs    │"
echo "  │ storage/*            │ $WEB_USER     │ 664 (rw-rw-r--) │ Archivos temporales y de estado │"
echo "  │ config/account.php   │ $WEB_USER     │ 664 (rw-rw-r--) │ Tokens de Debrid y Plugins      │"
echo "  │ plugins/             │ root/usuario│ 755 (rwxr-xr-x) │ Lógica de extractores (Read-only)│"
echo "  │ src/                 │ root/usuario│ 755 (rwxr-xr-x) │ Núcleo defensivo (Read-only)   │"
echo "  │ index.php            │ root/usuario│ 644 (rw-r--r--) │ Entrada principal               │"
echo "  └──────────────────────┴─────────────┴───────────┴─────────────────────────────────┘"

echo -e "\n${C_GREEN}Para iniciar en modo desarrollo rápido:${C_RESET}"
echo -e "  ${C_WHITE}php -S 0.0.0.0:8080${C_RESET}"
echo ""
