<?php

declare(strict_types=1);

namespace App\Services\Plataforma;

/**
 * Token de plataforma (ADR-0033 do portal): JWT EdDSA (Ed25519) de vida curta, feito e conferido
 * com a extensão sodium do PHP — sem dependência nova.
 *
 *   cabeçalho {"alg":"EdDSA","typ":"JWT","kid"}   corpo {"iss","aud","mun","iat","exp"} (+ "sha" no webhook)
 *
 * As chaves vêm de ChavesPlataforma (tabela `plataformas` do landlord). O GPE Docs é `gpedocs`.
 */
class TokenPlataforma
{
    /** As plataformas que se conhecem. O que cada uma pode chamar está nas rotas. */
    public const PLATAFORMAS = ['portal', 'gpe2', 'gpedocs'];

    /** Validade máxima (exp - iat), folga de relógio e por quanto tempo um token feito é reaproveitado. */
    public const VIDA = 60;

    public const FOLGA = 30;

    public const REUSO = 45;

    /** Tokens já feitos, por (aud, mun): [token, iat]. */
    private static array $feitos = [];

    public function __construct(private ChavesPlataforma $chaves) {}

    /**
     * Confere o token recebido e devolve o corpo. `$permitidos`: os `iss` que entram no grupo de
     * rotas; `$municipio`: o subdomínio que o próprio endereço resolveu.
     *
     * @param  list<string>  $permitidos
     *
     * @throws TokenPlataformaInvalido
     */
    public function verificar(string $token, array $permitidos, ?string $municipio): array
    {
        $corpo = $this->conferir($token, $permitidos);
        if ($municipio === null || ($corpo['mun'] ?? null) !== $municipio) {
            throw new TokenPlataformaInvalido("mun {$this->texto($corpo['mun'] ?? null)} ≠ {$this->texto($municipio)}");
        }

        return $corpo;
    }

    /**
     * O "Testar ligação" (ping): qualquer outra plataforma conhecida, sem conferir o `mun`.
     *
     * @throws TokenPlataformaInvalido
     */
    public function verificarLigacao(string $token): array
    {
        return $this->conferir($token, array_values(array_diff(self::PLATAFORMAS, [config('plataforma.nome')])));
    }

    /**
     * Token do GPE Docs para chamar `$url` da plataforma `$aud`. `mun` = primeira parte do host
     * (`localhost` para localhost ou IP). Com `$corpoCru` (webhook), vai o `sha` dele e o token
     * é sempre novo; sem, o mesmo token serve por até 45 s para o mesmo destino e município.
     */
    public function paraChamar(string $aud, string $url, ?string $corpoCru = null): string
    {
        $mun = self::municipioDaUrl($url);
        $agora = now()->getTimestamp();
        $chave = "{$aud}|{$mun}";

        if ($corpoCru === null && isset(self::$feitos[$chave]) && $agora - self::$feitos[$chave][1] <= self::REUSO) {
            return self::$feitos[$chave][0];
        }

        $corpo = ['iss' => config('plataforma.nome'), 'aud' => $aud, 'mun' => $mun, 'iat' => $agora, 'exp' => $agora + self::VIDA];
        if ($corpoCru !== null) {
            $corpo['sha'] = Base64Url::codificar(hash('sha256', $corpoCru, true));
        }
        $token = $this->assinar($corpo);

        if ($corpoCru === null) {
            self::$feitos[$chave] = [$token, $agora];
        }

        return $token;
    }

    /** Assina o corpo com a chave do GPE Docs (JSON sem espaços, na ordem recebida). */
    public function assinar(array $corpo): string
    {
        [$kid, $semente] = $this->chaves->propria();
        $entrada = Base64Url::codificar($this->paraJson(['alg' => 'EdDSA', 'typ' => 'JWT', 'kid' => $kid]))
            .'.'.Base64Url::codificar($this->paraJson($corpo));
        $secreta = sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair($semente));

        return $entrada.'.'.Base64Url::codificar(sodium_crypto_sign_detached($entrada, $secreta));
    }

    public static function municipioDaUrl(string $url): string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $host = trim($host, '[]'); // IPv6 vem entre colchetes

        return $host === 'localhost' || filter_var($host, FILTER_VALIDATE_IP) ? 'localhost' : explode('.', $host)[0];
    }

    /** Esquece os tokens feitos (testes). */
    public static function esquecer(): void
    {
        self::$feitos = [];
    }

    /**
     * Tudo menos o município: forma, iss permitido, chave de (iss, kid), assinatura, aud e prazo.
     *
     * @param  list<string>  $permitidos
     */
    private function conferir(string $token, array $permitidos): array
    {
        $partes = explode('.', $token);
        if (count($partes) !== 3) {
            throw new TokenPlataformaInvalido('formato');
        }
        [$cabecalho, $corpo, $assinatura] = [$this->json($partes[0]), $this->json($partes[1]), Base64Url::decodificar($partes[2])];

        if (($cabecalho['alg'] ?? null) !== 'EdDSA' || ! is_string($cabecalho['kid'] ?? null)) {
            throw new TokenPlataformaInvalido('cabeçalho');
        }
        // Só se procura a chave de quem pode entrar aqui: um iss qualquer não faz buscar JWKS.
        $iss = $corpo['iss'] ?? null;
        if (! is_string($iss) || ! in_array($iss, $permitidos, true)) {
            throw new TokenPlataformaInvalido("iss {$this->texto($iss)} sem acesso a estas rotas");
        }
        $chave = $this->chaves->publica($iss, $cabecalho['kid']);
        if ($chave === null) {
            throw new TokenPlataformaInvalido("chave desconhecida ({$iss}, {$cabecalho['kid']})");
        }
        if (strlen($assinatura) !== SODIUM_CRYPTO_SIGN_BYTES
            || ! sodium_crypto_sign_verify_detached($assinatura, $partes[0].'.'.$partes[1], $chave)) {
            throw new TokenPlataformaInvalido('assinatura');
        }

        // Daqui em diante o corpo é de quem diz ser.
        if (($corpo['aud'] ?? null) !== config('plataforma.nome')) {
            throw new TokenPlataformaInvalido('aud');
        }
        $iat = $corpo['iat'] ?? null;
        $exp = $corpo['exp'] ?? null;
        $agora = now()->getTimestamp();
        if (! is_int($iat) || ! is_int($exp) || $exp <= $iat || $exp - $iat > self::VIDA) {
            throw new TokenPlataformaInvalido('validade');
        }
        if ($agora > $exp + self::FOLGA || $iat > $agora + self::FOLGA) {
            throw new TokenPlataformaInvalido('fora do prazo');
        }

        return $corpo;
    }

    private function json(string $parte): array
    {
        $dados = json_decode(Base64Url::decodificar($parte), true);
        if (! is_array($dados)) {
            throw new TokenPlataformaInvalido('formato');
        }

        return $dados;
    }

    private function paraJson(array $dados): string
    {
        return json_encode($dados, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private function texto(mixed $valor): string
    {
        return is_scalar($valor) ? (string) $valor : '?';
    }
}
