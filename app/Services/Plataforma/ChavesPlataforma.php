<?php

declare(strict_types=1);

namespace App\Services\Plataforma;

use Illuminate\Database\Connection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Chaves das plataformas (ADR-0033 do portal), na tabela `plataformas` do landlord. A tabela e as
 * linhas são da migration do GPE2; a tela de gestão é o painel do GPE2.
 *
 *  - A do GPE Docs (linha `gpedocs`) é gerada aqui, na primeira vez que precisa, e a semente fica
 *    cifrada com o APP_KEY do GPE Docs (o GPE2 não a abre). Quando o painel marca
 *    `trocar_solicitada_em`, o GPE Docs troca antes de assinar; a pública antiga fica aceita 24 h.
 *  - A dos outros: primeiro a linha do landlord (o GPE2 — cache 60 s); sem chave na linha, o JWKS
 *    da `jwks_url` dela (o portal — cache 10 min). Kid desconhecido busca de novo, no máximo uma
 *    vez por minuto por plataforma.
 */
class ChavesPlataforma
{
    private const TABELA = 'plataformas';

    /** Por quanto tempo a pública trocada continua aceita. */
    private const HORAS_DA_ANTERIOR = 24;

    private const CACHE_LINHA = 60;

    private const CACHE_JWKS = 600;

    private const INTERVALO_REBUSCA = 60;

    private const INTERVALO_USO = 60;

    /**
     * Chave para assinar: [kid, semente de 32 bytes]. Gera na primeira vez, troca se pedida e
     * marca o último uso (no máximo uma vez por minuto).
     *
     * @return array{0:string,1:string}
     */
    public function propria(): array
    {
        $linha = $this->linha($this->eu());
        if (empty($linha['chave_privada']) || ! empty($linha['trocar_solicitada_em'])) {
            $linha = $this->gerarOuTrocar(trocarSePedido: true);
        }
        $this->marcarUso($linha);

        return [$linha['kid'], $this->abrir($linha['chave_privada'])];
    }

    /**
     * Públicas do GPE Docs para o JWKS: a atual e as anteriores ainda válidas (kid => base64url).
     * Sem chave ainda, gera — o dono é este sistema. Não troca: a troca é ao assinar.
     *
     * @return array<string, string>
     */
    public function publicadas(): array
    {
        $linha = $this->linha($this->eu());
        if (empty($linha['chave_privada'])) {
            $linha = $this->gerarOuTrocar(trocarSePedido: false);
        }

        return $this->publicasDaLinha($linha);
    }

    /** Chave pública (bytes) de `$plataforma` com esse `$kid`, ou null. */
    public function publica(string $plataforma, string $kid): ?string
    {
        $chaves = $this->publicasDe($plataforma, fresco: false);
        if (! isset($chaves[$kid]) && Cache::add("plataforma:rebusca:{$plataforma}", true, self::INTERVALO_REBUSCA)) {
            $chaves = $this->publicasDe($plataforma, fresco: true);
        }
        $bytes = isset($chaves[$kid]) ? Base64Url::decodificar($chaves[$kid]) : '';

        return strlen($bytes) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES ? $bytes : null;
    }

    // ── A do GPE Docs ────────────────────────────────────────────────────────────────────────

    /**
     * Gera a chave (linha sem chave) ou troca (pedido marcado), com a linha travada: dois
     * processos ao mesmo tempo não geram duas — o segundo encontra a do primeiro.
     */
    private function gerarOuTrocar(bool $trocarSePedido): array
    {
        return $this->banco()->transaction(function () use ($trocarSePedido) {
            $agora = now();
            $tabela = $this->banco()->table(self::TABELA);
            $tabela->insertOrIgnore(['codigo' => $this->eu(), 'anteriores' => '[]', 'created_at' => $agora, 'updated_at' => $agora]);
            $linha = (array) $this->banco()->table(self::TABELA)->where('codigo', $this->eu())->lockForUpdate()->first();

            $semChave = empty($linha['chave_privada']);
            if (! $semChave && ! ($trocarSePedido && ! empty($linha['trocar_solicitada_em']))) {
                return $linha; // outro processo já gerou ou trocou
            }

            $anteriores = array_values(array_filter($this->anteriores($linha), fn (array $a) => $this->valida($a)));
            if (! $semChave && ! empty($linha['chave_publica'])) {
                $anteriores[] = ['kid' => $linha['kid'], 'publica' => $linha['chave_publica'], 'ate' => $agora->copy()->addHours(self::HORAS_DA_ANTERIOR)->toIso8601String()];
            }

            $semente = random_bytes(SODIUM_CRYPTO_SIGN_SEEDBYTES);
            $novos = [
                'kid' => $this->eu().'-'.$agora->copy()->utc()->format('YmdHis'),
                'chave_privada' => Crypt::encryptString(Base64Url::codificar($semente)),
                'chave_publica' => Base64Url::codificar(sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($semente))),
                'anteriores' => json_encode($anteriores, JSON_UNESCAPED_SLASHES),
                'trocar_solicitada_em' => null,
                'updated_at' => $agora,
            ];
            $this->banco()->table(self::TABELA)->where('codigo', $this->eu())->update($novos);
            Log::info($semChave ? 'Chave de plataforma gerada' : 'Chave de plataforma trocada', ['kid' => $novos['kid']]);

            return array_merge($linha, $novos);
        });
    }

    /** `ultimo_uso_em` no máximo uma vez por minuto (o update condicional vale entre processos). */
    private function marcarUso(array $linha): void
    {
        $limite = now()->subSeconds(self::INTERVALO_USO);
        if (! empty($linha['ultimo_uso_em']) && Carbon::parse($linha['ultimo_uso_em'])->gt($limite)) {
            return;
        }
        $this->banco()->table(self::TABELA)
            ->where('codigo', $this->eu())
            ->where(fn ($q) => $q->whereNull('ultimo_uso_em')->orWhere('ultimo_uso_em', '<=', $limite))
            ->update(['ultimo_uso_em' => now()]);
    }

    /** Semente da chave privada, decifrada com o APP_KEY. */
    private function abrir(string $cifrada): string
    {
        try {
            $semente = Base64Url::decodificar(Crypt::decryptString($cifrada));
        } catch (Throwable) {
            $semente = '';
        }
        if (strlen($semente) !== SODIUM_CRYPTO_SIGN_SEEDBYTES) {
            // Ex.: o APP_KEY mudou. Gerar outra em silêncio esconderia o problema.
            throw new RuntimeException('Não foi possível abrir a chave de plataforma do GPE Docs (APP_KEY trocado?). Peça a troca da chave no painel do GPE2.');
        }

        return $semente;
    }

    // ── As dos outros ────────────────────────────────────────────────────────────────────────

    /** @return array<string, string> kid => pública base64url */
    private function publicasDe(string $plataforma, bool $fresco): array
    {
        // Só o público vai para o cache (a linha do GPE2 também tem a privada dele, cifrada).
        $ler = fn (): array => array_intersect_key($this->linha($plataforma) ?? [], array_flip(['kid', 'chave_publica', 'anteriores', 'jwks_url']));
        $chave = "plataforma:linha:{$plataforma}";
        if ($fresco) {
            Cache::put($chave, $linha = $ler(), self::CACHE_LINHA);
        } else {
            $linha = Cache::remember($chave, self::CACHE_LINHA, $ler);
        }

        if (! empty($linha['chave_publica'])) {
            return $this->publicasDaLinha($linha);
        }
        if (empty($linha['jwks_url'])) {
            return [];
        }

        $chave = "plataforma:jwks:{$plataforma}";
        if (! $fresco && is_array($guardadas = Cache::get($chave))) {
            return $guardadas;
        }
        $chaves = $this->buscarJwks($linha['jwks_url']);
        // Falha na busca fica guardada só um minuto, para não ficar sem a chave por 10.
        Cache::put($chave, $chaves ?? [], $chaves === null ? self::INTERVALO_REBUSCA : self::CACHE_JWKS);

        return $chaves ?? [];
    }

    /** @return array<string, string>|null kid => pública; null se a busca falhou */
    private function buscarJwks(string $url): ?array
    {
        try {
            $chaves = [];
            foreach ((array) Http::timeout(5)->acceptJson()->get($url)->throw()->json('keys') as $k) {
                if (is_array($k) && ($k['kty'] ?? null) === 'OKP' && ($k['crv'] ?? null) === 'Ed25519'
                    && is_string($k['kid'] ?? null) && is_string($k['x'] ?? null)) {
                    $chaves[$k['kid']] = $k['x'];
                }
            }

            return $chaves;
        } catch (Throwable $e) {
            Log::warning('JWKS de plataforma indisponível', ['url' => $url, 'erro' => $e->getMessage()]);

            return null;
        }
    }

    // ── Linha ────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, string> kid => pública: a atual e as anteriores não vencidas */
    private function publicasDaLinha(array $linha): array
    {
        $chaves = [];
        if (! empty($linha['kid']) && ! empty($linha['chave_publica'])) {
            $chaves[$linha['kid']] = $linha['chave_publica'];
        }
        foreach ($this->anteriores($linha) as $a) {
            if ($this->valida($a) && is_string($a['kid'] ?? null) && is_string($a['publica'] ?? null)) {
                $chaves[$a['kid']] ??= $a['publica'];
            }
        }

        return $chaves;
    }

    /** @return list<array> */
    private function anteriores(array $linha): array
    {
        $lista = json_decode((string) ($linha['anteriores'] ?? '[]'), true);

        return is_array($lista) ? array_values(array_filter($lista, 'is_array')) : [];
    }

    private function valida(array $anterior): bool
    {
        try {
            return isset($anterior['ate']) && Carbon::parse($anterior['ate'])->isFuture();
        } catch (Throwable) {
            return false;
        }
    }

    private function linha(string $codigo): ?array
    {
        $linha = $this->banco()->table(self::TABELA)->where('codigo', $codigo)->first();

        return $linha ? (array) $linha : null;
    }

    private function banco(): Connection
    {
        return DB::connection('landlord');
    }

    private function eu(): string
    {
        return (string) config('plataforma.nome');
    }
}
