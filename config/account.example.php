<?php

/**
 * Cuentas premium y tokens de autenticación para plugins soportados.
 *
 * Copia este archivo a account.php o configúralo desde el panel de administración web:
 * cp config/account.example.php config/account.php
 */

return [
    // Real-Debrid API Token (https://real-debrid.com/apitoken)
    // Formato: 'bearer:TU_TOKEN_AQUI' o 'usuario:contraseña'
    'real-debrid.com' => 'bearer:TU_TOKEN_AQUI',

    // MediaFire (Opcional, dejar vacío si se usa modo gratuito/directo)
    'mediafire.com' => '',
];
