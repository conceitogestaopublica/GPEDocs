<?php

declare(strict_types=1);

namespace App\Services\Plataforma;

/** base64url sem `=` (RFC 7515), o formato das partes do token e das chaves. */
final class Base64Url
{
    public static function codificar(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /** Bytes do texto, ou '' se não for base64url. */
    public static function decodificar(string $texto): string
    {
        if (! preg_match('/^[A-Za-z0-9_-]*$/', $texto)) {
            return '';
        }

        return (string) base64_decode(strtr($texto, '-_', '+/'), true);
    }
}
