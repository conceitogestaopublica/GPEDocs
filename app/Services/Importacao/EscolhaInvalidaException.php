<?php

declare(strict_types=1);

namespace App\Services\Importacao;

/** A UG escolhida na tela não pode ser substituída pela gestora (outro tipo, ou já ligada); nada é gravado. */
final class EscolhaInvalidaException extends \RuntimeException {}
