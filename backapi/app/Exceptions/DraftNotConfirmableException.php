<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Un borrador del agente no puede materializarse como factura:
 * ya facturado, vencido, en curso o cancelado.
 * El controller la traduce a HTTP 409 con mensaje amigable.
 */
class DraftNotConfirmableException extends RuntimeException
{
}
