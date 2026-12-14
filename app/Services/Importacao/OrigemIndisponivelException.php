<?php

declare(strict_types=1);

namespace App\Services\Importacao;

/** O banco do GPE2 do município não foi achado ou não respondeu; a mensagem é para a tela. */
final class OrigemIndisponivelException extends \RuntimeException {}
