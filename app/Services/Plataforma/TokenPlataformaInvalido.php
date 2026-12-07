<?php

declare(strict_types=1);

namespace App\Services\Plataforma;

use RuntimeException;

/** O token de plataforma não vale. A mensagem é o motivo, para o log — nunca para a resposta. */
class TokenPlataformaInvalido extends RuntimeException {}
